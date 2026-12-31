<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use CodeIgniter\Database\BaseConnection;

/**
 * Figures over all branches, from head office's copy of their records.
 */
class Branch_reports
{
    /**
     * Kinds of record that can be listed on the records page.
     */
    public const DOCUMENTS = [
        'expense' => 'Expenses', 'receiving' => 'Stock received', 'movement' => 'Stock movements', 'print_job' => 'Print jobs',
        'layby'   => 'Laybys', 'cashup' => 'Cash-ups', 'customer' => 'Customers',
    ];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return array<int, object> branch id => sales, returns, total, tax, cost, profit, expenses
     */
    public function salesByBranch(string $from, string $to): array
    {
        $rows = [];
        $sql  = 'SELECT branch_id, SUM(sale_type <> ' . SALE_TYPE_RETURN . ') AS sales, SUM(sale_type = ' . SALE_TYPE_RETURN . ') AS returns,
                SUM(total) AS total, SUM(tax) AS tax, SUM(cost) AS cost, SUM(total - tax - cost) AS profit
            FROM {branch_sales} WHERE sale_status = ' . COMPLETED . ' AND sale_time BETWEEN ? AND ? GROUP BY branch_id';

        foreach ($this->rows($sql, $this->period($from, $to)) as $row) {
            $row->expenses               = 0;
            $rows[(int) $row->branch_id] = $row;
        }

        foreach ($this->rows("SELECT branch_id, SUM(amount) AS total FROM {branch_documents} WHERE entity = 'expense' AND deleted = 0 AND doc_time BETWEEN ? AND ? GROUP BY branch_id", $this->period($from, $to)) as $row) {
            $rows[(int) $row->branch_id] ??= (object) ['branch_id' => $row->branch_id, 'sales' => 0, 'returns' => 0, 'total' => 0, 'tax' => 0, 'cost' => 0, 'profit' => 0];
            $rows[(int) $row->branch_id]->expenses = $row->total;
        }

        return $rows;
    }

    /**
     * @return list<object>
     */
    public function salesByDay(string $from, string $to, ?int $branchId = null): array
    {
        [$where, $binds] = $this->branchFilter('', $branchId, $this->period($from, $to));

        return $this->rows('SELECT DATE(sale_time) AS day, branch_id, SUM(total) AS total FROM {branch_sales} WHERE sale_status = ' . COMPLETED . " AND sale_time BETWEEN ? AND ?{$where} GROUP BY DATE(sale_time), branch_id ORDER BY day", $binds);
    }

