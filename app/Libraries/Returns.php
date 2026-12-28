<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Item;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Goods customers bring back: what may still come back from a sale, and a
 * record of what did, why, and whether it could be sold again.
 */
class Returns
{
    public const REASONS = ['faulty', 'wrong_item', 'changed_mind', 'print_quality', 'price_mistake', 'other'];

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    public static function reasonName(?string $reason): string
    {
        return in_array($reason, self::REASONS, true) ? lang("Sales.return_{$reason}") : lang('Sales.return_not_recorded');
    }

    /**
     * What is left of a sale after earlier returns.
     *
     * @return array<int, array{sold: float, left: float, price: float, money: float, name: string}>
     *                                                                                               by item: quantities, the most that was paid for one, and what is left to refund
     */
    public function left(int $saleId): array
    {
        $items = [];

        foreach ($this->lines(['sales.sale_id' => $saleId]) as $line) {
            $id = (int) $line->item_id;
            $items[$id] ??= ['sold' => 0.0, 'left' => 0.0, 'price' => 0.0, 'money' => 0.0, 'name' => (string) $line->name];
            $items[$id]['sold'] += (float) $line->quantity_purchased;
            $items[$id]['left'] += (float) $line->quantity_purchased;
            $items[$id]['price'] = max($items[$id]['price'], self::unitPrice($line));
            $items[$id]['money'] += (float) $line->quantity_purchased * self::unitPrice($line);
        }

        foreach ($this->lines(['sales.return_of' => $saleId]) as $line) {
            $id = (int) $line->item_id;
            if (isset($items[$id])) {
                $items[$id]['left'] += (float) $line->quantity_purchased;
                $items[$id]['money'] += (float) $line->quantity_purchased * self::unitPrice($line);
            }
        }

        return $items;
    }

    /**
     * Why this sale can't be opened as a return, or null when it can.
     */
    public function refuse(int $saleId): ?string
    {
        $sale = $this->db->table('sales')->select('sale_status, sale_type')->where('sale_id', $saleId)->get()->getRow();
        if ($sale === null || (int) $sale->sale_status !== COMPLETED || ! in_array((int) $sale->sale_type, [SALE_TYPE_POS, SALE_TYPE_INVOICE], true)) {
            return lang('Sales.return_not_a_sale', [$saleId]);
        }

        foreach ($this->left($saleId) as $item) {
            if ($item['left'] > 0.0005) {
                return null;
            }
        }

        return lang('Sales.return_all_back', [$saleId]);
    }

    /**
     * What is wrong with a return about to be saved, or null when nothing is.
     *
     * @param array<int, array<string, mixed>> $cart
     */
    public function check(array $cart, ?int $originalId, ?string $reason, string $note): ?string
    {
        if (! in_array($reason, self::REASONS, true)) {
            return lang('Sales.return_reason_needed');
        }
        if ($reason === 'other' && trim($note) === '') {
            return lang('Sales.return_note_needed');
        }

        $back = [];

        foreach ($cart as $line) {
            $quantity = -(float) $line['quantity'];
            if ($quantity < 0) {
                return lang('Sales.return_no_new_items');
            }
            $unit = (int) $line['discount_type'] === PERCENT
                ? (float) $line['price'] * (1 - (float) $line['discount'] / 100)
                : (float) $line['price'] - (float) $line['discount'];
            $id = (int) $line['item_id'];
            $back[$id] ??= ['name' => (string) $line['name'], 'quantity' => 0.0, 'price' => 0.0, 'money' => 0.0];
            $back[$id]['quantity'] += $quantity;
            $back[$id]['price'] = max($back[$id]['price'], $unit);
            $back[$id]['money'] += $quantity * $unit;
        }
        if ($originalId === null) {
            return null;
        }

        $refused = $this->refuse($originalId);
        if ($refused !== null) {
            return $refused;
        }
        $left = $this->left($originalId);

        foreach ($back as $id => $item) {
            if (! isset($left[$id])) {
                return lang('Sales.return_not_on_receipt', [$item['name'], $originalId]);
            }
            if ($item['quantity'] > $left[$id]['left'] + 0.0005) {
                return lang('Sales.return_too_many', [$item['name'], (string) (float) round($left[$id]['left'], 3)]);
            }
            if ($item['price'] > $left[$id]['price'] + 0.005 || $item['money'] > $left[$id]['money'] + 0.01) {
                return lang('Sales.return_too_much', [$item['name'], to_currency((string) round($left[$id]['price'], 4))]);
            }
        }

        return null;
    }

    /**
     * One return at a time for a sale, so two tills can't both refund it.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function oneAtATime(?int $originalId, callable $work): mixed
    {
        if ($originalId === null) {
            return $work();
        }
        $locked = $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '_return_', ?), 10) AS ok", [$originalId])->getRow()->ok;
        if ((int) $locked !== 1) {
            throw new RuntimeException("Another return from sale {$originalId} is being saved.");
        }

        try {
            return $work();
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '_return_', ?))", [$originalId]);
        }
    }

    public function hasReturns(int $saleId): bool
    {
        return $this->db->table('sales')->where(['return_of' => $saleId, 'sale_status' => COMPLETED])->countAllResults() > 0;
    }

    /**
     * For the panel at the till: what the cashier is taking back from.
     *
     * @return array{sale_id: int, time: string, paid: string}|null
     */
    public function original(?int $saleId): ?array
    {
        $sale = $saleId === null ? null : $this->db->table('sales')->select('sale_time')->where('sale_id', $saleId)->get()->getRow();
        if ($sale === null) {
            return null;
        }
        $paid = [];

        foreach ($this->db->table('sales_payments')->where('sale_id', $saleId)->get()->getResult() as $payment) {
            $paid[] = $payment->payment_type . ' ' . to_currency((string) ((float) $payment->payment_amount - (float) $payment->cash_refund));
        }

        return ['sale_id' => $saleId, 'time' => to_datetime(strtotime($sale->sale_time)), 'paid' => implode(', ', $paid)];
    }

