<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Sync\Sync_settings;
use App\Models\Appconfig;
use App\Models\Stock_location;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\OSPOS;
use RuntimeException;

/**
 * Replaces this shop's stock with the stock of its old till, "Retail Man POS",
 * from that program's stock.csv and sgroup.csv. Sales, customers and reports
 * stay: items that are not in the file are taken off sale, not erased.
 */
class Stock_replacement
{
    private const COLUMNS = ['INTERNAL', 'PART_NO', 'DESC', 'DESC1', 'TYPE', 'GROUP', 'PRICE1', 'COST', 'QTY'];

    private readonly BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * Read the two files without changing anything.
     *
     * @return array{items: list<array<string, mixed>>, notes: array<string, list<string>>}
     */
    public function read(string $stockFile, string $groupFile): array
    {
        $groups = [];

        foreach ($this->rows($groupFile, ['INTERNAL', 'NAME'], 'sgroup.csv') as $row) {
            $groups[$row['INTERNAL']] = $row['NAME'];
        }

        $items = [];
        $notes = ['negative' => [], 'no_price' => [], 'below_cost' => [], 'shared_code' => [], 'no_category' => []];
        $codes = [];

        foreach ($this->rows($stockFile, self::COLUMNS, 'stock.csv') as $row) {
            // The old till marks an item it no longer sells with a "~".
            $retired = str_starts_with($row['PART_NO'], '~') || str_starts_with($row['DESC'], '~');
            $clean   = static fn (string $text): string => trim((string) preg_replace('/\s+/', ' ', ltrim($text, '~ ')));
            $name    = $clean($row['DESC']);
            $more    = $clean($row['DESC1']);
            if ($more !== '' && ! str_contains(mb_strtolower($name), mb_strtolower($more))) {
                $name = trim("{$name} {$more}");
            }
            $code = ltrim($row['PART_NO'], '~ ');
            $name = mb_substr($name !== '' ? $name : $code, 0, 255);
            if ($name === '') {
                throw new RuntimeException("Item {$row['INTERNAL']} in stock.csv has no name and no part number.");
            }

            $service  = $row['TYPE'] === 'S';
            $quantity = $service ? 0.0 : $this->number($row['QTY'], $name);
            $item     = [
                'code'     => mb_substr($code, 0, 255),
                'name'     => $name,
                'category' => mb_substr($groups[$row['GROUP']] ?? '', 0, 255) ?: 'UNCATEGORISED',
                'cost'     => round($this->number($row['COST'], $name), 2),
                'price'    => round($this->number($row['PRICE1'], $name), 2),
                'quantity' => max(0.0, round($quantity, 3)),
                'service'  => $service,
                'retired'  => $retired,
            ];

            if (! $retired) {
                if ($quantity < 0) {
                    $notes['negative'][] = "{$name} ({$quantity})";
                }
                if ($item['price'] <= 0) {
                    $notes['no_price'][] = $name;
                } elseif ($item['cost'] > $item['price']) {
                    $notes['below_cost'][] = "{$name} (cost {$item['cost']}, price {$item['price']})";
                }
                if ($item['category'] === 'UNCATEGORISED') {
                    $notes['no_category'][] = $name;
                }
                // One code can only scan as one item: the one with more stock keeps it.
                $key = mb_strtolower($item['code']);
                if ($key !== '' && isset($codes[$key])) {
                    $other                  = $codes[$key];
                    $loser                  = $items[$other]['quantity'] >= $item['quantity'] ? count($items) : $other;
                    $notes['shared_code'][] = "{$item['code']}: " . ($loser === $other ? $items[$other]['name'] : $name);
                    if ($loser === $other) {
                        $items[$other]['code'] = '';
                        $codes[$key]           = count($items);
                    } else {
                        $item['code'] = '';
                    }
                } elseif ($key !== '') {
                    $codes[$key] = count($items);
                }
            }
            $items[] = $item;
        }
        if ($items === []) {
            throw new RuntimeException('stock.csv has no items in it.');
        }

        return ['items' => $items, 'notes' => $notes];
    }

