<?php

declare(strict_types=1);

namespace App\Models\Reports;

use CodeIgniter\Database\BaseConnection;

/**
 * What the business earned: sales less VAT, less what the goods cost, less
 * expenses. This computer and every branch that reports to it.
 */
class Profit_loss
{
    private const FINISHED = 's.sale_status = ' . COMPLETED . ' AND s.sale_type IN (' . SALE_TYPE_POS . ', ' . SALE_TYPE_INVOICE . ', ' . SALE_TYPE_RETURN . ') AND s.sale_time BETWEEN ? AND ?';

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @return array{sales: float, returns: float, vat: float, net: float, cost: float, damaged: float, gross: float, expenses: array<string, float>, spent: float, profit: float, count: int, no_cost: int, branches: bool}
     */
    public function getData(string $from, string $to): array
    {
        $decimals = totals_decimals();
        $amount   = 'CASE WHEN l.discount_type = ' . PERCENT . " THEN ROUND(l.quantity_purchased * l.item_unit_price, {$decimals}) - ROUND(l.quantity_purchased * l.item_unit_price * l.discount / 100, {$decimals})
            ELSE ROUND(l.quantity_purchased * l.item_unit_price, {$decimals}) - ROUND(l.quantity_purchased * l.discount, {$decimals}) END";
        // A return that went to the bin still cost money: only goods back on the shelf lower the cost of sales.
        $here = $this->row("SELECT SUM(IF(l.quantity_purchased > 0, {$amount}, 0)) AS sales, SUM(IF(l.quantity_purchased < 0, {$amount}, 0)) AS returns,
                SUM(l.quantity_purchased * l.item_cost_price) AS cost, SUM(IF(l.quantity_purchased < 0 AND l.restock = 0, -l.quantity_purchased * l.item_cost_price, 0)) AS damaged,
                COUNT(DISTINCT s.sale_id) AS sale_count, SUM(l.item_cost_price = 0 AND IFNULL(i.item_number, '') <> 'PRINT-JOB') AS no_cost
            FROM {sales} s JOIN {sales_items} l ON l.sale_id = s.sale_id LEFT JOIN {items} i ON i.item_id = l.item_id WHERE " . self::FINISHED, $from, $to);
        // tax_type 1 was charged on top of the price; the rest is inside it.
        $tax = $this->row("SELECT SUM(ROUND(t.item_tax_amount, {$decimals})) AS vat, SUM(IF(t.tax_type = 1, ROUND(t.item_tax_amount, {$decimals}), 0)) AS added
            FROM {sales} s JOIN {sales_items_taxes} t ON t.sale_id = s.sale_id WHERE " . self::FINISHED, $from, $to);
        $rounding = $this->row('SELECT SUM(y.payment_amount - y.cash_refund) AS total FROM {sales} s JOIN {sales_payments} y ON y.sale_id = s.sale_id AND y.cash_adjustment = 1 WHERE ' . self::FINISHED, $from, $to);
        $away     = $this->row('SELECT SUM(IF(s.sale_type <> ' . SALE_TYPE_RETURN . ', s.total, 0)) AS sales, SUM(IF(s.sale_type = ' . SALE_TYPE_RETURN . ', s.total, 0)) AS returns, SUM(s.tax) AS vat, SUM(s.cost) AS cost, COUNT(*) AS sale_count
            FROM {branch_sales} s JOIN {branches} b ON b.id = s.branch_id AND b.is_self = 0 WHERE ' . self::FINISHED, $from, $to);

        $sales   = (float) $here->sales + (float) $tax->added + (float) $rounding->total + (float) $away->sales;
        $returns = (float) $here->returns + (float) $away->returns;
        $vat     = (float) $tax->vat + (float) $away->vat;
        $damaged = (float) $here->damaged;
        $cost    = (float) $here->cost + (float) $away->cost;
        $net     = $sales + $returns - $vat;

        $expenses = [];

        foreach ($this->rows("SELECT IFNULL(c.category_name, 'Other') AS name, SUM(e.amount) AS total FROM {expenses} e LEFT JOIN {expense_categories} c ON c.expense_category_id = e.expense_category_id
            WHERE e.deleted = 0 AND e.date BETWEEN ? AND ? GROUP BY name ORDER BY name", $from, $to) as $row) {
            $expenses[$row->name] = round((float) $row->total, 2);
        }

        foreach ($this->rows("SELECT b.name, SUM(d.amount) AS total FROM {branch_documents} d JOIN {branches} b ON b.id = d.branch_id AND b.is_self = 0
            WHERE d.entity = 'expense' AND d.deleted = 0 AND d.doc_time BETWEEN ? AND ? GROUP BY b.id, b.name ORDER BY b.name", $from, $to) as $row) {
            $expenses["{$row->name}, all expenses"] = round((float) $row->total, 2);
        }
        $spent = array_sum($expenses);

        return [
            'sales'    => round($sales, 2), 'returns' => round($returns, 2), 'vat' => round($vat, 2), 'net' => round($net, 2), 'cost' => round($cost, 2), 'damaged' => round($damaged, 2),
            'gross'    => round($net - $cost - $damaged, 2), 'expenses' => $expenses, 'spent' => round($spent, 2), 'profit' => round($net - $cost - $damaged - $spent, 2),
            'count'    => (int) $here->sale_count + (int) $away->sale_count, 'no_cost' => (int) $here->no_cost,
            'branches' => (int) $away->sale_count > 0,
        ];
    }

    private function row(string $sql, string $from, string $to): object
    {
        return $this->rows($sql, $from, $to)[0];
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
