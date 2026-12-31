<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Laybyinstallment;
use App\Models\Laybypayment;
use App\Models\Laybyplan;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * The running balance of a customer who takes goods or print jobs now and pays
 * later. It is kept as one layby plan: a line for every sale, and payments that
 * go to the oldest line first. A return put on the tab is a line below zero.
 */
class Customer_tab
{
    public const PREFIX  = 'TAB-';
    public const METHODS = ['cash', 'ecocash', 'card', 'bank_transfer', 'pesepay'];

    /**
     * Days a customer has to pay for what was put on the tab.
     */
    private const DAYS = 30;

    private readonly BaseConnection $db;
    private readonly Laybyplan $plans;
    private readonly Laybyinstallment $lines;

    public function __construct()
    {
        $this->db    = db_connect();
        $this->plans = model(Laybyplan::class);
        $this->lines = model(Laybyinstallment::class);
    }

    public static function is(object $plan): bool
    {
        return str_starts_with((string) $plan->layby_number, self::PREFIX);
    }

    /**
     * Make the tab say what the sale says. Safe to repeat: after the sale is
     * made, changed, deleted or restored.
     */
    public function syncSale(int $saleId): void
    {
        $sale   = $this->db->table('sales')->select('customer_id, employee_id, sale_status, sale_time')->where('sale_id', $saleId)->get()->getRow();
        $line   = $this->db->table('layby_installments')->select('id, layby_id')->where('sale_id', $saleId)->get()->getRow();
        $amount = 0.0;
        if ($sale !== null && (int) $sale->sale_status === COMPLETED) {
            $amount = round((float) $this->db->table('sales_payments')->select('SUM(payment_amount - cash_refund) AS amount', false)
                ->where(['sale_id' => $saleId, 'payment_type' => lang('Sales.tab')])->get()->getRow()->amount, 2);
        }
        if ($amount === 0.0 && $line === null) {
            return;
        }
        $customer = (int) ($sale->customer_id ?? 0);
        if ($amount !== 0.0 && ($customer < 1 || ! model(Customer::class)->exists($customer))) {
            throw new DomainException('Choose the customer whose tab this goes on.');
        }

        $this->db->transStart();
        $old = $line === null ? null : $this->plans->find((int) $line->layby_id);
        if ($old !== null && ($amount === 0.0 || (int) $old->customer_id !== $customer)) {
            $this->lock((int) $old->customer_id);
            $this->lines->update((int) $line->id, $amount === 0.0 ? ['amount_due' => 0, 'notes' => 'Sale ' . $saleId . ' was cancelled or paid another way'] : ['amount_due' => 0, 'sale_id' => null, 'notes' => 'Sale ' . $saleId . ' moved to another customer']);
            $this->settle((int) $old->id);
            $line = null;
        }
        if ($amount !== 0.0) {
            $this->lock($customer);
            $plan = $line === null ? $this->open($customer, (int) $sale->employee_id) : (int) $line->layby_id;
            $day  = substr((string) $sale->sale_time, 0, 10);
            $row  = ['amount_due' => $amount, 'due_date' => date('Y-m-d', strtotime($day . ' +' . self::DAYS . ' days')), 'notes' => 'Sale ' . $saleId];
            if ($line === null) {
                $last = (int) $this->db->table('layby_installments')->selectMax('installment_number', 'last')->where('layby_id', $plan)->get()->getRow()->last;
                $this->lines->insert($row + ['layby_id' => $plan, 'sale_id' => $saleId, 'installment_number' => $last + 1, 'amount_paid' => 0, 'status' => 'pending']);
            } else {
                $this->lines->update((int) $line->id, $row);
            }
            $this->settle($plan);
        }
        $this->db->transComplete();
        if ($this->db->transStatus() === false) {
            throw new DomainException('The tab could not be saved. Please try again.');
        }
    }

    /**
     * Everything a customer still owes, the tab first. A tab below zero is money we owe them.
     *
     * @return list<array{id: int, name: string, balance: float, tab: bool, late: bool}>
     */
    public function accounts(int $customerId): array
    {
        $accounts = [];

        foreach ($this->plans->where('customer_id', $customerId)->where('status !=', 'cancelled')->orderBy('start_date', 'ASC')->orderBy('id', 'ASC')->findAll() as $plan) {
            $isTab   = self::is($plan);
            $balance = $isTab ? round((float) $plan->total_with_interest - $this->paid((int) $plan->id), 2) : (float) $plan->balance;
            if ($balance > 0 || ($isTab && $balance < 0)) {
                $accounts[] = [
                    'id'   => (int) $plan->id, 'name' => $isTab ? 'Tab' : (str_starts_with($plan->layby_number, 'OLD-ACC') ? 'Old till account' : 'Layby ' . $plan->layby_number), 'balance' => $balance, 'tab' => $isTab,
                    'late' => $balance > 0 && $plan->end_date !== null && $plan->end_date < date('Y-m-d'),
                ];
            }
        }
        usort($accounts, static fn (array $a, array $b): int => $b['tab'] <=> $a['tab']);

        return $accounts;
    }