    /**
     * @param list<array<string, mixed>> $items   from read()
     * @param float|null                 $vat     the VAT rate already inside every price, or null to add none
     * @param bool                       $retired load the items the old till no longer sold, too
     *
     * @return array{added: int, updated: int, removed: int, backup: string}
     */
    public function replace(array $items, ?float $vat, bool $retired, int $employeeId): array
    {
        if ((new Sync_settings($this->db))->role() === Sync_settings::BRANCH) {
            throw new RuntimeException('This is a branch: its items come from head office. Load the stock there.');
        }
        if (! $retired) {
            $items = array_values(array_filter($items, static fn (array $item): bool => ! $item['retired']));
        }
        $backup = $this->backup();

        $location = model(Stock_location::class)->get_main_location_id();
        $now      = date('Y-m-d H:i:s');
        $byCode   = [];
        $byName   = [];
        $old      = [];

        foreach ($this->db->table('items')->select('item_id, item_number, name')->where(['deleted' => 0, 'item_type' => ITEM])->orderBy('item_id', 'DESC')->get()->getResult() as $row) {
            $old[(int) $row->item_id] = true;
            if (trim((string) $row->item_number) !== '') {
                $byCode[mb_strtolower(trim($row->item_number))] = (int) $row->item_id;
            } else {
                $byName[mb_strtolower($row->name)] = (int) $row->item_id;
            }
        }
        $onHand = [];

        foreach ($this->db->table('item_quantities')->where('quantity !=', 0)->get()->getResult() as $row) {
            $onHand[(int) $row->item_id][(int) $row->location_id] = (float) $row->quantity;
        }

        // The till finds an item by its code or by its number. New numbers start
        // above every short code, so that typing one can never find another item.
        $codes  = array_filter(array_column($items, 'code'), static fn (string $code): bool => preg_match('/^\d{1,6}$/', $code) === 1);
        $nextId = max([(int) $this->db->table('items')->selectMax('item_id', 'id')->get()->getRow()->id, ...array_map(intval(...), $codes)]) + 1;

        $this->db->transException(true)->transStart();
        $new     = $quantities = $history = $taxes = $taxed = [];
        $updated = 0;

        foreach ($items as $item) {
            $match = $item['code'] !== '' ? $byCode[mb_strtolower($item['code'])] ?? null : $byName[mb_strtolower($item['name'])] ?? null;
            if ($match !== null && ! isset($old[$match])) {
                $match = null;
            }
            $data = [
                'name'       => $item['name'], 'category' => $item['category'], 'cost_price' => $item['cost'], 'unit_price' => $item['price'],
                'stock_type' => $item['service'] ? HAS_NO_STOCK : HAS_STOCK,
            ];
            $itemId = $match ?? $nextId++;
            if ($match !== null) {
                $this->db->table('items')->where('item_id', $match)->update($data);
                unset($old[$match]);
                $updated++;
            } else {
                $new[] = ['item_id' => $itemId, 'item_number' => $item['code'] === '' ? null : $item['code']] + $data + [
                    'description' => '', 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0,
                    'deleted'     => 0, 'item_type' => ITEM, 'qty_per_pack' => 1, 'pack_name' => 'Each', 'low_sell_item_id' => $itemId, 'hsn_code' => '',
                ];
            }

            $before = $onHand[$itemId] ?? [];
            $before[$location] ??= 0.0;

            foreach ($before as $at => $quantity) {
                $target       = $at === $location ? $item['quantity'] : 0.0;
                $quantities[] = ['item_id' => $itemId, 'location_id' => $at, 'quantity' => $target];
                // The Stock page only lists items that have a stock history.
                if ($target !== $quantity || $match === null) {
                    $history[] = $this->movement($itemId, $at, $target - $quantity, $employeeId, $now, 'Stock loaded from the old till');
                }
            }
            $taxed[] = $itemId;
            if ($vat !== null) {
                $taxes[] = ['item_id' => $itemId, 'name' => 'VAT', 'percent' => $vat];
            }
        }

        $gone = array_keys($old);

        foreach ($gone as $itemId) {
            foreach ($onHand[$itemId] ?? [] as $at => $quantity) {
                $quantities[] = ['item_id' => $itemId, 'location_id' => $at, 'quantity' => 0];
                $history[]    = $this->movement($itemId, $at, -$quantity, $employeeId, $now, 'Outdated stock cleared');
            }
        }

        foreach (array_chunk($gone, 500) as $ids) {
            $this->db->table('items')->whereIn('item_id', $ids)->update(['deleted' => 1]);
        }

        foreach (array_chunk($new, 200) as $rows) {
            $this->db->table('items')->insertBatch($rows);
        }

        foreach (array_chunk($quantities, 500) as $rows) {
            $values = implode(', ', array_map(static fn (array $q): string => sprintf('(%d, %d, %.3F)', $q['item_id'], $q['location_id'], $q['quantity']), $rows));
            $this->db->query('INSERT INTO ' . $this->db->prefixTable('item_quantities') . " (item_id, location_id, quantity) VALUES {$values} ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)");
        }

        foreach (array_chunk($history, 500) as $rows) {
            $this->db->table('inventory')->insertBatch($rows);
        }

        foreach (array_chunk($taxed, 500) as $ids) {
            $this->db->table('items_taxes')->whereIn('item_id', $ids)->delete();
        }

        foreach (array_chunk($taxes, 500) as $rows) {
            $this->db->table('items_taxes')->insertBatch($rows);
        }
        if ($vat !== null) {
            model(Appconfig::class)->batch_save(['tax_included' => '1', 'default_tax_1_name' => 'VAT', 'default_tax_1_rate' => (string) $vat]);
        }
        $this->db->transComplete();
        if ($vat !== null) {
            config(OSPOS::class)->update_settings();
        }

        return ['added' => count($new), 'updated' => $updated, 'removed' => count($gone), 'backup' => $backup];
    }