    /**
     * @return list<object>
     */
    public function payments(string $from, string $to, ?int $branchId = null): array
    {
        [$where, $binds] = $this->branchFilter('p.', $branchId, $this->period($from, $to));

        return $this->rows('SELECT p.payment_type, SUM(p.amount) AS total, COUNT(DISTINCT p.branch_id, p.sale_id) AS sales FROM {branch_sale_payments} p
            JOIN {branch_sales} s ON s.branch_id = p.branch_id AND s.sale_id = p.sale_id
            WHERE s.sale_status = ' . COMPLETED . " AND s.sale_time BETWEEN ? AND ?{$where} GROUP BY p.payment_type ORDER BY total DESC", $binds);
    }

    /**
     * @return list<object>
     */
    public function topItems(string $from, string $to, ?int $branchId = null, int $limit = 15): array
    {
        [$where, $binds] = $this->branchFilter('i.', $branchId, $this->period($from, $to));

        return $this->rows('SELECT MAX(i.item_name) AS item_name, MAX(i.item_number) AS item_number, SUM(i.quantity) AS quantity, SUM(i.line_total) AS total, COUNT(DISTINCT i.branch_id) AS branches
            FROM {branch_sale_items} i JOIN {branch_sales} s ON s.branch_id = i.branch_id AND s.sale_id = i.sale_id
            WHERE s.sale_status = ' . COMPLETED . " AND s.sale_time BETWEEN ? AND ?{$where} GROUP BY IF(i.item_number <> '', i.item_number, i.item_name) ORDER BY total DESC LIMIT {$limit}", $binds);
    }

    /**
     * @return list<object>
     */
    public function recentSales(int $branchId, int $limit = 15): array
    {
        return $this->rows('SELECT * FROM {branch_sales} WHERE branch_id = ? AND sale_status = ' . COMPLETED . " ORDER BY sale_time DESC LIMIT {$limit}", [$branchId]);
    }

    /**
     * One row per product, whatever its local id in each branch. A shelf
     * shared by several computers counts once, as the main one has it.
     *
     * @return list<array{name:string,number:string,category:string,total:float,low:bool,branches:array<int,array{quantity:float,low:bool}>}>
     */
    public function stock(string $term, bool $lowOnly, int $limit = 300): array
    {
        $having = $lowOnly ? 'HAVING quantity <= reorder_level' : '';
        $like   = '%' . $this->db->escapeLikeString($term) . '%';
        $rows   = $this->rows("SELECT branch_id, IF(item_number <> '', item_number, item_name) AS product, MAX(item_name) AS item_name, MAX(item_number) AS item_number,
                MAX(category) AS category, SUM(quantity) AS quantity, MAX(reorder_level) AS reorder_level
            FROM {branch_stock} WHERE deleted = 0 AND branch_id NOT IN (SELECT id FROM {branches} WHERE shop_code <> '') AND (item_name LIKE ? ESCAPE '!' OR item_number LIKE ? ESCAPE '!' OR category LIKE ? ESCAPE '!')
            GROUP BY product, branch_id {$having} ORDER BY item_name, product", [$like, $like, $like]);
        $products = [];

        foreach ($rows as $row) {
            if (! isset($products[$row->product]) && count($products) >= $limit) {
                break;
            }
            $products[$row->product] ??= ['name' => $row->item_name, 'number' => $row->item_number, 'category' => $row->category, 'total' => 0.0, 'low' => false, 'branches' => []];
            $low                                                        = (float) $row->quantity <= (float) $row->reorder_level;
            $products[$row->product]['branches'][(int) $row->branch_id] = ['quantity' => (float) $row->quantity, 'low' => $low];
            $products[$row->product]['total'] += (float) $row->quantity;
            $products[$row->product]['low'] = $products[$row->product]['low'] || $low;
        }

        return array_values($products);
    }

    /**
     * @return array<int, float> branch id => value of the stock at cost
     */
    public function stockValue(): array
    {
        $rows = $this->rows("SELECT branch_id, SUM(quantity * cost_price) AS value FROM {branch_stock} WHERE deleted = 0 AND branch_id NOT IN (SELECT id FROM {branches} WHERE shop_code <> '') AND quantity > 0 GROUP BY branch_id", []);

        return array_map(floatval(...), array_column($rows, 'value', 'branch_id'));
    }

    /**
     * @return list<object>
     */
    public function documents(string $entity, string $from, string $to, ?int $branchId, string $term, int $limit = 300): array
    {
        [$where, $binds] = $this->branchFilter('', $branchId, [$entity]);
        // The customer list has no useful date.
        if ($entity !== 'customer') {
            $where .= ' AND doc_time BETWEEN ? AND ?';
            array_push($binds, ...$this->period($from, $to));
        }
        if ($term !== '') {
            $where .= " AND title LIKE ? ESCAPE '!'";
            $binds[] = '%' . $this->db->escapeLikeString($term) . '%';
        }

        return $this->rows("SELECT branch_id, record_id, doc_time, title, status, amount FROM {branch_documents} WHERE entity = ? AND deleted = 0{$where} ORDER BY doc_time DESC, record_id DESC LIMIT {$limit}", $binds);
    }

    /**
     * @return array{string, string}
     */
    private function period(string $from, string $to): array
    {
        return [$from . ' 00:00:00', $to . ' 23:59:59'];
    }

    private function branchFilter(string $alias, ?int $branchId, array $binds): array
    {
        return $branchId === null ? ['', $binds] : [" AND {$alias}branch_id = ?", [...$binds, $branchId]];
    }

    private function rows(string $sql, array $binds): array
    {
        $sql = preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $this->db->prefixTable($m[1]), $sql);

        return $this->db->query($sql, $binds)->getResult();
    }
}
