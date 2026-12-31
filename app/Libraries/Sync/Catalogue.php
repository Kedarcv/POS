<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Item;
use CodeIgniter\Database\BaseConnection;

/**
 * Items as head office defines them, and finding or making the matching item
 * on this install. Stock quantities are never part of it.
 */
class Catalogue
{
    private const COLUMNS = ['name', 'category', 'item_number', 'description', 'cost_price', 'unit_price', 'reorder_level', 'receiving_quantity',
        'allow_alt_description', 'is_serialized', 'stock_type', 'item_type', 'qty_per_pack', 'pack_name', 'hsn_code', 'fiscal', 'deleted'];

    private const PRICE_COLUMNS = ['name', 'job_type', 'material', 'print_method', 'machine', 'size_description', 'min_quantity', 'price_per_unit', 'setup_fee', 'currency', 'is_active',
        'price_basis', 'max_width_mm', 'max_height_mm', 'min_charge'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Changes whenever any item or its tax changes, so branches only download when there is something new.
     */
    public function fingerprint(): string
    {
        $items = $this->db->prefixTable('items');
        $taxes = $this->db->prefixTable('items_taxes');
        $list  = implode(', ', array_map(static fn (string $c): string => "IFNULL({$c}, '')", self::COLUMNS));
        $a     = $this->db->query("SELECT COUNT(*) AS n, IFNULL(SUM(CRC32(CONCAT_WS('|', item_id, {$list}))), 0) AS s FROM {$items}")->getRow();
        $b     = $this->db->query("SELECT COUNT(*) AS n, IFNULL(SUM(CRC32(CONCAT_WS('|', item_id, name, percent))), 0) AS s FROM {$taxes}")->getRow();

        return md5("{$a->n}:{$a->s}:{$b->n}:{$b->s}:" . json_encode([$this->prices(), $this->machines()]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function page(int $after, int $limit = 300): array
    {
        $items = $this->db->table('items')->select('item_id, ' . implode(', ', self::COLUMNS))
            ->where('item_id >', $after)->orderBy('item_id', 'ASC')->limit($limit)->get()->getResultArray();
        if ($items === []) {
            return [];
        }
        $taxes = [];

        foreach ($this->db->table('items_taxes')->whereIn('item_id', array_column($items, 'item_id'))->get()->getResultArray() as $tax) {
            $taxes[$tax['item_id']][] = ['name' => $tax['name'], 'percent' => $tax['percent']];
        }

        return array_map(static fn (array $item): array => $item + ['taxes' => $taxes[$item['item_id']] ?? []], $items);
    }

    /**
     * The print shop's price list.
     *
     * @return list<array<string, mixed>>
     */
    public function prices(): array
    {
        return $this->db->table('print_pricing')->select(implode(', ', self::PRICE_COLUMNS))->orderBy('id', 'ASC')->get()->getResultArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function machines(): array
    {
        return $this->db->table('print_machines')->select('name, machine_type')->where('status', 'active')->orderBy('name', 'ASC')->get()->getResultArray();
    }

    /**
     * Take over the server's price list, and add machines this computer does not know.
     */
    public function applyPrintShop(array $prices, array $machines): void
    {
        $columns = array_flip(self::PRICE_COLUMNS);
        $now     = date('Y-m-d H:i:s');
        $rows    = array_map(static fn (array $row): array => array_intersect_key($row, $columns) + ['created_at' => $now, 'updated_at' => $now], array_values($prices));
        $this->db->transException(true)->transStart();
        // An empty list means nobody filled it in at the server yet.
        if ($rows !== []) {
            $this->db->table('print_pricing')->where('id >', 0)->delete();
            $this->db->table('print_pricing')->insertBatch($rows);
        }

        foreach ($machines as $machine) {
            if ($this->db->table('print_machines')->where('name', (string) $machine['name'])->countAllResults() === 0) {
                $this->db->table('print_machines')->insert(['name' => (string) $machine['name'], 'machine_type' => (string) $machine['machine_type'], 'status' => 'active', 'created_at' => $now]);
            }
        }
        $this->db->transComplete();
    }

    /**
     * Create or update the local item that stands for a head office item.
     */
    public function apply(array $remote): void
    {
        $hqId = (int) $remote['item_id'];
        $data = array_intersect_key($remote, array_flip(self::COLUMNS));
        $map  = $this->db->table('sync_item_map')->where('hq_item_id', $hqId)->get()->getRow();

        $this->db->transException(true)->transStart();

        $itemId = $map !== null ? (int) $map->item_id : $this->find($data, true);
        if ($itemId === null) {
            if (empty($data['deleted'])) {
                $itemId = $this->create($data);
            }
        } else {
            // Head office stopped selling it, but there is still some on the shelf here.
            if (! empty($data['deleted']) && $this->onHand($itemId) !== 0) {
                unset($data['deleted']);
            }
            $this->db->table('items')->where('item_id', $itemId)->update($data);
        }

        if ($itemId !== null) {
            if ($map === null) {
                $this->db->table('sync_item_map')->replace(['hq_item_id' => $hqId, 'item_id' => $itemId]);
            }
            $this->db->table('items_taxes')->where('item_id', $itemId)->delete();

            foreach ($remote['taxes'] ?? [] as $tax) {
                $this->db->table('items_taxes')->insert(['item_id' => $itemId, 'name' => $tax['name'], 'percent' => $tax['percent']]);
            }
        }
        $this->db->transComplete();
    }

    /**
     * The local item for something another branch sent us.
     */
    public function findOrCreate(array $data): int
    {
        return $this->find($data) ?? $this->create(array_intersect_key($data, array_flip(self::COLUMNS)));
    }

    private function find(array $data, bool $unmappedOnly = false): ?int
    {
        $number = trim((string) ($data['item_number'] ?? ''));

        foreach ($number !== '' ? [['item_number' => $number]] : [['name' => $data['name']]] as $match) {
            $builder = $this->db->table('items AS i')->select('i.item_id')->where('i.deleted', 0)->orderBy('i.item_id', 'ASC')->limit(1);

            foreach ($match as $column => $value) {
                $builder->where("i.{$column}", $value);
            }
            if ($unmappedOnly) {
                $builder->join('sync_item_map AS m', 'm.item_id = i.item_id', 'left')->where('m.item_id', null);
            }
            $row = $builder->get()->getRow();
            if ($row !== null) {
                return (int) $row->item_id;
            }
        }

        return null;
    }

    private function create(array $data): int
    {
        $data += ['category' => '', 'description' => '', 'cost_price' => 0, 'unit_price' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0];
        model(Item::class)->save_value($data);

        foreach ($this->db->table('stock_locations')->where('deleted', 0)->get()->getResult() as $location) {
            $this->db->table('item_quantities')->ignore(true)->insert(['item_id' => $data['item_id'], 'location_id' => $location->location_id, 'quantity' => 0]);
        }

        return (int) $data['item_id'];
    }

    private function onHand(int $itemId): float
    {
        return (float) $this->db->table('item_quantities')->selectSum('quantity')->where('item_id', $itemId)->get()->getRow()->quantity;
    }
}