    /**
     * Money towards a tab or a layby.
     *
     * @return int the payment, for its voucher
     */
    public function pay(int $customerId, int $planId, float $amount, string $method, string $reference, int $personId): int
    {
        $plan = $this->plans->find($planId);
        if ($plan === null || (int) $plan->customer_id !== $customerId) {
            throw new DomainException('Choose what the payment is for.');
        }
        if (! in_array($method, self::METHODS, true)) {
            throw new DomainException('Choose how the customer pays.');
        }
        if ($reference === '' && in_array(lang('Sales.' . $method), get_reference_code_payment_types(), true)) {
            throw new DomainException(lang('Sales.must_enter_reference_code'));
        }
        $gateway = (new Till_payments())->gatewayFor(lang('Sales.' . $method));
        if ($gateway !== null) {
            (new Till_payments())->assertUsable($gateway, $reference, (string) round($amount, 2), []);
        }

        $this->db->transStart();

        try {
            // Two tills taking the same money wait for each other here.
            $this->lock($customerId);
            $next = $this->db->table('layby_installments')->select('id')->where('layby_id', $planId)->where('amount_due > amount_paid')->orderBy('installment_number', 'ASC')->get()->getRow();
            if ($next === null) {
                throw new DomainException('Nothing is owed on that any more.');
            }
            (new Layby_lib())->pay((int) $next->id, $amount, $method, $reference, $personId);
        } catch (DomainException $e) {
            $this->db->transRollback();

            throw $e;
        }
        $this->db->transComplete();
        if ($this->db->transStatus() === false) {
            throw new DomainException('The payment could not be saved. Please try again.');
        }

        return (int) model(Laybypayment::class)->selectMax('id')->where('layby_id', $planId)->first()->id;
    }

    /**
     * Share all payments and credits over the lines, oldest first, and work out what is left.
     */
    public function settle(int $planId, ?string $method = null, ?string $reference = null): void
    {
        $lines = $this->lines->getByLayby($planId);
        $total = round(array_sum(array_map(static fn (object $line): float => (float) $line->amount_due, $lines)), 2);
        $paid  = $this->paid($planId);
        $pool  = $paid - array_sum(array_map(static fn (object $line): float => min(0.0, (float) $line->amount_due), $lines));
        $due   = null;

        foreach ($lines as $line) {
            $owed = round((float) $line->amount_due, 2);
            $part = $owed <= 0 ? $owed : min($owed, max(0.0, round($pool, 2)));
            $pool -= max(0.0, $part);
            $change = ['amount_paid' => $part, 'status' => $part >= $owed ? 'paid' : ($part > 0 ? 'partial' : 'pending')];
            if ($part > (float) $line->amount_paid) {
                $change += ['paid_date' => date('Y-m-d')] + ($method === null ? [] : ['payment_method' => $method, 'reference_number' => $reference]);
            }
            $this->lines->update((int) $line->id, $change);
            $due ??= $part < $owed ? $line->due_date : null;
        }
        $balance = max(0.0, round($total - $paid, 2));
        $this->plans->update($planId, [
            'total_amount'       => $total, 'total_with_interest' => $total, 'balance' => $balance, 'installment_count' => max(1, count($lines)),
            'installment_amount' => $balance, 'end_date' => $due ?? date('Y-m-d'),
            'status'             => $balance <= 0 ? 'paid' : ($due !== null && $due < date('Y-m-d') ? 'overdue' : 'active'),
        ]);
    }

    /**
     * What goes on the receipt voucher of a payment.
     *
     * @return array<string, string>|null
     */
    public function voucher(int $paymentId): ?array
    {
        $payment = model(Laybypayment::class)->withNames($paymentId);
        if ($payment === null) {
            return null;
        }
        $customer = model(Customer::class)->get_info((int) $payment->customer_id);
        $plan     = $payment->layby_id === null ? null : $this->plans->find((int) $payment->layby_id);
        $details  = 'Account payment';
        if ($plan !== null) {
            $details = (self::is($plan) ? 'Payment on tab' : ($payment->kind === Laybypayment::DEPOSIT ? 'Deposit on layby ' : 'Payment on layby ') . $plan->layby_number) . '. Balance now ' . to_currency($plan->balance);
        }

        return [
            'number'  => (string) ($payment->kind === Laybypayment::OLD ? $payment->reference : $payment->id),
            'date'    => to_date(strtotime($payment->paid_at)),
            'from'    => trim($customer->first_name . ' ' . $customer->last_name) ?: (string) $customer->company_name,
            'address' => trim($customer->address_1 . ' ' . $customer->city),
            'amount'  => to_currency($payment->amount),
            'paid_by' => ucfirst(str_replace('_', ' ', (string) $payment->method)) ?: '-',
            'details' => $details,
            'back'    => $plan === null ? base_url('laybys/history/' . (int) $payment->customer_id) : base_url('laybys/view/' . (int) $plan->id),
        ];
    }

    private function paid(int $planId): float
    {
        return round((float) $this->db->table('layby_payments')->selectSum('amount')->where(['layby_id' => $planId, 'kind' => Laybypayment::PAYMENT])->get()->getRow()->amount, 2);
    }

    /**
     * The customer's tab, opened with the first sale that goes on it.
     */
    private function open(int $customerId, int $employeeId): int
    {
        $plan = $this->plans->where('customer_id', $customerId)->like('layby_number', self::PREFIX, 'after')->where('status !=', 'cancelled')->first();
        if ($plan !== null) {
            return (int) $plan->id;
        }
        $code = Branch::localCode();

        return (int) $this->plans->insert([
            'layby_number' => self::PREFIX . ($code !== '' ? $code . '-' : '') . $customerId, 'customer_id' => $customerId, 'employee_id' => $employeeId ?: null,
            'total_amount' => 0, 'deposit_amount' => 0, 'balance' => 0, 'total_with_interest' => 0, 'installment_count' => 1, 'frequency' => 'monthly',
            'start_date'   => date('Y-m-d'), 'end_date' => date('Y-m-d'), 'status' => 'active', 'notes' => 'Running tab',
        ], true);
    }

    private function lock(int $customerId): void
    {
        $this->db->query('SELECT person_id FROM ' . $this->db->prefixTable('customers') . ' WHERE person_id = ? FOR UPDATE', [$customerId]);
    }
}