    /**
     * What was in stock before, to look things up in later.
     */
    private function backup(): string
    {
        $path = WRITEPATH . 'backups/stock-before-' . date('Ymd-His') . '.csv';
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0750, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException('The current stock could not be saved first, so nothing was changed.');
        }
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('The current stock could not be saved first, so nothing was changed.');
        }
        fputcsv($file, ['item_id', 'code', 'name', 'category', 'cost', 'price', 'location', 'quantity'], ',', '"', '');
        $rows = $this->db->table('items AS i')->select('i.item_id, i.item_number, i.name, i.category, i.cost_price, i.unit_price, l.location_name, q.quantity')
            ->join('item_quantities AS q', 'q.item_id = i.item_id', 'left')->join('stock_locations AS l', 'l.location_id = q.location_id', 'left')
            ->where('i.deleted', 0)->orderBy('i.item_id')->get()->getResultArray();

        foreach ($rows as $row) {
            fputcsv($file, $row, ',', '"', '');
        }
        fclose($file);

        return $path;
    }

    private function movement(int $itemId, int $location, float $change, int $employeeId, string $now, string $comment): array
    {
        return ['trans_items' => $itemId, 'trans_user' => $employeeId, 'trans_date' => $now, 'trans_comment' => $comment, 'trans_location' => $location, 'trans_inventory' => round($change, 3)];
    }

    /**
     * @return iterable<array<string, string>>
     */
    private function rows(string $path, array $needed, string $name): iterable
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException("{$name} could not be opened.");
        }
        $head = fgetcsv($file, null, ',', '"', '') ?: [];
        $head = array_map(static fn (?string $column): string => strtoupper(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $column), ' "')), $head);
        if (array_diff($needed, $head) !== []) {
            fclose($file);

            throw new RuntimeException("The file chosen as {$name} is not that file: it has no column " . implode(', ', array_diff($needed, $head)) . '.');
        }

        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($head)) {
                fclose($file);

                throw new RuntimeException("{$name} is damaged near \"" . mb_substr(implode(',', $row), 0, 60) . '".');
            }

            yield array_map(static fn (string $value): string => trim(mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252')), array_combine($head, $row));
        }
        fclose($file);
    }

    private function number(string $value, string $item): float
    {
        if ($value === '') {
            return 0.0;
        }
        if (! is_numeric($value)) {
            throw new RuntimeException("\"{$item}\" has \"{$value}\" where a number should be.");
        }

        return (float) $value;
    }
}
