<?php

declare(strict_types=1);

namespace App\Models\Reports;

use CodeIgniter\Database\BaseConnection;

/**
 * Opening stock, what came in and went out, and closing stock, from the
 * record of every stock movement. Valued at what each item costs today.
 */
class Stock_account
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @return array{rows: list<array<string, float|string>>, totals: array<string, float>, since: string|null, no_cost: int}
     */
    public function getData(string $from, string $to, bool $perItem = false, int $locationId = 0): array
    {
        $t = fn (string $table): string => $this->db->prefixTable($table);
        // Movements from another computer of the shop keep their own words, with its name added at the end.
        $kind = "CASE WHEN v.trans_date < ? THEN 'opening'
            WHEN v.trans_comment LIKE 'POS %' OR v.trans_comment LIKE 'Deleting sale %' THEN 'sold'
            WHEN v.trans_comment LIKE 'RECV %' OR v.trans_comment LIKE 'Deleting receiving %' OR v.trans_comment LIKE 'Stock loaded%' OR v.trans_comment IN ('Initial stock import', 'Stock import update') THEN 'received'
            WHEN v.trans_comment LIKE 'Print %' THEN 'printing' ELSE 'adjusted' END";
        $columns = '';

        foreach (['opening', 'received', 'sold', 'printing', 'adjusted'] as $name) {
            $columns .= ", SUM(IF(m.kind = '{$name}', m.quantity, 0)) AS {$name}_qty, SUM(IF(m.kind = '{$name}', ROUND(m.quantity * i.cost_price, 4), 0)) AS {$name}";
        }
        $binds = [$from . ' 00:00:00', $to . ' 23:59:59'];
        $where = '';
        if ($locationId > 0) {
            $where   = ' AND v.trans_location = ?';
            $binds[] = $locationId;
        }
        $group = $perItem ? 'i.item_id' : 'i.category';
        $rows  = $this->db->query("SELECT i.category, MAX(i.name) AS name, MAX(i.item_number) AS number, SUM(i.cost_price = 0) AS no_cost{$columns}
            FROM (SELECT v.trans_items, {$kind} AS kind, SUM(v.trans_inventory) AS quantity FROM {$t('inventory')} v WHERE v.trans_date <= ?{$where} GROUP BY v.trans_items, kind) m
            JOIN {$t('items')} i ON i.item_id = m.trans_items AND i.stock_type = " . HAS_STOCK . "
            GROUP BY {$group}, i.category ORDER BY i.category, name", $binds)->getResultArray();

        $totals = array_fill_keys(['opening', 'received', 'sold', 'printing', 'adjusted', 'closing', 'opening_qty', 'received_qty', 'sold_qty', 'printing_qty', 'adjusted_qty', 'closing_qty'], 0.0);
        $lines  = [];

        foreach ($rows as $row) {
            $line = ['category' => (string) $row['category'], 'name' => (string) $row['name'], 'number' => (string) $row['number']];

            foreach (['', '_qty'] as $suffix) {
                $line['closing' . $suffix] = 0.0;

                foreach (['opening', 'received', 'sold', 'printing', 'adjusted'] as $name) {
                    $line[$name . $suffix] = round((float) $row[$name . $suffix], 3);
                    $line['closing' . $suffix] += $line[$name . $suffix];
                }
            }

            foreach ($totals as $name => $sum) {
                $totals[$name] = $sum + $line[$name];
            }
            if (array_filter(array_intersect_key($line, $totals), static fn (float $value): bool => abs($value) >= 0.0005) !== []) {
                $lines[] = $line;
            }
        }
        $noCost = $this->db->query("SELECT COUNT(DISTINCT i.item_id) AS n FROM {$t('items')} i JOIN {$t('item_quantities')} q ON q.item_id = i.item_id
            WHERE i.deleted = 0 AND i.stock_type = " . HAS_STOCK . ' AND i.cost_price = 0 AND q.quantity <> 0')->getRow();

        return [
            'rows'    => $lines, 'totals' => array_map(static fn (float $sum): float => round($sum, 2), $totals),
            'since'   => $this->db->table('inventory')->selectMin('trans_date', 'first')->get()->getRow()->first ?? null,
            'no_cost' => (int) ($noCost->n ?? 0),
        ];
    }
}
