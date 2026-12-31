<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Customer;
use App\Models\Laybyinstallment;
use App\Models\Laybypayment;
use App\Models\Laybyplan;
use DomainException;

/**
 * Creates layby plans and records payments on them, for both the Laybys
 * screens and the till.
 */
class Layby_lib
{
    private Laybyplan $plans;
    private Laybyinstallment $installments;

    public function __construct()
    {
        $this->plans        = model(Laybyplan::class);
        $this->installments = model(Laybyinstallment::class);
    }

    /**
     * Create a plan, or change one that has no payments yet.
     *
     * @param array<string, mixed> $input
     */
    public function savePlan(array $input, int $id = 0): int
    {
        $total     = round((float) ($input['total_amount'] ?? 0), 2);
        $deposit   = round((float) ($input['deposit_amount'] ?? 0), 2);
        $rate      = (float) ($input['interest_rate'] ?? 0);
        $count     = (int) ($input['installment_count'] ?? 1);
        $frequency = in_array($input['frequency'] ?? '', Laybyplan::FREQUENCIES, true) ? $input['frequency'] : 'monthly';
        $start     = $this->validDate((string) ($input['start_date'] ?? '')) ?? date('Y-m-d');
        $customer  = (int) ($input['customer_id'] ?? 0);

        if ($customer <= 0 || ! model(Customer::class)->exists($customer)) {
            throw new DomainException('Choose the customer this layby is for.');
        }
        if ($total <= 0) {
            throw new DomainException('Enter the total amount of the layby.');
        }
        if ($count < 1 || $count > 120) {
            throw new DomainException('Enter between 1 and 120 instalments.');
        }
        if ($id > 0 && ($current = $this->plans->find($id)) !== null && Customer_tab::is($current)) {
            throw new DomainException('A tab only changes with the sales and payments on it.');
        }
        if ($rate < 0) {
            throw new DomainException('The interest rate cannot be negative.');
        }

        $interest = round($total * $rate / 100, 2);
        $owed     = round($total + $interest, 2);
        if ($deposit < 0 || $deposit > $owed) {
            throw new DomainException('The deposit must be between zero and the layby total.');
        }
        $balance  = round($owed - $deposit, 2);
        $schedule = $this->schedule($balance, $count, $start, $frequency);

        $plan = [
            'customer_id'         => $customer,
            'employee_id'         => ((int) ($input['employee_id'] ?? 0)) ?: null,
            'total_amount'        => $total,
            'deposit_amount'      => $deposit,
            'balance'             => $balance,
            'interest_rate'       => $rate,
            'interest_amount'     => $interest,
            'total_with_interest' => $owed,
            'installment_amount'  => $schedule[0]['amount_due'],
            'installment_count'   => $count,
            'frequency'           => $frequency,
            'start_date'          => $start,
            'end_date'            => $schedule[$count - 1]['due_date'],
            'status'              => $balance > 0 ? 'active' : 'paid',
            'document_signed'     => (int) ($input['document_signed'] ?? 0),
            'notes'               => $input['notes'] ?? null,
        ];
        if (! empty($input['sale_id'])) {
            $plan['sale_id'] = (int) $input['sale_id'];
        }

        $db = db_connect();
        $db->transStart();

        if ($id > 0) {
            $this->updatePlan($id, $plan, $schedule);
        } else {
            $plan['layby_number'] = $this->plans->generateLaybyNumber();
            $id                   = (int) $this->plans->insert($plan, true);
            $this->insertSchedule($id, $schedule);
            model(Laybypayment::class)->setDeposit($id, $customer, $deposit, $plan['employee_id'], $start);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            throw new DomainException('The layby could not be saved. Please try again.');
        }

        return $id;
    }

    public function pay(int $installmentId, float $amount, string $method, ?string $reference, ?int $personId = null): object
    {
        $amount      = round($amount, 2);
        $installment = $this->installments->find($installmentId);
        $plan        = $installment === null ? null : $this->plans->find((int) $installment->layby_id);

        if ($plan === null) {
            throw new DomainException('This instalment no longer exists.');
        }
        if ($plan->status === 'cancelled') {
            throw new DomainException('This layby was cancelled.');
        }
        if ($amount <= 0) {
            throw new DomainException('Enter an amount greater than zero.');
        }
        if ($amount > round((float) $plan->balance, 2)) {
            throw new DomainException('That is more than the balance still owed (' . to_currency($plan->balance) . ').');
        }

        // Anything above this instalment is carried on to the next ones.
        $db = db_connect();
        $db->transStart();

        $isTab = Customer_tab::is($plan);
        $left  = $amount;
        $rows  = $isTab ? [] : $this->installments->getByLayby((int) $plan->id);
        usort($rows, static fn ($a, $b): int => [(int) $a->id !== $installmentId, (int) $a->installment_number] <=> [(int) $b->id !== $installmentId, (int) $b->installment_number]);

        foreach ($rows as $row) {
            $owing = round((float) $row->amount_due - (float) $row->amount_paid, 2);
            if ($left <= 0) {
                break;
            }
            if ($owing <= 0) {
                continue;
            }
            $part = min($left, $owing);
            $this->installments->recordPayment((int) $row->id, $part, $method, $reference);
            $left = round($left - $part, 2);
        }
        model(Laybypayment::class)->insert([
            'layby_id' => (int) $plan->id, 'customer_id' => (int) $plan->customer_id, 'kind' => Laybypayment::PAYMENT, 'amount' => $amount, 'method' => mb_substr($method, 0, 40),
            'reference' => $reference === null || $reference === '' ? null : mb_substr($reference, 0, 100), 'person_id' => $personId, 'paid_at' => date('Y-m-d H:i:s'),
        ]);
        if ($isTab) {
            (new Customer_tab())->settle((int) $plan->id, $method, $reference);
        } else {
            $this->refreshBalance((int) $plan->id);
        }

        $db->transComplete();
        if ($db->transStatus() === false) {
            throw new DomainException('The payment could not be saved. Please try again.');
        }

        return $this->plans->find((int) $plan->id);
    }