    /**
     * What a receipt says about a return.
     *
     * @return array{of: int|null, reason: string}|null
     */
    public function onReceipt(int $saleId): ?array
    {
        $sale = $this->db->table('sales')->select('sale_type, return_of, return_reason')->where('sale_id', $saleId)->get()->getRow();
        if ($sale === null || (int) $sale->sale_type !== SALE_TYPE_RETURN) {
            return null;
        }

        return [
            'of'     => $sale->return_of === null ? null : (int) $sale->return_of,
            'reason' => $sale->return_reason === null ? '' : self::reasonName($sale->return_reason),
        ];
    }

    /**
     * @return array{lines: list<object>, reasons: array<string, array{quantity: float, refund: float}>, returns: int, no_receipt: int, quantity: float, refund: float, damaged: float, damaged_cost: float}
     */
    public function report(string $from, string $to, string $reason = ''): array
    {
        $where = ['sales.sale_type' => SALE_TYPE_RETURN, 'sales.sale_time >=' => $from . ' 00:00:00', 'sales.sale_time <=' => $to . ' 23:59:59'];
        if (in_array($reason, self::REASONS, true)) {
            $where['sales.return_reason'] = $reason;
        }
        $report = ['lines' => [], 'reasons' => [], 'returns' => 0, 'no_receipt' => 0, 'quantity' => 0.0, 'refund' => 0.0, 'damaged' => 0.0, 'damaged_cost' => 0.0];
        $seen   = [];

        foreach ($this->lines($where) as $line) {
            $line->quantity = -(float) $line->quantity_purchased;
            $line->refund   = round($line->quantity * self::unitPrice($line), totals_decimals());
            $line->reason   = self::reasonName($line->return_reason);
            $line->damaged  = (int) $line->restock === 0;

            $report['lines'][] = $line;
            $report['quantity'] += $line->quantity;
            $report['refund'] += $line->refund;
            $report['reasons'][$line->reason] ??= ['quantity' => 0.0, 'refund' => 0.0];
            $report['reasons'][$line->reason]['quantity'] += $line->quantity;
            $report['reasons'][$line->reason]['refund'] += $line->refund;
            if ($line->damaged) {
                $report['damaged'] += $line->quantity;
                $report['damaged_cost'] += $line->quantity * (float) $line->item_cost_price;
            }
            if (! isset($seen[$line->sale_id])) {
                $seen[$line->sale_id] = true;
                $report['returns']++;
                $report['no_receipt'] += $line->return_of === null ? 1 : 0;
            }
        }

        return $report;
    }

    /**
     * Goods sent back to suppliers from the Receiving page.
     *
     * @return list<object>
     */
    public function toSuppliers(string $from, string $to): array
    {
        // Before the query is started: loading a model halfway makes it forget its table names.
        $name = model(Item::class)->get_item_name('name');

        return $this->db->table('receivings_items AS receivings_items')
            ->select('receivings.receiving_id, receiving_time, receivings.comment, company_name, item_number')
            ->select('SUM(-receivings_items.quantity_purchased * receivings_items.receiving_quantity) AS quantity', false)
            ->select($name, false)
            ->select("TRIM(CONCAT(people.first_name, ' ', people.last_name)) AS employee")
            ->join('receivings AS receivings', 'receivings.receiving_id = receivings_items.receiving_id')
            ->join('items AS items', 'items.item_id = receivings_items.item_id')
            ->join('suppliers AS suppliers', 'suppliers.person_id = receivings.supplier_id', 'left')
            ->join('people AS people', 'people.person_id = receivings.employee_id', 'left')
            ->where(['receiving_time >=' => $from . ' 00:00:00', 'receiving_time <=' => $to . ' 23:59:59'])
            // A move between two stock rooms has a minus line and a plus line: only what left the shop counts.
            ->groupBy('receivings.receiving_id, items.item_id')
            ->having('quantity >', 0)
            ->orderBy('receiving_time')
            ->get()->getResult();
    }

    private static function unitPrice(object $line): float
    {
        return (int) $line->discount_type === PERCENT
            ? (float) $line->item_unit_price * (1 - (float) $line->discount / 100)
            : (float) $line->item_unit_price - (float) $line->discount;
    }

    /**
     * @return list<object>
     */
    private function lines(array $where): array
    {
        // Before the query is started: loading a model halfway makes it forget its table names.
        $name = model(Item::class)->get_item_name('name');

        return $this->db->table('sales_items AS sales_items')
            ->select('sales_items.*, sales.sale_time, sales.return_of, sales.return_reason, sales.return_note, items.item_number')
            ->select($name, false)
            ->select("TRIM(CONCAT(people.first_name, ' ', people.last_name)) AS employee")
            ->join('sales AS sales', 'sales.sale_id = sales_items.sale_id')
            ->join('items AS items', 'items.item_id = sales_items.item_id')
            ->join('people AS people', 'people.person_id = sales.employee_id', 'left')
            ->where($where)->where('sales.sale_status', COMPLETED)
            ->orderBy('sales.sale_time')->orderBy('sales_items.sale_id')->orderBy('sales_items.line')
            ->get()->getResult();
    }
}
