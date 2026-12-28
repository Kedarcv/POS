<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Customer;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;

/**
 * Brings the customers, open laybys and unpaid accounts of the old till,
 * "Retail Man POS", into this one.
 *
 * The old till does not take layby payments off the layby. It keeps them as
 * separate deposits (SD) on the customer, and only the customer's balance is
 * right. So deposits are set against each customer's own laybys here, oldest
 * first, and the result is compared with the balance the old till shows.
 *
 * It can be loaded again: laybys with a payment in this POS are left alone.
 */
class Old_till_accounts
{
    use Old_till_files;

    private const CASH_CUSTOMER = '1';
    private const LAYBY         = 'OLD-';
    private const ACCOUNT       = 'OLD-ACC-';

    private readonly BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * Read the files without changing anything.
     *
     * @return array{customers: list<array<string, string>>, laybys: list<array<string, mixed>>, accounts: list<array<string, mixed>>, notes: array<string, list<string>>, total: float}
     */
    public function read(string $debtorFile, string $invoiceFile, string $lineFile): array
    {
        $notes     = ['differs' => [], 'credit' => [], 'cash' => [], 'discount' => []];
        $customers = [];
        $balances  = [];

        foreach ($this->rows($debtorFile, ['INTERNAL', 'CODE', 'NAME', 'FIRSTNAME', 'SURNAME', 'PHONE', 'MOBILE', 'EMAIL', 'ADDRESS1', 'ADDRESS2', 'SUBURB', 'DISCOUNT', 'BALANCE'], 'debtors.csv') as $row) {
            $customer = $this->customer($row);
            if ($row['INTERNAL'] !== self::CASH_CUSTOMER) {
                $customers[$row['INTERNAL']] = $customer;
                $balances[$row['INTERNAL']]  = $this->number($row['BALANCE'], $customer['name']);
                if ($this->number($row['DISCOUNT'], $customer['name']) > 0) {
                    $notes['discount'][] = "{$customer['name']} ({$row['DISCOUNT']}%)";
                }
            }
        }

        $open    = [];
        $credits = [];
        $cash    = ['laybys' => 0, 'sales' => 0];

        foreach ($this->rows($invoiceFile, ['NUMBER', 'UNQCODE', 'TYPE', 'DATE', 'CLIENT', 'AMOUNT', 'PAID', 'LLAYBY'], 'invoice.csv') as $row) {
            if (! in_array($row['TYPE'], ['SI', 'SD'], true)) {
                continue;
            }
            $amount = $this->number($row['AMOUNT'], "Invoice {$row['NUMBER']}");
            $paid   = $this->number($row['PAID'], "Invoice {$row['NUMBER']}");
            $owed   = round($amount - $paid, 2);
            if (abs($owed) < 0.005) {
                continue;
            }
            if ($row['CLIENT'] === self::CASH_CUSTOMER) {
                $cash[$row['LLAYBY'] === 'Y' ? 'laybys' : 'sales'] += (int) ($row['TYPE'] === 'SI');

                continue;
            }
            if (! isset($customers[$row['CLIENT']])) {
                throw new RuntimeException("Invoice {$row['NUMBER']} belongs to a customer who is not in debtors.csv. Export all files at the same moment.");
            }
            if ($row['TYPE'] === 'SD' || $owed < 0) {
                $credits[$row['CLIENT']] = round(($credits[$row['CLIENT']] ?? 0) + abs($owed), 2);
            } else {
                $open[$row['CLIENT']][] = ['number' => $row['NUMBER'], 'key' => $row['UNQCODE'], 'date' => $row['DATE'], 'layby' => $row['LLAYBY'] === 'Y', 'total' => round($amount, 2), 'owed' => $owed];
            }
        }

        $laybys   = [];
        $accounts = [];

        foreach ($customers as $id => $customer) {
            $rows   = $open[$id] ?? [];
            $credit = $credits[$id] ?? 0.0;
            // Deposits were taken for laybys, so those come first; then the oldest.
            usort($rows, static fn (array $a, array $b): int => [! $a['layby'], $a['date'], (int) $a['number']] <=> [! $b['layby'], $b['date'], (int) $b['number']]);
            $account = 0.0;
            $sum     = 0.0;

            foreach ($rows as $row) {
                $use    = min($credit, $row['owed']);
                $credit = round($credit - $use, 2);
                $left   = round($row['owed'] - $use, 2);
                $sum += $left;
                if ($row['layby']) {
                    $laybys[$row['key']] = ['number' => $row['number'], 'customer' => $customer['account'], 'name' => $customer['name'], 'date' => $row['date'], 'total' => $row['total'], 'balance' => $left, 'items' => []];
                } else {
                    $account = round($account + $left, 2);
                }
            }
            if ($account > 0) {
                $accounts[] = ['customer' => $customer['account'], 'name' => $customer['name'], 'balance' => $account];
            }
            if ($credit > 0) {
                $notes['credit'][] = "{$customer['name']}: {$this->money($credit)}";
            }
            if (abs($sum - $credit - $balances[$id]) > 0.02) {
                $notes['differs'][] = "{$customer['name']}: the invoices come to {$this->money($sum - $credit)}, the old till shows {$this->money($balances[$id])}";
            }
        }
        if (array_sum($cash) > 0) {
            $notes['cash'][] = "{$cash['laybys']} laybys and {$cash['sales']} unpaid sales";
        }

        foreach ($this->rows($lineFile, ['UNQCODE', 'TYPE', 'PART_NO', 'DETAILS', 'QTY'], 'invtrans.csv') as $row) {
            if ($row['TYPE'] === 'SI' && isset($laybys[$row['UNQCODE']])) {
                $name                               = trim((string) preg_replace('/\s+/', ' ', $row['DETAILS'])) ?: $row['PART_NO'];
                $laybys[$row['UNQCODE']]['items'][] = ((float) $row['QTY']) . ' x ' . mb_substr($name, 0, 100);
            }
        }

        return [
            'customers' => array_values($customers), 'laybys' => array_values($laybys), 'accounts' => $accounts, 'notes' => $notes,
            'total'     => round(array_sum(array_column($laybys, 'balance')) + array_sum(array_column($accounts, 'balance')), 2),
        ];
    }

