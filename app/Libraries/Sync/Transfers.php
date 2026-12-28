<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Notification;
use App\Models\Printjob;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Stock moving from one branch to another.
 *
 * Sending takes it off the sender's shelf. It is "on the way" until the other
 * branch receives it (adds what really arrived) or declines it (the sender
 * gets it back). Only the destination can change a transfer after it was
 * sent, so two branches that are offline can never contradict each other.
 */
class Transfers
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param array<int, float> $quantities item id => quantity
     */
    public function send(string $toCode, int $locationId, array $quantities, string $note, int $personId, string $personName): string
    {
        $self = model(Branch::class)->getSelf() ?? throw new DomainException('Set up which branch this is first.');
        $to   = model(Branch::class)->findByCode($toCode);
        if ($to === null || $to->status !== 'active' || $to->code === $self->code) {
            throw new DomainException('Choose the branch the stock is going to.');
        }

        $quantities = array_filter($quantities, static fn (float $q): bool => $q > 0);
        if ($quantities === []) {
            throw new DomainException('Add at least one item with a quantity.');
        }

        $this->db->transException(true)->transStart();
        $this->lock();
        $prefix    = 'TR-' . $self->code . '-';
        $reference = $prefix . str_pad((string) (Printjob::highestNumber($this->db, 'branch_transfers', 'reference', $prefix) + 1), 4, '0', STR_PAD_LEFT);
        $items     = [];

        foreach ($quantities as $itemId => $quantity) {
            $item = model(Item::class)->get_info($itemId);
            if (empty($item->item_id) || (int) $item->deleted === 1 || (int) $item->stock_type !== HAS_STOCK) {
                $this->fail('One of the items no longer exists or is not kept in stock.');
            }
            $row = $this->db->query(
                'SELECT quantity FROM ' . $this->db->prefixTable('item_quantities') . ' WHERE item_id = ? AND location_id = ? FOR UPDATE',
                [$itemId, $locationId],
            )->getRow();
            $have = (float) ($row->quantity ?? 0);
            if ($have < $quantity) {
                $this->fail("Only {$have} of {$item->name} in stock here.");
            }
            $this->move($itemId, $locationId, -$quantity, "{$reference} to {$to->name}", $personId);
            $items[] = [
                'item_id'     => (int) $itemId, 'location_id' => $locationId, 'quantity' => $quantity, 'received' => null,
                'item_number' => (string) $item->item_number, 'name' => $item->name, 'category' => $item->category,
                'cost_price'  => $item->cost_price, 'unit_price' => $item->unit_price,
            ];
        }

        $uuid = Sync_settings::uuid();
        $this->db->table('branch_transfers')->insert([
            'uuid'    => $uuid, 'reference' => $reference, 'from_code' => $self->code, 'to_code' => $to->code, 'status' => 'sent',
            'items'   => json_encode($items, JSON_THROW_ON_ERROR), 'note' => mb_substr($note, 0, 255), 'sent_by' => mb_substr($personName, 0, 120),
            'sent_at' => date('Y-m-d H:i:s'), 'revision' => 1, 'dirty' => 1, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->transComplete();
        $this->unlock();

        return $uuid;
    }

    /**
     * @param array<int, float> $received line number => quantity that arrived
     */
    public function receive(string $uuid, int $locationId, array $received, int $personId, string $personName): void
    {
        $this->db->transException(true)->transStart();
        $transfer = $this->openTransferForUs($uuid);
        $items    = json_decode($transfer->items, true, 512, JSON_THROW_ON_ERROR);
        $list     = new Catalogue($this->db);

        foreach ($items as $line => &$item) {
            $quantity = round((float) ($received[$line] ?? 0), 3);
            if ($quantity < 0 || $quantity > (float) $item['quantity']) {
                $this->fail("Enter between 0 and {$item['quantity']} for {$item['name']}.");
            }
            $item['received'] = $quantity;
            if ($quantity > 0) {
                $this->move($list->findOrCreate($item), $locationId, $quantity, "{$transfer->reference} from {$transfer->from_code}", $personId);
            }
        }
        unset($item);
        $this->close($uuid, 'received', $personName, $items);
        $this->db->transComplete();
    }

    /**
     * Send it back: the sender's stock is restored when the answer reaches them.
     */
    public function decline(string $uuid, string $personName): void
    {
        $this->db->transException(true)->transStart();
        $transfer = $this->openTransferForUs($uuid);
        $this->close($uuid, 'declined', $personName, json_decode($transfer->items, true, 512, JSON_THROW_ON_ERROR));
        $this->db->transComplete();
    }

    /**
     * Take in a transfer as another install reports it. Older or repeated news is ignored.
     */
    public function apply(array $remote, string $selfCode, bool $dirty = false): bool
    {
        $this->db->transException(true)->transStart();
        $local = $this->db->query('SELECT * FROM ' . $this->db->prefixTable('branch_transfers') . ' WHERE uuid = ? FOR UPDATE', [$remote['uuid']])->getRow();
        if ($local !== null && (int) $local->revision >= (int) $remote['revision']) {
            $this->db->transComplete();

            return false;
        }

        $row = array_intersect_key($remote, array_flip(['reference', 'from_code', 'to_code', 'status', 'items', 'note', 'sent_by', 'sent_at', 'received_by', 'received_at', 'revision']))
            + ['dirty' => (int) $dirty, 'updated_at' => date('Y-m-d H:i:s')];
        if ($local === null) {
            $this->db->table('branch_transfers')->insert(['uuid' => $remote['uuid']] + $row);
        } else {
            $this->db->table('branch_transfers')->where('uuid', $remote['uuid'])->update($row);
        }

        // Declined: the goods never left for good, so they go back on our shelf once.
        if ($local !== null && $local->status === 'sent' && $remote['status'] === 'declined' && $local->from_code === $selfCode) {
            foreach (json_decode($local->items, true, 512, JSON_THROW_ON_ERROR) as $item) {
                $this->move((int) $item['item_id'], (int) $item['location_id'], (float) $item['quantity'], "{$local->reference} declined by {$local->to_code}", 1);
            }
        }
        $this->db->transComplete();
        $this->announce($remote, $local, $selfCode);

        return true;
    }

    /**
     * @return list<object>
     */
    public function all(int $limit = 200): array
    {
        return $this->db->table('branch_transfers')->orderBy("status = 'sent'", 'DESC', false)->orderBy('sent_at', 'DESC')->limit($limit)->get()->getResult();
    }

    public function find(string $uuid): ?object
    {
        return $this->db->table('branch_transfers')->where('uuid', $uuid)->get()->getRow();
    }

    /**
     * @return list<array<string, mixed>> transfers the other side has not confirmed yet
     */
    public function unsent(): array
    {
        return array_map(self::export(...), $this->db->table('branch_transfers')->where('dirty', 1)->orderBy('sent_at', 'ASC')->limit(50)->get()->getResultArray());
    }

    public function markSent(string $uuid, int $revision): void
    {
        $this->db->table('branch_transfers')->where(['uuid' => $uuid, 'revision' => $revision])->update(['dirty' => 0]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function changedFor(string $code, string $since): array
    {
        return array_map(self::export(...), $this->db->table('branch_transfers')
            ->groupStart()->where('from_code', $code)->orWhere('to_code', $code)->groupEnd()
            ->where('updated_at >=', $since)->orderBy('updated_at', 'ASC')->limit(200)->get()->getResultArray());
    }

    private static function export(array $row): array
    {
        unset($row['dirty']);

        return $row;
    }

    private function openTransferForUs(string $uuid): object
    {
        $row  = $this->db->query('SELECT * FROM ' . $this->db->prefixTable('branch_transfers') . ' WHERE uuid = ? FOR UPDATE', [$uuid])->getRow();
        $self = model(Branch::class)->getSelf();
        if ($row === null || $self === null || $row->to_code !== $self->code) {
            $this->fail('This transfer is not for this branch.');
        }
        if ($row->status !== 'sent') {
            $this->fail("This transfer was already {$row->status}.");
        }

        return $row;
    }

    private function close(string $uuid, string $status, string $personName, array $items): void
    {
        $this->db->table('branch_transfers')->where('uuid', $uuid)
            ->set(['status' => $status, 'items' => json_encode($items, JSON_THROW_ON_ERROR), 'received_by' => mb_substr($personName, 0, 120), 'received_at' => date('Y-m-d H:i:s'), 'dirty' => 1, 'updated_at' => date('Y-m-d H:i:s')])
            ->set('revision', 'revision + 1', false)->update();
    }

    private function move(int $itemId, int $locationId, float $quantity, string $comment, int $personId): void
    {
        model(Item_quantity::class)->change_quantity($itemId, $locationId, $quantity);
        model(Inventory::class)->insert([
            'trans_date'    => date('Y-m-d H:i:s'), 'trans_items' => $itemId, 'trans_user' => $personId, 'trans_location' => $locationId,
            'trans_comment' => $comment, 'trans_inventory' => $quantity,
        ], false);
    }

    private function announce(array $remote, ?object $local, string $selfCode): void
    {
        $title = match (true) {
            $local === null && $remote['status'] === 'sent' && $remote['to_code'] === $selfCode => "Stock on the way: {$remote['reference']}",
            $remote['status'] !== 'sent' && $remote['from_code'] === $selfCode                  => "{$remote['reference']} was {$remote['status']} by {$remote['to_code']}",
            default                                                                             => null,
        };
        if ($title !== null) {
            model(Notification::class)->broadcastToGrant('branches', $title, "From {$remote['from_code']} to {$remote['to_code']}", 'system', '/branches/transfers/' . $remote['uuid']);
        }
    }

    private function lock(): void
    {
        $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '_transfer_number'), 10)");
    }

    private function unlock(): void
    {
        $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '_transfer_number'))");
    }

    private function fail(string $message): never
    {
        $this->db->transRollback();
        $this->unlock();

        throw new DomainException($message);
    }
}
