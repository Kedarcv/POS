<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use App\Models\Item_quantity;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * One shelf, several computers. Every computer keeps its own count and tells
 * the others about each movement ("2 sold"), never the resulting total, so
 * two tills selling at the same moment, or offline, still end up the same.
 *
 * A computer that joins a shop first copies the count of the main computer.
 * The copy says which movements it already contains, so the ones made while
 * it was on its way are counted once: not twice, and not left out.
 */
class Shop_stock
{
    private const INCLUDED_DAYS = 90;
    private const RECOUNT_DAYS  = 30;

    private Sync_settings $settings;
    private ?array $included = null;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->settings = new Sync_settings($db);
    }

    /**
     * Notice that this computer joined or left a shop with several computers.
     */
    public function refresh(): void
    {
        $self     = model(Branch::class)->getSelf();
        $siblings = $self === null ? [] : Relay::siblings($self, model(Branch::class)->getAllOrdered());
        $main     = $siblings === [] ? '' : Relay::shopOf($self);
        if ($main === $this->settings->get('shop_main')) {
            return;
        }
        $isMain = $main === '' || $main === $self->code;
        $this->db->transException(true)->transStart();
        $this->settings->set(['shop_main' => $main, 'shop_mark' => $this->lastMovement(), 'shop_waiting' => $isMain ? '0' : '1', 'shop_copied_at' => '']);
        $this->state('shop_included', '');
        if (! $isMain) {
            (new Mailbox($this->db))->send($main, 'stock.request', []);
        }
        $this->db->transComplete();
    }

    /**
     * Copy the main computer's count again, for when the two do not agree.
     */
    public function copyAgain(): void
    {
        $self = model(Branch::class)->getSelf();
        $main = $this->settings->get('shop_main');
        if ($self === null || $main === '' || $main === $self->code) {
            throw new DomainException('Only a second computer in a shop can copy the stock of the main one.');
        }
        // Movements this old have long reached the main computer.
        $old = $this->db->table('inventory')->selectMax('trans_id', 'id')->where('trans_date <', date('Y-m-d H:i:s', strtotime('-' . self::RECOUNT_DAYS . ' days')))->get()->getRow();
        $this->settings->set(['shop_waiting' => '1', 'shop_mark' => max((int) $this->settings->get('shop_mark', '0'), (int) $old->id)]);
        (new Mailbox($this->db))->send($main, 'stock.request', []);
    }

    /**
     * @return array{main:string,waiting:bool,copied_at:int}|null null when this computer shares no stock
     */
    public function status(): ?array
    {
        $main = $this->settings->get('shop_main');

        return $main === '' ? null : ['main' => $main, 'waiting' => $this->settings->get('shop_waiting') === '1', 'copied_at' => (int) $this->settings->get('shop_copied_at', '0')];
    }

    /**
     * What the other computers need to know about one of our movements, or null if it is not theirs to count.
     */
    public function describe(array $row): ?array
    {
        if ($this->settings->get('shop_main') === '' || $row['remote_code'] !== null || (int) $row['trans_id'] <= (int) $this->settings->get('shop_mark', '0')) {
            return null;
        }
        $item = $this->db->table('items')->select('item_id, item_number, name, category, cost_price, unit_price')->where('item_id', $row['trans_items'])->get()->getRowArray();

        return $item === null ? null : [
            'id'      => (int) $row['trans_id'], 'item' => $this->identify($item), 'location' => (string) $row['location_name'], 'quantity' => (float) $row['trans_inventory'],
            'comment' => (string) $row['trans_comment'], 'at' => $row['trans_date'],
        ];
    }

    /**
     * Something was sold, received or counted on another computer of this shop.
     */
    public function move(string $from, array $move): void
    {
        $id       = (int) ($move['id'] ?? 0);
        $quantity = round((float) ($move['quantity'] ?? 0), 3);
        $self     = model(Branch::class)->getSelf();
        $sender   = model(Branch::class)->findByCode($from);
        if ($self === null || $sender === null || Relay::shopOf($self) !== Relay::shopOf($sender)) {
            return; // One of the two has left the shop since.
        }
        if ($id < 1 || $quantity === 0.0 || $this->isIncluded($from, $id) || $this->db->table('inventory')->where(['remote_code' => $from, 'remote_id' => $id])->countAllResults() > 0) {
            return;
        }
        $item     = $this->resolve((array) ($move['item'] ?? []));
        $location = $this->location((string) ($move['location'] ?? ''));
        model(Item_quantity::class)->change_quantity($item, $location, $quantity);
        $this->log($item, $location, $quantity, mb_substr((string) ($move['comment'] ?? ''), 0, 400) . " ({$sender->name})", $from, $id, $this->time($move['at'] ?? null));
    }

    /**
     * The main computer answers a computer that joined.
     */
    public function sendCopy(string $to): void
    {
        $this->refresh();
        $self = model(Branch::class)->getSelf();
        if ($self === null || $this->settings->get('shop_main') !== $self->code) {
            throw new DomainException("{$to} asked for a copy of the stock, but this is not the main computer of its shop.");
        }
        $upto = $this->lastMovement();
        $rows = $this->db->query(
            'SELECT i.item_id, i.item_number, i.name, i.category, i.cost_price, i.unit_price, l.location_name, IFNULL(q.quantity, 0) AS quantity
             FROM ' . $this->db->prefixTable('items') . ' i JOIN ' . $this->db->prefixTable('stock_locations') . ' l ON l.deleted = 0
             LEFT JOIN ' . $this->db->prefixTable('item_quantities') . ' q ON q.item_id = i.item_id AND q.location_id = l.location_id
             WHERE i.deleted = 0 AND i.stock_type = ' . HAS_STOCK . ' ORDER BY i.item_id',
        )->getResultArray();
        $items = array_map(fn (array $r): array => ['item' => $this->identify($r), 'location' => $r['location_name'], 'quantity' => (float) $r['quantity']], $rows);

        $included = [];
        $seen     = $this->db->table('inventory')->select('remote_code, remote_id')->where('remote_id IS NOT NULL')
            ->where('trans_date >=', date('Y-m-d H:i:s', strtotime('-' . self::INCLUDED_DAYS . ' days')))->orderBy('remote_code, remote_id')->get()->getResult();

        foreach ($seen as $row) {
            $included[$row->remote_code][] = (int) $row->remote_id;
        }
        (new Mailbox($this->db))->send($to, 'stock.copy', [
            'upto'     => $upto,
            'included' => array_map(self::ranges(...), $included),
            'items'    => base64_encode((string) gzencode(json_encode($items, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 9)),
        ]);
    }

    /**
     * Take over the main computer's count, plus whatever moved that it did not know about yet.
     */
    public function applyCopy(string $from, array $copy): void
    {
        $self = model(Branch::class)->getSelf();
        if ($self === null || $from === '' || $this->settings->get('shop_main') !== $from || $from === $self->code) {
            return;
        }
        $json  = gzdecode((string) base64_decode((string) ($copy['items'] ?? ''), true), 50_000_000);
        $items = $json === false ? null : json_decode($json, true);
        if (! is_array($items)) {
            throw new DomainException('The stock copy could not be read.');
        }

        $target = [];

        foreach ($items as $row) {
            $item                     = $this->resolve((array) $row['item']);
            $location                 = $this->location((string) $row['location']);
            $target[$item][$location] = ($target[$item][$location] ?? 0) + (float) $row['quantity'];
        }

        // Counts first, then movements: the order a sale locks them in.
        $current = [];
        $rows    = $this->db->query('SELECT q.item_id, q.location_id, q.quantity FROM ' . $this->db->prefixTable('item_quantities') . ' q JOIN ' . $this->db->prefixTable('items') . ' i ON i.item_id = q.item_id
            WHERE i.stock_type = ' . HAS_STOCK . ' FOR UPDATE')->getResult();

        foreach ($rows as $row) {
            $current[$row->item_id][$row->location_id] = (float) $row->quantity;
            $target[$row->item_id][$row->location_id] ??= 0.0;
        }
        $this->lastMovement();
        $this->state('shop_included', json_encode([$from => '1-' . max(1, (int) ($copy['upto'] ?? 0))] + (array) ($copy['included'] ?? []), JSON_THROW_ON_ERROR));

        // A locking read sees what was saved up to now, not only up to when this message began.
        $rows = $this->db->query('SELECT trans_id, trans_items, trans_location, trans_inventory, remote_code, remote_id FROM ' . $this->db->prefixTable('inventory') . ' WHERE trans_id > ? FOR UPDATE', [(int) $this->settings->get('shop_mark', '0')])->getResult();

        foreach ($rows as $row) {
            $isCopy = $row->remote_code !== null && $row->remote_id === null;
            if (! $isCopy && ! $this->isIncluded($row->remote_code ?? $self->code, (int) ($row->remote_id ?? $row->trans_id)) && isset($target[$row->trans_items])) {
                $target[$row->trans_items][$row->trans_location] = ($target[$row->trans_items][$row->trans_location] ?? 0) + (float) $row->trans_inventory;
            }
        }
        $name = (string) (model(Branch::class)->findByCode($from)->name ?? $from);

        foreach ($target as $item => $locations) {
            foreach ($locations as $location => $quantity) {
                $change = round($quantity - ($current[$item][$location] ?? 0), 3);
                if ($change !== 0.0) {
                    model(Item_quantity::class)->change_quantity($item, $location, $change);
                    $this->log($item, $location, $change, "Stock copied from {$name}", $from, null);
                }
            }
        }
        $this->settings->set(['shop_waiting' => '0', 'shop_copied_at' => time()]);
    }

    /**
     * @param list<int> $ids rising
     */
    public static function ranges(array $ids): string
    {
        $parts = [];
        $start = $end = null;

        foreach ($ids as $id) {
            if ($end !== null && $id <= $end + 1) {
                $end = $id;

                continue;
            }
            if ($start !== null) {
                $parts[] = $start === $end ? (string) $start : "{$start}-{$end}";
            }
            $start = $end = $id;
        }
        if ($start !== null) {
            $parts[] = $start === $end ? (string) $start : "{$start}-{$end}";
        }

        return implode(',', $parts);
    }

    public static function inRanges(string $ranges, int $id): bool
    {
        foreach ($ranges === '' ? [] : explode(',', $ranges) as $range) {
            [$from, $to] = explode('-', $range . '-' . $range);
            if ($id >= (int) $from && $id <= (int) $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Was this movement already part of the count we copied?
     */
    private function isIncluded(string $code, int $id): bool
    {
        if ($this->included === null) {
            $row            = $this->db->table('sync_state')->where('name', 'shop_included')->get()->getRow();
            $this->included = $row === null ? [] : (json_decode($row->value, true) ?: []);
        }

        return self::inRanges((string) ($this->included[$code] ?? ''), $id);
    }

    private function state(string $name, string $value): void
    {
        $this->db->table('sync_state')->replace(['name' => $name, 'value' => $value]);
        $this->included = null;
    }

    /**
     * The newest movement, after waiting for sales that are being saved right now.
     */
    private function lastMovement(): int
    {
        $rows = $this->db->query('SELECT trans_id FROM ' . $this->db->prefixTable('inventory') . ' ORDER BY trans_id DESC LIMIT 200 FOR UPDATE')->getResult();

        return $rows === [] ? 0 : (int) $rows[0]->trans_id;
    }

    /**
     * Item numbers differ per computer; head office's number, the barcode or the name says which item it is.
     */
    private function identify(array $item): array
    {
        if ($this->settings->role() === Sync_settings::HQ) {
            $hq = (int) $item['item_id'];
        } else {
            $hq = (int) ($this->db->table('sync_item_map')->where('item_id', $item['item_id'])->get()->getRow()->hq_item_id ?? 0);
        }

        return ['hq' => $hq, 'item_number' => (string) $item['item_number'], 'name' => $item['name'], 'category' => (string) $item['category'], 'cost_price' => $item['cost_price'], 'unit_price' => $item['unit_price']];
    }

    private function resolve(array $item): int
    {
        $hq = (int) ($item['hq'] ?? 0);
        if ($hq > 0) {
            $id = $this->settings->role() === Sync_settings::HQ
                ? $this->db->table('items')->select('item_id')->where('item_id', $hq)->get()->getRow()?->item_id
                : $this->db->table('sync_item_map')->select('item_id')->where('hq_item_id', $hq)->get()->getRow()?->item_id;
            if ($id !== null) {
                return (int) $id;
            }
        }
        if (trim((string) ($item['name'] ?? '')) === '') {
            throw new DomainException('A stock movement arrived without an item name.');
        }

        return (new Catalogue($this->db))->findOrCreate(['item_number' => ($item['item_number'] ?? '') === '' ? null : $item['item_number']] + $item);
    }

    private function location(string $name): int
    {
        $row = $this->db->table('stock_locations')->where('deleted', 0)->orderBy('location_name = ' . $this->db->escape($name), 'DESC', false)->orderBy('location_id', 'ASC')->limit(1)->get()->getRow();

        return (int) ($row->location_id ?? throw new DomainException('This computer has no stock location.'));
    }

    private function log(int $item, int $location, float $quantity, string $comment, string $code, ?int $remoteId, ?string $time = null): void
    {
        $person = $this->db->table('employees')->selectMin('person_id')->get()->getRow();
        $this->db->table('inventory')->insert([
            'trans_items'    => $item, 'trans_user' => (int) $person->person_id, 'trans_date' => $time ?? date('Y-m-d H:i:s'), 'trans_comment' => $comment,
            'trans_location' => $location, 'trans_inventory' => $quantity, 'remote_code' => $code, 'remote_id' => $remoteId,
        ]);
    }

    private function time(mixed $value): ?string
    {
        $time = is_string($value) ? strtotime($value) : false;

        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }
}