    /**
     * @param array{customers: list<array<string, string>>, laybys: list<array<string, mixed>>, accounts: list<array<string, mixed>>} $data from read()
     *
     * @return array{customers: int, laybys: int, accounts: int, kept: int, settled: int}
     */
    public function load(array $data, string $due, bool $withAccounts, int $employeeId): array
    {
        $count = ['customers' => 0, 'laybys' => 0, 'accounts' => 0, 'kept' => 0, 'settled' => 0];
        $this->db->transException(true)->transStart();

        $ids = [];

        foreach ($this->db->table('customers')->select('person_id, account_number')->where('account_number IS NOT NULL')->get()->getResult() as $row) {
            $ids[mb_strtolower($row->account_number)] = (int) $row->person_id;
        }

        foreach ($data['customers'] as $customer) {
            if (! isset($ids[mb_strtolower($customer['account'])])) {
                $ids[mb_strtolower($customer['account'])] = $this->addCustomer($customer, $employeeId);
                $count['customers']++;
            }
        }

        $plans = [];

        foreach ($this->db->table('layby_plans AS p')->select('p.id, p.layby_number, p.status, SUM(i.amount_paid) AS paid_here')->join('layby_installments AS i', 'i.layby_id = p.id', 'left')
            ->like('p.layby_number', self::LAYBY, 'after')->groupBy('p.id, p.layby_number, p.status')->get()->getResult() as $plan) {
            $plans[$plan->layby_number] = $plan;
        }
        $wanted = [];

        foreach ($data['laybys'] as $layby) {
            $wanted[self::LAYBY . $layby['number']] = $layby + ['notes' => "Layby {$layby['number']} of the old till: " . implode('; ', $layby['items'])
                . ($layby['balance'] > 0 ? '' : '. Fully paid there: check whether the goods were collected.')];
        }

        foreach ($withAccounts ? $data['accounts'] : [] as $account) {
            $wanted[self::ACCOUNT . $account['customer']] = $account + ['total' => $account['balance'], 'date' => date('Y-m-d'), 'notes' => 'Unpaid account sales of the old till. Not a layby: the customer has the goods.'];
        }

        foreach ($wanted as $number => $plan) {
            $existing = $plans[$number] ?? null;
            unset($plans[$number]);
            if ($existing !== null && ((float) $existing->paid_here > 0 || $existing->status === 'cancelled')) {
                $count['kept']++;

                continue;
            }
            $this->savePlan($existing === null ? null : (int) $existing->id, (string) $number, $ids[mb_strtolower($plan['customer'])], $plan, $due, $employeeId);
            $count[str_starts_with((string) $number, self::ACCOUNT) ? 'accounts' : 'laybys']++;
        }

        // Loaded before, but no longer open in the old till: finished there.
        foreach ($plans as $number => $plan) {
            if (in_array($plan->status, ['active', 'overdue'], true) && (float) $plan->paid_here <= 0 && ($withAccounts || ! str_starts_with((string) $number, self::ACCOUNT))) {
                $this->db->table('layby_installments')->where('layby_id', $plan->id)->update(['amount_due' => 0, 'status' => 'paid']);
                $this->db->table('layby_plans')->where('id', $plan->id)->set('deposit_amount', 'total_with_interest', false)->update(['balance' => 0, 'status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')]);
                $count['settled']++;
            }
        }
        $this->db->transComplete();

