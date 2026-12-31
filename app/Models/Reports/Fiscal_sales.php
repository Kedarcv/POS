<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;

/**
 * Completed sales split into what needs a ZIMRA fiscal receipt and what does
 * not, for this computer and every branch that reports to it.
 */
class Fiscal_sales
{
    public const ALL    = 'all';
    public const FISCAL = 'fiscal';
    public const OTHER  = 'other';

    /**
     * Longer lists are cut on screen; the totals always cover everything.
     */
    public const MOST_LINES = 3000;

    private const COMPLETED_SALES = 's.sale_status = ' . COMPLETED . ' AND s.sale_type IN (' . SALE_TYPE_POS . ', ' . SALE_TYPE_INVOICE . ', ' . SALE_TYPE_RETURN . ') AND s.sale_time BETWEEN ? AND ?';

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @return array{sales: list<object>, count: int, fiscal: float, receipted: float, missing: float, other: float, total: float, branches: bool}
     */
    public function getData(string $from, string $to, string $kind = self::ALL): array
    {
        $branches = $this->fromBranches($from, $to);
        $sales    = [...$this->fromHere($from, $to), ...$branches];
        $sums     = ['fiscal' => 0.0, 'receipted' => 0.0, 'missing' => 0.0, 'other' => 0.0, 'total' => 0.0];
        $wanted   = [];

        foreach ($sales as $sale) {
            $sale->fiscal    = round((float) $sale->fiscal, 2);
            $sale->total     = round((float) $sale->total, 2);
            $sale->other     = round($sale->total - $sale->fiscal, 2);
            $sale->has_lines = $sale->fiscal_lines > 0;
            if (($kind === self::FISCAL && ! $sale->has_lines) || ($kind === self::OTHER && $sale->other_lines < 1)) {
                continue;
            }
            $wanted[] = $sale;
            $sums['fiscal'] += $sale->fiscal;
            $sums[$sale->zimra_no === null ? 'missing' : 'receipted'] += $sale->fiscal;
            $sums['other'] += $sale->other;
            $sums['total'] += $sale->total;
        }
        usort($wanted, static fn (object $a, object $b): int => [$a->sale_time, $a->sale_id] <=> [$b->sale_time, $b->sale_id]);

        return ['sales' => array_slice($wanted, 0, self::MOST_LINES), 'count' => count($wanted), 'branches' => $branches !== []] + array_map(static fn (float $sum): float => round($sum, 2), $sums);
    }

    /**
     * @return list<object>
     */
    private function fromHere(string $from, string $to): array
    {
        $decimals = totals_decimals();
        $amount   = 'CASE WHEN l.discount_type = ' . PERCENT . " THEN ROUND(l.quantity_purchased * l.item_unit_price, {$decimals}) - ROUND(l.quantity_purchased * l.item_unit_price * l.discount / 100, {$decimals})
            ELSE ROUND(l.quantity_purchased * l.item_unit_price, {$decimals}) - ROUND(l.quantity_purchased * l.discount, {$decimals}) END";
        $rows = $this->rows("SELECT s.sale_id, s.sale_time, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS cashier,
                SUM(IF(l.fiscal = 1, {$amount}, 0)) AS fiscal, SUM({$amount}) AS total, SUM(l.fiscal = 1) AS fiscal_lines, SUM(l.fiscal = 0) AS other_lines,
                GROUP_CONCAT(IF(l.fiscal = 1, i.name, NULL) ORDER BY l.line SEPARATOR ', ') AS fiscal_items, GROUP_CONCAT(IF(l.fiscal = 0, i.name, NULL) ORDER BY l.line SEPARATOR ', ') AS other_items,
                MAX(IF(z.status IN ('ISSUED', 'SUBMITTED'), z.receipt_global_no, NULL)) AS zimra_no, MAX(z.status) AS zimra_status
            FROM {sales} s JOIN {sales_items} l ON l.sale_id = s.sale_id LEFT JOIN {items} i ON i.item_id = l.item_id
            LEFT JOIN {people} p ON p.person_id = s.employee_id LEFT JOIN {zimra_receipts} z ON z.sale_id = s.sale_id
            WHERE " . self::COMPLETED_SALES . ' GROUP BY s.sale_id', $from, $to);
        // Tax charged on top of the price, and the rounding of cash sales.
        $tax = $this->rows("SELECT s.sale_id, SUM(IF(l.fiscal = 1, ROUND(t.item_tax_amount, {$decimals}), 0)) AS fiscal, SUM(ROUND(t.item_tax_amount, {$decimals})) AS total
            FROM {sales} s JOIN {sales_items_taxes} t ON t.sale_id = s.sale_id AND t.tax_type = 1 JOIN {sales_items} l ON l.sale_id = t.sale_id AND l.item_id = t.item_id AND l.line = t.line
            WHERE " . self::COMPLETED_SALES . ' GROUP BY s.sale_id', $from, $to);
        $rounding = $this->rows('SELECT s.sale_id, SUM(y.payment_amount - y.cash_refund) AS total FROM {sales} s JOIN {sales_payments} y ON y.sale_id = s.sale_id AND y.cash_adjustment = 1
            WHERE ' . self::COMPLETED_SALES . ' GROUP BY s.sale_id', $from, $to);
        $tax      = array_column($tax, null, 'sale_id');
        $rounding = array_column($rounding, 'total', 'sale_id');
        $self     = (string) (model(Branch::class)->getSelf()->name ?? '');

        foreach ($rows as $row) {
            $round       = (float) ($rounding[$row->sale_id] ?? 0);
            $row->branch = $self;
            $row->fiscal += (float) ($tax[$row->sale_id]->fiscal ?? 0) + ($row->fiscal_lines > 0 ? $round : 0);
            $row->total += (float) ($tax[$row->sale_id]->total ?? 0) + $round;
        }

        return $rows;
    }

    /**
     * @return list<object>
     */
    private function fromBranches(string $from, string $to): array
    {
        return $this->rows("SELECT s.sale_id, s.sale_time, s.employee_name AS cashier, IFNULL(s.fiscal_total, s.total) AS fiscal, s.total, s.zimra_no, IF(s.zimra_no IS NULL, NULL, 'SUBMITTED') AS zimra_status,
                IF(s.fiscal_total IS NULL OR s.fiscal_total <> 0 OR s.total = 0, 1, 0) AS fiscal_lines, IF(s.fiscal_total IS NOT NULL AND s.fiscal_total <> s.total, 1, 0) AS other_lines,
                GROUP_CONCAT(i.item_name ORDER BY i.line SEPARATOR ', ') AS fiscal_items, GROUP_CONCAT(i.item_name ORDER BY i.line SEPARATOR ', ') AS other_items, b.name AS branch
            FROM {branch_sales} s JOIN {branches} b ON b.id = s.branch_id AND b.is_self = 0 LEFT JOIN {branch_sale_items} i ON i.branch_id = s.branch_id AND i.sale_id = s.sale_id
            WHERE " . self::COMPLETED_SALES . ' GROUP BY s.branch_id, s.sale_id', $from, $to);
    }

    /**
     * @return list<object>
     */
    private function rows(string $sql, string $from, string $to): array
    {
        $sql = preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $this->db->prefixTable($m[1]), $sql);

        return $this->db->query($sql, [$from . ' 00:00:00', $to . ' 23:59:59'])->getResult();
    }
}
