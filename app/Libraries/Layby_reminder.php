<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Asks customers on WhatsApp to come in and pay their layby. Sent only when an
 * administrator presses the button, and at most once a day for each layby.
 */
class Layby_reminder
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public function send(int $laybyId, int $personId): void
    {
        $layby = $this->open()->where('l.id', $laybyId)->get()->getRow();
        if ($layby === null) {
            throw new DomainException('Nothing is owed on this layby.');
        }
        if (Whatsapp::phone($layby->phone_number) === '') {
            throw new DomainException('This customer has no complete phone number. Add it on their customer page first.');
        }
        if (! Whatsapp::isSetUp()) {
            throw new DomainException('WhatsApp is not set up on this server yet.');
        }
        if ($this->remindedToday($laybyId)) {
            throw new DomainException('This customer was already reminded today.');
        }
        $values = [trim((string) $layby->first_name) ?: 'there', $layby->layby_number, $this->owed($layby)];
        $this->db->table('layby_reminders')->insert(['layby_id' => $laybyId, 'person_id' => $personId, 'created_at' => date('Y-m-d H:i:s')]);
        (new Background_queue())->dispatch('whatsapp', ['phone' => $layby->phone_number, 'kind' => 'layby_reminder', 'values' => $values]);
    }

    /**
     * Everyone whose payment is late and who can be reached and was not reminded today.
     *
     * @return list<int>
     */
    public function late(): array
    {
        $rows = $this->open()
            ->whereIn('l.id', static fn ($due) => $due->select('layby_id')->from('layby_installments')->whereIn('status', ['pending', 'partial'])->where('due_date <', date('Y-m-d')))
            ->whereNotIn('l.id', static fn ($done) => $done->select('layby_id')->from('layby_reminders')->where('created_at >=', date('Y-m-d')))
            ->get()->getResult();

        return array_map(static fn (object $row): int => (int) $row->id, array_values(array_filter($rows, static fn (object $row): bool => Whatsapp::phone($row->phone_number) !== '')));
    }

    public function last(int $laybyId): ?string
    {
        return $this->db->table('layby_reminders')->selectMax('created_at')->where('layby_id', $laybyId)->get()->getRow()->created_at;
    }

    private function remindedToday(int $laybyId): bool
    {
        return $this->db->table('layby_reminders')->where(['layby_id' => $laybyId, 'created_at >=' => date('Y-m-d')])->countAllResults() > 0;
    }

    private function open()
    {
        return $this->db->table('layby_plans AS l')->select('l.id, l.layby_number, l.balance, p.first_name, p.phone_number')
            ->join('people AS p', 'p.person_id = l.customer_id')->whereIn('l.status', ['active', 'overdue'])->where('l.balance >', 0);
    }

    private function owed(object $layby): string
    {
        $late = $this->db->table('layby_installments')->select('SUM(amount_due - amount_paid) AS due', false)
            ->where('layby_id', $layby->id)->whereIn('status', ['pending', 'partial'])->where('due_date <=', date('Y-m-d'))->get()->getRow();
        $due = min((float) $layby->balance, round((float) $late->due, 2));

        return ($due > 0 ? to_currency((string) $due) . ' is due now, and ' : '') . to_currency($layby->balance) . ($due > 0 ? ' is left in total' : ' is left to pay');
    }
}