    public function refreshBalance(int $laybyId): void
    {
        $plan = $this->plans->find($laybyId);
        if ($plan === null || $plan->status === 'cancelled') {
            return;
        }

        $paid    = array_sum(array_column($this->installments->getByLayby($laybyId), 'amount_paid'));
        $balance = max(0, round((float) $plan->total_with_interest - (float) $plan->deposit_amount - $paid, 2));
        $status  = match (true) {
            $balance <= 0                   => 'paid',
            $plan->end_date < date('Y-m-d') => 'overdue',
            default                         => 'active',
        };

        $this->plans->update($laybyId, ['balance' => $balance, 'status' => $status]);
    }

    /**
     * The first payment falls one period after the start date; the deposit
     * covers the start. The last instalment takes the rounding remainder.
     *
     * @return list<array{amount_due:float,due_date:string}>
     */
    public function schedule(float $balance, int $count, string $start, string $frequency): array
    {
        $cents = (int) round($balance * 100);
        $each  = intdiv($cents, $count);
        $rows  = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'amount_due' => ($i === $count ? $cents - $each * ($count - 1) : $each) / 100,
                'due_date'   => $this->dueDate($start, $i, $frequency),
            ];
        }

        return $rows;
    }

    private function dueDate(string $start, int $periods, string $frequency): string
    {
        if ($frequency !== 'monthly') {
            return date('Y-m-d', strtotime($start . ' +' . $periods * ($frequency === 'weekly' ? 7 : 14) . ' days'));
        }

        // 31 January + 1 month is the end of February, not 3 March.
        [$year, $month, $day] = array_map('intval', explode('-', $start));
        $first                = mktime(12, 0, 0, $month + $periods, 1, $year);

        return date('Y-m-', $first) . str_pad((string) min($day, (int) date('t', $first)), 2, '0', STR_PAD_LEFT);
    }

    private function updatePlan(int $id, array $plan, array $schedule): void
    {
        $existing = $this->plans->find($id) ?? throw new DomainException('This layby no longer exists.');
        $paid     = array_sum(array_column($this->installments->getByLayby($id), 'amount_paid'));
        $money    = ['total_amount', 'deposit_amount', 'interest_rate', 'installment_count'];
        $changed  = $existing->frequency !== $plan['frequency'] || $existing->start_date !== $plan['start_date'];

        foreach ($money as $field) {
            $changed = $changed || abs((float) $existing->{$field} - (float) $plan[$field]) > 0.001;
        }

        if (! $changed || $existing->status === 'cancelled') {
            // Only the descriptive fields changed: keep payments, balance and status.
            $this->plans->update($id, array_intersect_key($plan, array_flip(['customer_id', 'employee_id', 'document_signed', 'notes'])));
            // Its payments move with it when it is put in another name.
            model(Laybypayment::class)->where('layby_id', $id)->set(['customer_id' => $plan['customer_id']])->update();

            return;
        }
        if ($paid > 0) {
            throw new DomainException('Payments were already made on this layby, so its amounts and dates can no longer be changed.');
        }

        $this->plans->update($id, $plan);
        $this->installments->where('layby_id', $id)->delete();
        $this->insertSchedule($id, $schedule);
        model(Laybypayment::class)->setDeposit($id, $plan['customer_id'], (float) $plan['deposit_amount'], $plan['employee_id'], $plan['start_date']);
    }

    private function insertSchedule(int $laybyId, array $schedule): void
    {
        foreach ($schedule as $i => $row) {
            $this->installments->insert($row + [
                'layby_id'           => $laybyId,
                'installment_number' => $i + 1,
                'amount_paid'        => 0,
                'status'             => $row['amount_due'] > 0 ? 'pending' : 'paid',
            ]);
        }
    }

    private function validDate(string $date): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : null;
    }
}
