<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Libraries\Tax_lib;
use CodeIgniter\Database\BaseConnection;

/**
 * The current state of one local record in the form head office stores it.
 * Always the whole record, so sending it twice does no harm.
 */
class Snapshot
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return array<string, mixed>|null null when the record no longer exists
     */
    public function build(string $entity, int $id, int $subId = 0): ?array
    {
        return match ($entity) {
            'sale'      => $this->sale($id),
            'stock'     => $this->stock($id, $subId)[0] ?? null,
            'item'      => ($rows = $this->stock($id)) === [] ? null : ['rows' => $rows],
            'receiving' => $this->receiving($id),
            'expense'   => $this->document(
                'SELECT e.*, c.category_name, s.company_name AS supplier FROM {expenses} e LEFT JOIN {expense_categories} c ON c.expense_category_id = e.expense_category_id
                 LEFT JOIN {suppliers} s ON s.person_id = e.supplier_id WHERE e.expense_id = ?',
                $id,
                static fn (array $r): array => [$r['date'], trim($r['category_name'] . ': ' . $r['description'], ': '), $r['payment_type'], $r['amount'], (int) $r['deleted']],
            ),
            // The copy a print shop works from is reported by the computer that took the job.
            'print_job' => (int) ($this->row('SELECT COUNT(*) AS n FROM {print_job_links} WHERE print_job_id = ? AND is_origin = 0', [$id])['n'] ?? 0) > 0 ? null : $this->document(
                "SELECT j.*, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS customer FROM {print_jobs} j LEFT JOIN {people} p ON p.person_id = j.customer_id WHERE j.id = ?",
                $id,
                static fn (array $r): array => [$r['created_at'], $r['job_number'] . ' ' . $r['quantity'] . ' x ' . $r['job_type'], $r['status'], $r['total_cost'], 0],
            ),
            'layby' => $this->document(
                "SELECT l.*, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS customer FROM {layby_plans} l LEFT JOIN {people} p ON p.person_id = l.customer_id WHERE l.id = ?",
                $id,
                static fn (array $r): array => [$r['created_at'], $r['layby_number'] . ' ' . $r['customer'], $r['status'], $r['balance'], 0],
            ),
            'cashup' => $this->document(
                "SELECT c.*, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS employee FROM {cash_up} c LEFT JOIN {people} p ON p.person_id = c.close_employee_id WHERE c.cashup_id = ?",
                $id,
                static fn (array $r): array => [$r['close_date'] ?? $r['open_date'], 'Cash-up ' . $r['employee'], $r['close_date'] === null ? 'open' : 'closed', $r['closed_amount_total'], (int) $r['deleted']],
            ),
            'movement' => $this->movement(
                "SELECT m.*, i.name AS item_name, i.item_number, l.location_name, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS employee FROM {inventory} m
                 LEFT JOIN {items} i ON i.item_id = m.trans_items LEFT JOIN {stock_locations} l ON l.location_id = m.trans_location
                 LEFT JOIN {people} p ON p.person_id = m.trans_user WHERE m.trans_id = ?",
                $id,
                static fn (array $r): array => [$r['trans_date'], $r['item_name'] . ': ' . $r['trans_comment'], $r['location_name'], $r['trans_inventory'], 0],
            ),
            'customer' => $this->document(
                'SELECT c.person_id, c.company_name, c.account_number, c.deleted, c.date, p.first_name, p.last_name, p.phone_number, p.email, p.city FROM {customers} c
                 JOIN {people} p ON p.person_id = c.person_id WHERE c.person_id = ?',
                $id,
                static fn (array $r): array => [$r['date'], trim($r['first_name'] . ' ' . $r['last_name'] . ' ' . $r['company_name']), (string) $r['phone_number'], 0, (int) $r['deleted']],
            ),
            default => null,
        };
    }

    /**
     * Movements that came from another computer of this shop are reported by that one.
     */
    private function movement(string $sql, int $id, callable $summary): ?array
    {
        $row = $this->row($sql, [$id]);
        if ($row === null || $row['remote_code'] !== null) {
            return null;
        }
        $move = (new Shop_stock($this->db))->describe($row);

        return $this->asDocument($summary($row), $row) + ($move === null ? [] : ['move' => $move]);
    }

    private function sale(int $id): ?array
    {
        $sale = $this->row(
            "SELECT s.sale_time, s.sale_status, s.sale_type, s.invoice_number, s.comment,
                TRIM(CONCAT(IFNULL(c.first_name, ''), ' ', IFNULL(c.last_name, ''))) AS customer_name, TRIM(CONCAT(e.first_name, ' ', e.last_name)) AS employee_name
             FROM {sales} s LEFT JOIN {people} c ON c.person_id = s.customer_id LEFT JOIN {people} e ON e.person_id = s.employee_id WHERE s.sale_id = ?",
            [$id],
        );
        if ($sale === null) {
            return null;
        }

        $decimals = totals_decimals();
        $lines    = $this->rows(
            'SELECT l.line, l.item_id, l.fiscal, i.item_number, i.name AS item_name, i.category, l.quantity_purchased AS quantity, l.item_unit_price AS unit_price, l.item_cost_price AS cost_price,
                CASE WHEN l.discount_type = ' . PERCENT . "
                    THEN l.quantity_purchased * l.item_unit_price - ROUND(l.quantity_purchased * l.item_unit_price * l.discount / 100, {$decimals})
                    ELSE l.quantity_purchased * (l.item_unit_price - l.discount) END AS line_total
             FROM {sales_items} l LEFT JOIN {items} i ON i.item_id = l.item_id WHERE l.sale_id = ? ORDER BY l.line",
            [$id],
        );
        $payments = $this->rows(
            'SELECT payment_id, payment_type, payment_amount - cash_refund AS amount, cash_adjustment, reference_code, payment_time FROM {sales_payments} WHERE sale_id = ?',
            [$id],
        );
        $tax = $this->row(
            'SELECT IFNULL(SUM(item_tax_amount), 0) AS tax, IFNULL(SUM(CASE WHEN tax_type = ' . Tax_lib::TAX_TYPE_EXCLUDED . ' THEN item_tax_amount ELSE 0 END), 0) AS added FROM {sales_items_taxes} WHERE sale_id = ?',
            [$id],
        );
        $fiscalTax = $this->row(
            'SELECT IFNULL(SUM(t.item_tax_amount), 0) AS added FROM {sales_items_taxes} t JOIN {sales_items} l ON l.sale_id = t.sale_id AND l.item_id = t.item_id AND l.line = t.line
             WHERE t.sale_id = ? AND l.fiscal = 1 AND t.tax_type = ' . Tax_lib::TAX_TYPE_EXCLUDED,
            [$id],
        );
        $fiscal = array_filter($lines, static fn (array $l): bool => (int) $l['fiscal'] === 1);
        $zimra  = $this->row("SELECT receipt_global_no FROM {zimra_receipts} WHERE sale_id = ? AND status IN ('ISSUED', 'SUBMITTED')", [$id]);
        // Rounding of cash sales is booked as a payment of its own.
        $rounding = array_sum(array_map(static fn (array $p): float => (int) $p['cash_adjustment'] !== 0 ? (float) $p['amount'] : 0.0, $payments));

        return $sale + [
            'total'    => round(array_sum(array_column($lines, 'line_total')) + (float) $tax['added'] + $rounding, $decimals),
            'fiscal_total' => round(array_sum(array_column($fiscal, 'line_total')) + (float) $fiscalTax['added'] + ($fiscal === [] ? 0.0 : $rounding), $decimals),
            'zimra_no'     => $zimra['receipt_global_no'] ?? null,
            'tax'      => round((float) $tax['tax'], $decimals),
            'cost'     => round(array_sum(array_map(static fn (array $l): float => $l['quantity'] * $l['cost_price'], $lines)), 2),
            'units'    => array_sum(array_column($lines, 'quantity')),
            'lines'    => $lines,
            'payments' => $payments,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stock(int $itemId, ?int $locationId = null): array
    {
        return $this->rows(
            'SELECT q.item_id, q.location_id, i.item_number, i.name AS item_name, i.category, l.location_name, q.quantity, i.reorder_level, i.cost_price, i.unit_price,
                IF(i.deleted = 1 OR l.deleted = 1 OR i.stock_type <> ' . HAS_STOCK . ', 1, 0) AS deleted
             FROM {item_quantities} q JOIN {items} i ON i.item_id = q.item_id JOIN {stock_locations} l ON l.location_id = q.location_id
             WHERE q.item_id = ?' . ($locationId === null ? '' : ' AND q.location_id = ' . $locationId),
            [$itemId],
        );
    }

    private function receiving(int $id): ?array
    {
        $receiving = $this->row(
            "SELECT r.receiving_time, r.payment_type, r.reference, r.comment, s.company_name AS supplier, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS employee
             FROM {receivings} r LEFT JOIN {suppliers} s ON s.person_id = r.supplier_id LEFT JOIN {people} p ON p.person_id = r.employee_id WHERE r.receiving_id = ?",
            [$id],
        );
        if ($receiving === null) {
            return null;
        }
        $receiving['items'] = $this->rows(
            'SELECT i.item_number, i.name, l.quantity_purchased * l.receiving_quantity AS quantity, l.item_unit_price AS cost, l.discount, l.discount_type, s.location_name
             FROM {receivings_items} l LEFT JOIN {items} i ON i.item_id = l.item_id LEFT JOIN {stock_locations} s ON s.location_id = l.item_location WHERE l.receiving_id = ?',
            [$id],
        );
        $total = array_sum(array_map(
            static fn (array $l): float => (int) $l['discount_type'] === PERCENT ? $l['quantity'] * $l['cost'] * (1 - $l['discount'] / 100) : $l['quantity'] * ($l['cost'] - $l['discount']),
            $receiving['items'],
        ));

        return $this->asDocument([$receiving['receiving_time'], trim('Receiving ' . $id . ' ' . $receiving['supplier']), $receiving['payment_type'], $total, 0], $receiving);
    }

    private function document(string $sql, int $id, callable $summary): ?array
    {
        $row = $this->row($sql, [$id]);

        return $row === null ? null : $this->asDocument($summary($row), $row);
    }

    private function asDocument(array $summary, array $data): array
    {
        [$time, $title, $status, $amount, $deleted] = $summary;

        return ['doc_time' => $time, 'title' => mb_substr((string) $title, 0, 255), 'status' => mb_substr((string) $status, 0, 50), 'amount' => round((float) $amount, 2), 'deleted' => $deleted, 'data' => $data];
    }

    private function row(string $sql, array $binds): ?array
    {
        return $this->rows($sql, $binds)[0] ?? null;
    }

    private function rows(string $sql, array $binds): array
    {
        $sql = preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $this->db->prefixTable($m[1]), $sql);

        return $this->db->query($sql, $binds)->getResultArray();
    }
}
