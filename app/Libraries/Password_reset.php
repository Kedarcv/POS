<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Employee;
use App\Models\Notification;
use CodeIgniter\Database\BaseConnection;
use Config\OSPOS;

/**
 * Getting back in after forgetting a password: with a code sent to the
 * person's own email, or with a manager who approves it at the screen.
 */
class Password_reset
{
    public const MIN_LENGTH    = 8;
    private const MINUTES      = 15;
    private const MAX_ATTEMPTS = 5;

    private BaseConnection $db;
    private Employee $employee;

    public function __construct(private readonly string $ipAddress, ?BaseConnection $db = null, private readonly ?Email_lib $mailer = null)
    {
        $this->db       = $db ?? db_connect();
        $this->employee = model(Employee::class);
    }

    /**
     * A new install says "mail", which goes nowhere on a shop's computer.
     */
    public static function canEmail(): bool
    {
        $config = config(OSPOS::class)->settings;

        return ! empty($config['email']) && match ($config['protocol'] ?? '') {
            'smtp'     => ! empty($config['smtp_host']),
            'sendmail' => ! empty($config['mailpath']) && @is_executable($config['mailpath']),
            default    => false,
        };
    }

    /**
     * Nobody is told whether the username exists or has an email address.
     */
    public function sendCode(string $username): void
    {
        $person = $this->find($username);
        if ($person === null || ! filter_var($person->email, FILTER_VALIDATE_EMAIL)) {
            log_message('info', '[Password] A code was asked for, but there is no such employee or no email address for them.');

            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->cancelCodes((int) $person->person_id);
        $this->record((int) $person->person_id, 'email', [
            'code_hash'  => password_hash($code, PASSWORD_DEFAULT),
            'expires_at' => date('Y-m-d H:i:s', time() + self::MINUTES * 60),
        ]);

        $text = lang('Login.reset_email', [esc($person->first_name), $code, self::MINUTES]);
        ($this->mailer ?? new Email_lib())->sendEmail($person->email, lang('Login.reset_email_subject'), nl2br($text));
    }

    public function resetWithCode(string $username, string $code, string $password): bool
    {
        $person = $this->find($username);
        if ($person === null) {
            return false;
        }

        $resets = $this->db->table('password_resets');
        $row    = $resets->where(['person_id' => $person->person_id, 'method' => 'email', 'used_at' => null])
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->orderBy('id', 'DESC')->limit(1)->get()->getRow();
        if ($row === null) {
            return false;
        }

        // Counted before looking, so guesses sent at the same moment all count.
        $resets->where('id', $row->id)->where('attempts <', self::MAX_ATTEMPTS)->set('attempts', 'attempts + 1', false)->update();
        if ($this->db->affectedRows() !== 1 || ! password_verify(trim($code), (string) $row->code_hash)) {
            return false;
        }

        // Only one request can use the code.
        $resets->where(['id' => $row->id, 'used_at' => null])->set('used_at', date('Y-m-d H:i:s'))->update();

        return $this->db->affectedRows() === 1 && $this->change($person, $password, lang('Login.reset_by_email'));
    }

    /**
     * @return string|null the language key of what is wrong, or null when it is done
     */
    public function resetWithManager(string $username, string $managerName, string $managerPassword, string $password): ?string
    {
        $manager = $this->find($managerName);
        if ($manager === null || ! $this->employee->check_password($managerName, $managerPassword) || ! $this->employee->isAdmin((int) $manager->person_id)) {
            return 'Login.reset_manager_wrong';
        }

        $person = $this->find($username);
        if ($person === null) {
            // Safe to say: a manager can see the list of employees anyway.
            return 'Login.reset_no_employee';
        }

        $approver = trim($manager->first_name . ' ' . $manager->last_name);
        if (! $this->change($person, $password, lang('Login.reset_by_manager', [$approver]))) {
            return 'Login.reset_failed';
        }
        $this->record((int) $person->person_id, 'manager', ['approved_by' => $manager->person_id, 'used_at' => date('Y-m-d H:i:s')]);

        return null;
    }

    private function change(object $person, string $password, string $how): bool
    {
        $id      = (int) $person->person_id;
        $changed = $this->employee->change_password(['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2], $id);
        if (! $changed) {
            return false;
        }

        $this->cancelCodes($id);
        $this->signOutEverywhere($id);

        $name = trim($person->first_name . ' ' . $person->last_name);

        foreach (array_unique([1, $id]) as $reader) {
            model(Notification::class)->createNotification($reader, lang('Login.reset_notice', [$name]), $how);
        }

        return true;
    }

    /**
     * Whoever was signed in with the old password is out.
     */
    private function signOutEverywhere(int $personId): void
    {
        if (! $this->db->tableExists('sessions')) {
            return;
        }
        $this->db->table('sessions')
            ->groupStart()
            ->like('data', "person_id|i:{$personId};")
            ->orLike('data', 'person_id|s:' . strlen((string) $personId) . ":\"{$personId}\";")
            ->groupEnd()
            ->delete();
    }

    private function cancelCodes(int $personId): void
    {
        $this->db->table('password_resets')
            ->where(['person_id' => $personId, 'method' => 'email', 'used_at' => null])
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->update(['expires_at' => date('Y-m-d H:i:s')]);
    }

    private function record(int $personId, string $method, array $more): void
    {
        $this->db->table('password_resets')->insert($more + [
            'person_id'  => $personId,
            'method'     => $method,
            'ip_address' => $this->ipAddress,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function find(string $username): ?object
    {
        return $this->db->table('employees')
            ->select('employees.person_id, first_name, last_name, email')
            ->join('people', 'people.person_id = employees.person_id')
            ->where(['username' => $username, 'employees.deleted' => 0])
            ->get(1)->getRow();
    }
}
