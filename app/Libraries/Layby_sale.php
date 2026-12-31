<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Stock_location;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use Throwable;

/**
 * The goods on a layby. They are kept as a sale, like a layby made at the till,
 * so they leave the stock, the deposit is counted in the cash-up and the
 * reports agree.
 */
class Layby_sale
{
    private const LARGEST = 1_000_000;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * Items that match a name, number or barcode, with what is left of each.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $term): array
    {
        $builder = $this->db->table('items AS i')->select('i.item_id, i.name, i.item_number, i.unit_price, i.stock_type')
            ->where(['i.deleted' => 0, 'i.item_type' => ITEM])
            ->groupStart()->where('i.item_number', null)->orWhere('i.item_number !=', Print_till::ITEM_NUMBER)->groupEnd();
        if ($term !== '') {
            $builder->groupStart()->like('i.item_number', $term)->orGroupStart();

            // Every word has to be there, in any order.
            foreach (array_slice(preg_split('/\s+/', $term) ?: [], 0, 8) as $word) {
                $builder->groupStart()->like('i.name', $word)->orLike('i.category', $word)->groupEnd();
            }
            $builder->groupEnd()->groupEnd();
            $builder->orderBy('i.item_number = ' . $this->db->escape($term), 'DESC', false);
        }
        $rows = $builder->orderBy('i.name', 'ASC')->orderBy('i.item_id', 'ASC')->limit(30)->get()->getResult();
        $left = [];
        if ($rows !== []) {
            foreach ($this->db->table('item_quantities')->whereIn('item_id', array_column($rows, 'item_id'))->get()->getResult() as $row) {
                $left[$row->item_id][$row->location_id] = (float) $row->quantity;
            }
        }

        return array_map(static fn (object $row): array => [
            'value' => (int) $row->item_id, 'name' => $row->name, 'number' => (string) $row->item_number, 'price' => round((float) $row->unit_price, 2),
            'label' => $row->name . ((string) $row->item_number === '' ? '' : " [{$row->item_number}]"),
            'stock' => (int) $row->stock_type === HAS_STOCK ? (object) ($left[$row->item_id] ?? []) : null,
        ], $rows);
    }

    /**
     * Where this person may sell from.
     *
     * @return array<int, string>
     */
    public function places(): array
    {
        $locations = model(Stock_location::class);
        $allowed   = $locations->get_allowed_locations('sales');
        if ($allowed === []) {
            $main    = $locations->get_main_location_id();
            $allowed = [$main => $locations->get_location_name($main)];
        }

        return $allowed;
    }

    public function mayChangePrice(int $personId): bool
    {
        return model(Employee::class)->has_grant('sales_change_price', $personId);
    }

    /**
     * Take the goods out of stock and open the layby for them, or do neither.
     *
     * @param array<string, mixed>       $input the layby itself
     * @param list<array<string, mixed>> $lines item_id, quantity and price of each
     *
     * @return int the layby
     */
    public function open(array $input, array $lines, int $personId): int
    {
        $customer = (int) ($input['customer_id'] ?? 0);
        if ($customer < 1 || ! model(Customer::class)->exists($customer)) {
            throw new DomainException('Choose the customer this layby is for.');
        }
        $place = (int) ($input['location_id'] ?? 0);
        if (! isset($this->places()[$place])) {
            throw new DomainException('Choose where the goods come from.');
        }
        $count = (int) ($input['installment_count'] ?? 1);
        if ($count < 1 || $count > 120) {
            throw new DomainException('Enter between 1 and 120 instalments.');
        }
        if ((float) ($input['interest_rate'] ?? 0) < 0) {
            throw new DomainException('The interest rate cannot be negative.');
        }
        $method = (string) ($input['deposit_method'] ?? 'cash');
        if (! in_array($method, Customer_tab::METHODS, true)) {
            throw new DomainException('Choose how the deposit was paid.');
        }
        $deposit   = round((float) ($input['deposit_amount'] ?? 0), 2);
        $reference = mb_substr(trim((string) ($input['deposit_reference'] ?? '')), 0, 40);
        $type      = lang('Sales.' . $method);
        $till      = new Till_payments();
        $gateway   = $till->gatewayFor($type);
        if ($deposit > 0 && $reference === '' && in_array($type, get_reference_code_payment_types(), true)) {
            throw new DomainException(lang('Sales.must_enter_reference_code'));
        }
        if ($deposit > 0 && $gateway !== null) {
            $till->assertUsable($gateway, $reference, (string) $deposit, []);
        }

        // The cashier may have a half finished sale open; it is put back as it was.
        $before = $this->registerState();

        try {
            $sale = $this->save($input, $lines, $customer, $place, $personId, $deposit, $type, $reference);
        } finally {
            session()->remove(array_keys($this->registerState()));
            session()->set($before);
        }
        $till->settle($sale['id'], $sale['payments']);
        $this->fiscalise($sale['id'], $sale['total']);

        return $sale['layby'];
    }

    /**
     * Put the goods back into stock and take the sale out of the books.
     */
    public function cancel(int $saleId, int $personId): void
    {
        if (! model(Employee::class)->has_grant('sales_delete', $personId)) {
            throw new DomainException('Cancelling this layby puts its goods back into stock and removes its sale. Ask someone who may delete sales to do it.');
        }
        if ((new Zimra_lib())->isIssued($saleId)) {
            throw new DomainException('This layby has a ZIMRA receipt, so it cannot be cancelled. Take the goods back with Return goods on the Sales page.');
        }
        if ((new Returns())->hasReturns($saleId)) {
            throw new DomainException('Some of these goods were already returned, so the layby cannot be cancelled. Return the rest on the Sales page.');
        }
        if (! model(Sale::class)->delete($saleId, false, true, $personId)) {
            throw new DomainException('The layby could not be cancelled. Please try again.');
        }
        (new Print_till())->undo([$saleId], $personId);
    }

    /**
     * What is on the layby.
     *
     * @return list<object>
     */
    public function goods(int $saleId): array
    {
        return $saleId < 1 ? [] : $this->db->table('sales_items AS l')
            ->select('i.name, i.item_number, i.stock_type, l.description, l.quantity_purchased AS quantity, l.item_unit_price AS price, p.location_name AS place')
            ->join('items AS i', 'i.item_id = l.item_id')->join('stock_locations AS p', 'p.location_id = l.item_location', 'left')
            ->where('l.sale_id', $saleId)->orderBy('l.line', 'ASC')->get()->getResult();
    }

    /**
     * @return array{id: int, layby: int, total: float, payments: array<string, array<string, mixed>>}
     */
    private function save(array $input, array $lines, int $customer, int $place, int $personId, float $deposit, string $type, string $reference): array
    {
        $cart = new Sale_lib();
        $cart->clear_all();
        $cart->set_mode('sale');
        $cart->set_customer($customer);
        $this->fill($cart, $lines, $place, $this->mayChangePrice($personId));
        $refused = $cart->check_till_rule();
        if ($refused !== null) {
            throw new DomainException($refused);
        }
        $items = $cart->get_cart();
        $taxes = (new Tax_lib())->get_taxes($items);
        $total = round((float) $cart->get_totals($taxes[0])['total'], 2);
        if ($total <= 0) {
            throw new DomainException('Enter a price for the goods.');
        }
        if ($deposit < 0 || $deposit > $total) {
            throw new DomainException('The deposit must be between zero and the price of the goods.');
        }
        $payments = [];
        if ($deposit > 0) {
            $payments[$type] = ['payment_type' => $type, 'payment_amount' => $deposit, 'cash_refund' => 0, 'reference_code' => $reference];
        }
        if ($total > $deposit) {
            $payments[lang('Sales.layby')] = ['payment_type' => lang('Sales.layby'), 'payment_amount' => round($total - $deposit, 2), 'cash_refund' => 0];
        }

        $this->db->transBegin();

        try {
            $status = (string) COMPLETED;
            $saleId = model(Sale::class)->save_value(NEW_ENTRY, $status, $items, $customer, $personId, 'Layby', null, null, null, SALE_TYPE_POS, $payments, null, $taxes);
            if ($saleId === NEW_ENTRY) {
                throw new DomainException('The layby could not be saved. Please try again.');
            }
            $layby = (new Layby_lib())->savePlan(['sale_id' => $saleId, 'total_amount' => $total, 'deposit_amount' => $deposit, 'employee_id' => ((int) ($input['employee_id'] ?? 0)) ?: $personId] + $input);
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['id' => $saleId, 'layby' => $layby, 'total' => $total, 'payments' => $payments];
    }

    private function fill(Sale_lib $cart, array $lines, int $place, bool $ownPrices): void
    {
        $added = 0;

        foreach (array_slice($lines, 0, 200) as $line) {
            $line = is_array($line) ? $line : [];
            $id   = (int) ($line['item_id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $item = $this->db->table('items')->select('name, unit_price, stock_type')->where(['item_id' => $id, 'deleted' => 0, 'item_type' => ITEM])->get()->getRow();
            if ($item === null) {
                throw new DomainException('One of the items is no longer in the system. Remove it and choose it again.');
            }
            $quantity = $line['quantity'] ?? '';
            if (! is_numeric($quantity) || round((float) $quantity, 3) <= 0 || $quantity > self::LARGEST) {
                throw new DomainException("Enter how many {$item->name}.");
            }
            $price = $ownPrices ? ($line['price'] ?? '') : $item->unit_price;
            if (! is_numeric($price) || $price < 0 || $price > self::LARGEST) {
                throw new DomainException("Enter the price of {$item->name}.");
            }
            $itemId   = (string) $id;
            $discount = '0';
            if (! $cart->add_item($itemId, $place, (string) round((float) $quantity, 3), $discount, PERCENT, PRICE_MODE_STANDARD, null, null, number_format((float) $price, 2, '.', ''))) {
                throw new DomainException($cart->refusal());
            }
            $added++;
        }
        if ($added === 0) {
            throw new DomainException('Add the goods the customer is putting on layby.');
        }
    }

    private function fiscalise(int $saleId, float $total): void
    {
        try {
            $zimra = new Zimra_lib();
            if ($zimra->isEnabled()) {
                $zimra->fiscalise($saleId, $total, null);
            }
        } catch (Throwable $e) {
            log_message('error', "[ZIMRA] Fiscalisation error for layby sale {$saleId}: " . $e->getMessage());
        }
    }

    /**
     * Everything the register keeps about the sale that is open.
     *
     * @return array<string, mixed>
     */
    private function registerState(): array
    {
        return array_filter(
            (array) session()->get(),
            static fn (string $key): bool => str_starts_with($key, 'sales_') || in_array($key, ['sale_id', 'sale_type', 'cash_mode', 'cash_rounding', 'payment_type', 'dinner_table', 'suspended_id'], true),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
