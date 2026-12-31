<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\OSPOS;
use DomainException;
use Throwable;

/**
 * Counting, adding and moving stock with a barcode scanner.
 *
 * Scans are kept on the server, so several people can scan into the same count
 * and nothing is lost when a page closes. Stock changes only when it is finished.
 */
class Stock_counter
{
    public const COUNT = 'count';
    public const ADD   = 'add';
    public const MOVE  = 'move';
    public const MODES = [
        self::COUNT => 'Count what is there',
        self::ADD   => 'Add new stock',
        self::MOVE  => 'Move stock to another place',
    ];
    private const LARGEST = 1_000_000;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public function start(string $mode, int $locationId, ?int $toLocationId, string $note, int $personId): int
    {
        if (! isset(self::MODES[$mode])) {
            throw new DomainException('Choose what you want to do.');
        }
        if ($mode === self::MOVE && ($toLocationId === null || $toLocationId === $locationId)) {
            throw new DomainException('Choose two different places to move stock between.');
        }
        $this->db->table('stock_counts')->insert([
            'mode' => $mode, 'location_id' => $locationId, 'to_location_id' => $mode === self::MOVE ? $toLocationId : null,
            'note' => mb_substr(trim($note), 0, 255), 'started_by' => $personId, 'started_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    public function find(int $id): ?object
    {
        return $this->query()->where('c.id', $id)->get()->getRow();
    }

    /**
     * @return list<object> unfinished ones first
     */
    public function recent(int $limit = 30): array
    {
        return $this->query()->orderBy("c.status = 'open'", 'DESC', false)->orderBy('c.id', 'DESC')->limit($limit)->get()->getResult();
    }

    /**
     * @return list<object> last scanned first
     */
    public function lines(int $id, ?int $itemId = null): array
    {
        $builder = $this->db->table('stock_count_lines AS l')
            ->select("l.*, i.name, i.item_number, i.category, i.cost_price, i.unit_price, CONCAT(p.first_name, ' ', p.last_name) AS scanned_by_name")
            ->join('items AS i', 'i.item_id = l.item_id')
            ->join('people AS p', 'p.person_id = l.scanned_by', 'left')
            ->where('l.count_id', $id);
        if ($itemId !== null) {
            $builder->where('l.item_id', $itemId);
        }

        return $builder->orderBy('l.scanned_at', 'DESC')->orderBy('l.item_id', 'DESC')->get()->getResult();
    }

    /**
     * The items a scan or typed text can mean. An exact barcode wins over names.
     *
     * @return array{exact: bool, items: list<object>}
     */
    public function lookUp(string $text, int $locationId): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['exact' => false, 'items' => []];
        }
        $items = $this->items($locationId)->whereIn('i.item_number', Item::barcodeVariants($text))->orderBy('i.item_id')->get()->getResult();
        if ($items !== []) {
            return ['exact' => true, 'items' => $items];
        }
        $builder = $this->items($locationId);

        foreach (array_slice(preg_split('/\s+/', $text) ?: [], 0, 6) as $word) {
            $builder->like('i.name', $word);
        }

        return ['exact' => false, 'items' => $builder->orderBy('i.name')->limit(12)->get()->getResult()];
    }

    /**
     * One more of an item was scanned.
     */
    public function scan(int $id, int $itemId, float $quantity, int $personId): object
    {
        return $this->write($id, $itemId, $personId, static fn (float $counted): float => $counted + $quantity);
    }

    /**
     * Somebody typed the number instead of scanning each piece.
     */
    public function setQuantity(int $id, int $itemId, float $quantity, int $personId): object
    {
        return $this->write($id, $itemId, $personId, static fn (float $counted): float => $quantity);
    }

    public function removeLine(int $id, int $itemId): void
    {
        $this->inTransaction(function () use ($id, $itemId): void {
            $this->lockOpen($id);
            $this->db->table('stock_count_lines')->where(['count_id' => $id, 'item_id' => $itemId])->delete();
        });
    }

    /**
     * Items that should be there according to the system but were not scanned.
     *
     * @return list<object>
     */
    public function notScanned(object $count): array
    {
        return $this->items((int) $count->location_id)
            ->join('stock_count_lines AS l', 'l.item_id = i.item_id AND l.count_id = ' . (int) $count->id, 'left')
            ->where('l.item_id', null)
            ->where('q.quantity !=', 0)
            ->orderBy('i.name')
            ->get()->getResult();
    }

    /**
     * Put the result into stock.
     *
     * @return array{items: int, change: float} how many items changed, and the value of the change at cost
     */
    public function finish(int $id, bool $emptyTheRest, int $personId): array
    {
        return $this->inTransaction(function () use ($id, $emptyTheRest, $personId): array {
            $count = $this->lockOpen($id);
            $lines = $this->db->table('stock_count_lines')->where('count_id', $id)->orderBy('item_id')->get()->getResult();
            if ($lines === []) {
                throw new DomainException('Nothing has been scanned yet.');
            }
            $names   = $this->placeNames();
            $here    = (int) $count->location_id;
            $there   = (int) $count->to_location_id;
            $changed = 0;
            $value   = 0.0;
            $apply   = function (int $item, float $change, float $cost, string $comment, ?int $other = null) use ($here, $personId, &$changed, &$value): void {
                if ($change === 0.0) {
                    return;
                }
                $this->change($item, $here, $change, $comment, $personId);
                if ($other !== null) {
                    $this->change($item, $other, -$change, $comment, $personId);
                }
                $changed++;
                $value += $change * $cost;
            };

            foreach ($lines as $line) {
                $item   = $this->db->table('items')->select('name, cost_price')->where('item_id', $line->item_id)->get()->getRow();
                $change = match ($count->mode) {
                    // Sales made after the item was counted stay sold.
                    self::COUNT => round($line->quantity - $line->expected, 3),
                    self::ADD   => round((float) $line->quantity, 3),
                    self::MOVE  => -round((float) $line->quantity, 3),
                };
                if ($count->mode === self::MOVE && round($this->onHand((int) $line->item_id, $here) + $change, 3) < 0) {
                    throw new DomainException("There are not that many {$item->name} in {$names[$here]}. Count that place first, or correct the number.");
                }
                $comment = match ($count->mode) {
                    self::COUNT => "Stock count {$id}",
                    self::ADD   => "Added with the scanner ({$id})",
                    self::MOVE  => "Moved from {$names[$here]} to {$names[$there]} ({$id})",
                };
                $apply((int) $line->item_id, $change, (float) $item->cost_price, $comment, $count->mode === self::MOVE ? $there : null);
                $this->db->table('stock_count_lines')->where(['count_id' => $id, 'item_id' => $line->item_id])->update(['change' => $change]);
            }

            if ($count->mode === self::COUNT && $emptyTheRest) {
                foreach ($this->notScanned($count) as $item) {
                    $left = $this->onHand((int) $item->item_id, $here);
                    $this->db->table('stock_count_lines')->insert(['count_id' => $id, 'item_id' => $item->item_id, 'quantity' => 0, 'expected' => $left, 'change' => -$left, 'scanned_by' => $personId, 'scanned_at' => date('Y-m-d H:i:s')]);
                    $apply((int) $item->item_id, -$left, (float) $item->cost_price, "Stock count {$id}: not found");
                }
            }
            $this->close($id, 'done', $personId);

            return ['items' => $changed, 'change' => round($count->mode === self::MOVE ? 0.0 : $value, 2)];
        });
    }

    public function cancel(int $id, int $personId): void
    {
        $this->inTransaction(function () use ($id, $personId): void {
            $this->lockOpen($id);
            $this->close($id, 'cancelled', $personId);
        });
    }

    /**
     * A product that was scanned but is not in the system yet.
     *
     * @param array<string, mixed> $data
     */
    public function createItem(array $data): int
    {
        $text   = static fn (string $key, int $length): string => mb_substr(trim((string) ($data[$key] ?? '')), 0, $length);
        $number = $text('item_number', 255);
        $prices = [];

        foreach (['cost_price' => 'cost price', 'unit_price' => 'selling price', 'reorder_level' => 'reorder level'] as $key => $label) {
            $given = $data[$key] ?? null;
            if (($given === null || $given === '') && $key !== 'unit_price') {
                $given = 0;
            }
            if (! is_numeric($given) || $given < 0 || $given > self::LARGEST) {
                throw new DomainException("Enter a valid {$label}.");
            }
            $prices[$key] = (float) $given;
        }
        if ($text('name', 255) === '' || $text('category', 255) === '') {
            throw new DomainException('Enter a name and a category.');
        }

        return $this->inTransaction(function () use ($text, $number, $prices, $data): int {
            if ($number !== '' && $this->db->table('items')->where(['item_number' => $number, 'deleted' => 0])->countAllResults() > 0) {
                throw new DomainException('Another item already has this barcode.');
            }
            $supplier = (int) ($data['supplier_id'] ?? 0);
            $item     = $prices + [
                'name'         => $text('name', 255), 'category' => $text('category', 255), 'item_number' => $number === '' ? null : $number, 'description' => $text('description', 255),
                'supplier_id'  => $supplier > 0 && $this->db->table('suppliers')->where(['person_id' => $supplier, 'deleted' => 0])->countAllResults() > 0 ? $supplier : null,
                'stock_type'   => HAS_STOCK, 'item_type' => ITEM, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0,
                'qty_per_pack' => 1, 'pack_name' => 'Each', 'hsn_code' => '',
            ];
            if (! model(Item::class)->save_value($item)) {
                throw new DomainException('The item could not be saved.');
            }

            foreach (array_keys($this->placeNames()) as $place) {
                model(Item_quantity::class)->change_quantity($item['item_id'], $place, 0);
            }
            $settings = config(OSPOS::class)->settings;
            if (is_numeric($settings['default_tax_1_rate'] ?? null) && empty($settings['use_destination_based_tax'])) {
                $this->db->table('items_taxes')->insert(['item_id' => $item['item_id'], 'name' => $settings['default_tax_1_name'] ?: 'VAT', 'percent' => $settings['default_tax_1_rate']]);
            }

            return $item['item_id'];
        });
    }

    /**
     * How much of an item is in each place.
     *
     * @return array<string, float> by name of the place
     */
    public static function perPlace(int $itemId): array
    {
        $rows = db_connect()->table('stock_locations AS l')
            ->select('l.location_name, IFNULL(q.quantity, 0) AS quantity')
            ->join('item_quantities AS q', 'q.location_id = l.location_id AND q.item_id = ' . $itemId, 'left')
            ->where('l.deleted', 0)
            ->orderBy('l.location_id')
            ->get()->getResult();

        return array_map('floatval', array_column($rows, 'quantity', 'location_name'));
    }

    private function write(int $id, int $itemId, int $personId, callable $total): object
    {
        $this->inTransaction(function () use ($id, $itemId, $personId, $total): void {
            $count = $this->lockOpen($id);
            if ($this->items((int) $count->location_id)->where('i.item_id', $itemId)->countAllResults() === 0) {
                throw new DomainException('This item is not in the system, or its stock is not counted.');
            }
            $line     = $this->db->table('stock_count_lines')->where(['count_id' => $id, 'item_id' => $itemId])->get()->getRow();
            $quantity = round($total((float) ($line->quantity ?? 0)), 3);
            if ($quantity < 0 || $quantity > self::LARGEST) {
                throw new DomainException('Enter a number between 0 and 1,000,000.');
            }
            $this->db->table('stock_count_lines')->replace([
                'count_id'   => $id, 'item_id' => $itemId, 'quantity' => $quantity, 'expected' => $this->onHand($itemId, (int) $count->location_id),
                'scanned_by' => $personId, 'scanned_at' => date('Y-m-d H:i:s'),
            ]);
        });

        return $this->lines($id, $itemId)[0];
    }

    private function items(int $locationId): BaseBuilder
    {
        return $this->db->table('items AS i')
            ->select('i.item_id, i.name, i.item_number, i.category, i.cost_price, i.unit_price, IFNULL(q.quantity, 0) AS on_hand')
            ->join('item_quantities AS q', 'q.item_id = i.item_id AND q.location_id = ' . $locationId, 'left')
            ->where('i.deleted', 0)
            ->where('i.stock_type', HAS_STOCK);
    }

    private function query(): BaseBuilder
    {
        return $this->db->table('stock_counts AS c')
            ->select("c.*, l.location_name, t.location_name AS to_location_name, CONCAT(p.first_name, ' ', p.last_name) AS started_by_name, (SELECT COUNT(*) FROM " . $this->db->prefixTable('stock_count_lines') . ' x WHERE x.count_id = c.id) AS items', false)
            ->join('stock_locations AS l', 'l.location_id = c.location_id', 'left')
            ->join('stock_locations AS t', 't.location_id = c.to_location_id', 'left')
            ->join('people AS p', 'p.person_id = c.started_by', 'left');
    }

    /**
     * @return array<int, string>
     */
    private function placeNames(): array
    {
        return array_column($this->db->table('stock_locations')->where('deleted', 0)->orderBy('location_id')->get()->getResultArray(), 'location_name', 'location_id');
    }

    private function onHand(int $itemId, int $locationId): float
    {
        $row = $this->db->query('SELECT quantity FROM ' . $this->db->prefixTable('item_quantities') . ' WHERE item_id = ? AND location_id = ? FOR UPDATE', [$itemId, $locationId])->getRow();

        return (float) ($row->quantity ?? 0);
    }

    private function change(int $itemId, int $locationId, float $change, string $comment, int $personId): void
    {
        model(Item_quantity::class)->change_quantity($itemId, $locationId, $change);
        model(Inventory::class)->insert([
            'trans_date'     => date('Y-m-d H:i:s'), 'trans_items' => $itemId, 'trans_user' => $personId,
            'trans_location' => $locationId, 'trans_comment' => $comment, 'trans_inventory' => $change,
        ], false);
    }

    private function lockOpen(int $id): object
    {
        $count = $this->db->query('SELECT * FROM ' . $this->db->prefixTable('stock_counts') . ' WHERE id = ? FOR UPDATE', [$id])->getRow();
        if ($count === null || $count->status !== 'open') {
            throw new DomainException('This list is already finished. Start a new one.');
        }

        return $count;
    }

    private function close(int $id, string $status, int $personId): void
    {
        $this->db->table('stock_counts')->where('id', $id)->update(['status' => $status, 'finished_by' => $personId, 'finished_at' => date('Y-m-d H:i:s')]);
    }

    private function inTransaction(callable $work): mixed
    {
        $this->db->transBegin();

        try {
            $result = $work();
            if ($this->db->transStatus() === false) {
                throw new DomainException('It could not be saved. Please try again.');
            }
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }
}