        return $count;
    }

    private function savePlan(?int $id, string $number, int $customerId, array $plan, string $due, int $employeeId): void
    {
        $now = date('Y-m-d H:i:s');
        $row = [
            'layby_number'      => $number, 'customer_id' => $customerId, 'employee_id' => $employeeId, 'total_amount' => $plan['total'], 'deposit_amount' => round($plan['total'] - $plan['balance'], 2),
            'balance'           => $plan['balance'], 'interest_rate' => 0, 'interest_amount' => 0, 'total_with_interest' => $plan['total'], 'installment_amount' => $plan['balance'],
            'installment_count' => 1, 'frequency' => 'monthly', 'start_date' => $plan['date'], 'end_date' => $due, 'status' => $plan['balance'] > 0 ? 'active' : 'paid',
            'notes'             => $plan['notes'], 'updated_at' => $now,
        ];
        if ($id === null) {
            $this->db->table('layby_plans')->insert($row + ['created_at' => $now]);
            $id = (int) $this->db->insertID();
        } else {
            $this->db->table('layby_plans')->where('id', $id)->update($row);
            $this->db->table('layby_installments')->where('layby_id', $id)->delete();
        }
        $this->db->table('layby_installments')->insert([
            'layby_id' => $id, 'installment_number' => 1, 'amount_due' => $plan['balance'], 'amount_paid' => 0, 'due_date' => $due, 'status' => $plan['balance'] > 0 ? 'pending' : 'paid', 'created_at' => $now,
        ]);
    }

    private function addCustomer(array $customer, int $employeeId): int
    {
        $this->db->table('people')->insert([
            'first_name' => $customer['first'], 'last_name' => $customer['last'], 'phone_number' => $customer['phone'], 'email' => $customer['email'], 'address_1' => $customer['address_1'],
            'address_2'  => $customer['address_2'], 'city' => $customer['city'], 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $id = (int) $this->db->insertID();
        // Nobody agreed to receive offers, so consent stays off.
        $this->db->table(model(Customer::class)->getTable())->insert([
            'person_id' => $id, 'company_name' => $customer['company'] === '' ? null : $customer['company'], 'account_number' => $customer['account'], 'taxable' => 1, 'employee_id' => $employeeId,
            'consent'   => 0, 'customer_type' => $customer['company'] === '' ? 'individual' : 'corporate',
        ]);

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function customer(array $row): array
    {
        $clean = static fn (string $text): string => mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 255);
        $first = $clean($row['FIRSTNAME']);
        $last  = $clean($row['SURNAME']);
        $name  = $clean($row['NAME']);
        if ($row['CODE'] === '') {
            throw new RuntimeException("Customer {$row['INTERNAL']} in debtors.csv has no code.");
        }
        if ($first === '' && $last !== '') {
            [$first, $last] = [$last, ''];
        }
        if ($first === '') {
            $first = $name !== '' ? $name : "Customer {$row['CODE']}";
        } elseif ($last === '' && $name !== '' && mb_strtolower($name) !== mb_strtolower($first)) {
            // Often only one half is filled in while the full name is in NAME.
            $last = str_starts_with(mb_strtolower($name), mb_strtolower($first) . ' ') ? trim(mb_substr($name, mb_strlen($first))) : $name;
        }

        return [
            'account'   => $clean($row['CODE']), 'name' => $name !== '' ? $name : trim("{$first} {$last}"), 'first' => $first, 'last' => $last, 'company' => '',
            'phone'     => $clean($row['MOBILE'] !== '' ? $row['MOBILE'] : $row['PHONE']), 'email' => $clean($row['EMAIL']),
            'address_1' => $clean($row['ADDRESS1']), 'address_2' => $clean($row['ADDRESS2']), 'city' => $clean($row['SUBURB']),
        ];
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2);
    }
}
