<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Models\Item;
use App\Models\Laybypayment;
use CodeIgniter\Database\BaseConnection;

/**
 * Every completed sale of one day, line by line, with the day's totals.
 */
class End_of_day
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @param string $date       Y-m-d
     * @param int    $employeeId 0 for every cashier
     *
     * @return array{sales: list<array<string, mixed>>, summary: array<string, float|int>, payments: array<string, array{count: int, amount: float}>, accounts: array<string, array{count: int, amount: float}>}
     */
    public function getData(string $date, int $employeeId = 0): array
    {
        $sales = [];

        foreach ($this->fetchSales($date, $employeeId) as $sale) {
            $sales[(int) $sale['sale_id']] = $sale + [
                'lines' => [], 'payments' => [], 'tax_added' => 0.0, 'tax_included' => 0.0, 'rounding' => 0.0, 'total' => 0.0,
            ];
        }
        if ($sales !== []) {
            $ids = array_keys($sales);
            $this->addLines($sales, $ids);
            $this->addTaxes($sales, $ids);
            $this->addPayments($sales, $ids);
        }

        return $this->totalUp($sales) + ['accounts' => model(Laybypayment::class)->received($date . ' 00:00:00', $date . ' 23:59:59', $employeeId)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSales(string $date, int $employeeId): array
    {
        $builder = $this->db->table('sales AS sales')
            ->select("sales.sale_id, sales.sale_time, TRIM(CONCAT(people.first_name, ' ', people.last_name)) AS cashier")
            ->join('people AS people', 'people.person_id = sales.employee_id', 'left')
            ->where('sales.sale_status', COMPLETED)
            ->whereIn('sales.sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE, SALE_TYPE_RETURN])
            ->where('sales.sale_time >=', $date . ' 00:00:00')
            ->where('sales.sale_time <=', $date . ' 23:59:59');

        if ($employeeId > 0) {
            $builder->where('sales.employee_id', $employeeId);
        }

        return $builder->orderBy('sales.sale_time', 'ASC')->orderBy('sales.sale_id', 'ASC')->get()->getResultArray();
    }

    /**
     * @param array<int, array<string, mixed>> $sales
     * @param list<int>                        $ids
     */
    private function addLines(array &$sales, array $ids): void
    {
        $decimals = totals_decimals();
        // Before the query is started: loading a model halfway makes it forget its table names.
        $name = model(Item::class)->get_item_name('name');
        $rows = $this->db->table('sales_items AS lines')
            ->select('lines.sale_id, lines.quantity_purchased, lines.item_unit_price, lines.discount, lines.discount_type, items.item_number')
            ->select($name, false)
            ->join('items AS items', 'items.item_id = lines.item_id')
            ->whereIn('lines.sale_id', $ids)
            ->orderBy('lines.sale_id', 'ASC')->orderBy('lines.line', 'ASC')
            ->get()->getResultArray();

        foreach ($rows as $row) {
            $quantity = (float) $row['quantity_purchased'];
            $price    = (float) $row['item_unit_price'];
            $gross    = round($quantity * $price, $decimals);
            $discount = (int) $row['discount_type'] === PERCENT
                ? round($quantity * $price * (float) $row['discount'] / 100, $decimals)
                : round($quantity * (float) $row['discount'], $decimals);

            $sale            = &$sales[(int) $row['sale_id']];
            $sale['lines'][] = [
                'item_number' => (string) $row['item_number'],
                'name'        => (string) $row['name'],
                'quantity'    => $quantity,
                'price'       => $price,
                'gross'       => $gross,
                'discount'    => $discount,
                'total'       => $gross - $discount,
            ];
            $sale['total'] += $gross - $discount;
            unset($sale);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sales
     * @param list<int>                        $ids
     */
    private function addTaxes(array &$sales, array $ids): void
    {
        $decimals = totals_decimals();
        $rows     = $this->db->table('sales_items_taxes')
            ->select("sale_id, tax_type, SUM(ROUND(item_tax_amount, {$decimals})) AS amount", false)
            ->whereIn('sale_id', $ids)
            ->groupBy(['sale_id', 'tax_type'])
            ->get()->getResultArray();

        foreach ($rows as $row) {
            $sale = &$sales[(int) $row['sale_id']];
            // Type 1 is charged on top of the price, type 0 is already inside it.
            if ((int) $row['tax_type'] === 1) {
                $sale['tax_added'] += (float) $row['amount'];
                $sale['total'] += (float) $row['amount'];
            } else {
                $sale['tax_included'] += (float) $row['amount'];
            }
            unset($sale);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sales
     * @param list<int>                        $ids
     */
    private function addPayments(array &$sales, array $ids): void
    {
        $rows = $this->db->table('sales_payments')
            ->select('sale_id, payment_type, payment_amount, cash_refund, cash_adjustment')
            ->whereIn('sale_id', $ids)
            ->orderBy('payment_id', 'ASC')
            ->get()->getResultArray();

        foreach ($rows as $row) {
            $sale   = &$sales[(int) $row['sale_id']];
            $amount = (float) $row['payment_amount'] - (float) $row['cash_refund'];

            if ((int) $row['cash_adjustment'] === CASH_ADJUSTMENT_TRUE) {
                $sale['rounding'] += $amount;
                $sale['total'] += $amount;
            } else {
                // "Gift Card:12" carries the card number after the colon.
                $type                    = trim(explode(':', (string) $row['payment_type'])[0]);
                $sale['payments'][$type] = ($sale['payments'][$type] ?? 0.0) + $amount;
            }
            unset($sale);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sales
     *
     * @return array{sales: list<array<string, mixed>>, summary: array<string, float|int>, payments: array<string, array{count: int, amount: float}>}
     */
    private function totalUp(array $sales): array
    {
        $summary             = array_fill_keys(['sales', 'returns', 'discounts', 'tax_added', 'tax_included', 'rounding', 'total', 'paid', 'owed', 'items', 'average_invoice', 'average_item'], 0.0);
        $summary['invoices'] = 0;

        $payments = [];
        $sold     = 0.0;
        $onCredit = [lang('Sales.due'), lang('Sales.layby'), lang('Sales.tab')];

        foreach ($sales as $sale) {
            foreach ($sale['lines'] as $line) {
                $summary[$line['quantity'] < 0 ? 'returns' : 'sales'] += $line['gross'];
                $summary['discounts'] -= $line['discount'];
                $summary['items'] += max(0.0, $line['quantity']);
            }

            foreach (['tax_added', 'tax_included', 'rounding', 'total'] as $key) {
                $summary[$key] += $sale[$key];
            }
            if ($sale['total'] >= 0) {
                $summary['invoices']++;
                $sold += $sale['total'];
            }

            foreach ($sale['payments'] as $type => $amount) {
                $payments[$type] ??= ['count' => 0, 'amount' => 0.0];
                $payments[$type]['count']++;
                $payments[$type]['amount'] += $amount;
                $summary[in_array($type, $onCredit, true) ? 'owed' : 'paid'] += $amount;
            }
        }

        $summary['average_invoice'] = $summary['invoices'] > 0 ? $sold / $summary['invoices'] : 0.0;
        $summary['average_item']    = $summary['items'] > 0 ? $sold / $summary['items'] : 0.0;
        ksort($payments);

        return ['sales' => array_values($sales), 'summary' => $summary, 'payments' => $payments];
    }
}
