<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * Every payment on a layby, one row each. Rows are only ever added, except
 * the deposit while the layby itself is still being changed.
 */
class Laybypayment extends Model
{
    public const DEPOSIT = 'deposit';
    public const PAYMENT = 'payment';

    /**
     * Taken by the old till, which did not say for which layby.
     */
    public const OLD = 'old';

    protected $table         = 'layby_payments';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['layby_id', 'customer_id', 'kind', 'amount', 'method', 'reference', 'person_id', 'paid_at'];

    /**
     * The deposit of a layby, or none when the amount is zero.
     */
    public function setDeposit(int $laybyId, int $customerId, float $amount, ?int $personId, string $date): void
    {
        $this->where(['layby_id' => $laybyId, 'kind' => self::DEPOSIT])->delete();
        if ($amount > 0) {
            $this->insert(['layby_id' => $laybyId, 'customer_id' => $customerId, 'kind' => self::DEPOSIT, 'amount' => $amount, 'person_id' => $personId, 'paid_at' => $date === date('Y-m-d') ? date('Y-m-d H:i:s') : $date . ' 00:00:00']);
        }
    }

    /**
     * @return list<object>
     */
    public function forCustomer(int $customerId): array
    {
        return $this->list()->where('p.customer_id', $customerId)->get()->getResult();
    }

    /**
     * @return list<object>
     */
    public function forLayby(int $laybyId): array
    {
        return $this->list()->where('p.layby_id', $laybyId)->get()->getResult();
    }

    public function withNames(int $id): ?object
    {
        return $this->list()->where('p.id', $id)->get()->getRow();
    }

    /**
     * Money taken towards laybys and tabs. Deposits are part of their sale.
     *
     * @return array<string, array{count: int, amount: float}> by method
     */
    public function received(string $from, string $to, int $personId = 0): array
    {
        $builder = $this->db->table($this->table)->select("IFNULL(NULLIF(method, ''), 'cash') AS how, COUNT(*) AS n, SUM(amount) AS amount", false)
            ->where('kind', self::PAYMENT)->where('paid_at >=', $from)->where('paid_at <=', $to);
        if ($personId > 0) {
            $builder->where('person_id', $personId);
        }
        $received = [];

        foreach ($builder->groupBy('how')->orderBy('how', 'ASC')->get()->getResult() as $row) {
            $received[$row->how] = ['count' => (int) $row->n, 'amount' => (float) $row->amount];
        }

        return $received;
    }

    private function list(): BaseBuilder
    {
        return $this->db->table('layby_payments AS p')->select("p.*, l.layby_number, TRIM(CONCAT(e.first_name, ' ', e.last_name)) AS taken_by")
            ->join('layby_plans AS l', 'l.id = p.layby_id', 'left')->join('people AS e', 'e.person_id = p.person_id', 'left')
            ->orderBy('p.paid_at', 'ASC')->orderBy('p.id', 'ASC');
    }
}
