<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Sync\Change_tracker;
use App\Libraries\Sync\Sync_settings;
use App\Models\Branch;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Turns a fresh install into the server the branches talk to. Safe to run at
 * every start: whatever is already set up is left alone.
 */
class ServerSetup extends BaseCommand
{
    private const FACTORY_PASSWORD = 'pointofsale';

    protected $group       = 'POS';
    protected $name        = 'server:setup';
    protected $description = 'Makes this install the head office server. Reads HQ_NAME, HQ_CODE and ADMIN_PASSWORD from the environment.';
    protected $usage       = 'server:setup';

    public function run(array $params): int
    {
        $db       = db_connect();
        $settings = new Sync_settings($db);
        $admin    = $db->table('employees')->where('username', 'admin')->get()->getRow();

        // The factory password is public knowledge, and this install faces the internet.
        if ($admin !== null && password_verify(self::FACTORY_PASSWORD, (string) $admin->password)) {
            $password = getenv('ADMIN_PASSWORD') ?: '';
            if (strlen($password) < 10 || $password === self::FACTORY_PASSWORD) {
                CLI::error('Set ADMIN_PASSWORD to a password of your own of at least 10 characters. The server does not start with the factory password.');

                return EXIT_ERROR;
            }
            $db->table('employees')->where('person_id', $admin->person_id)->update(['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2]);
            CLI::write('The admin password was changed to ADMIN_PASSWORD.');
        }

        if ($settings->role() !== Sync_settings::OFF) {
            return $settings->role() === Sync_settings::HQ ? EXIT_SUCCESS : EXIT_ERROR;
        }
        $branches = model(Branch::class);
        $self     = $branches->getSelf();
        if ($self === null) {
            $code = strtoupper(getenv('HQ_CODE') ?: 'HQ');
            if (preg_match('/^[A-Z0-9]{2,8}$/', $code) !== 1) {
                CLI::error('HQ_CODE must be 2 to 8 letters or digits.');

                return EXIT_ERROR;
            }
            $branches->insert(['code' => $code, 'name' => mb_substr(getenv('HQ_NAME') ?: 'Head office', 0, 120), 'is_self' => 1, 'is_hq' => 1]);
        } else {
            $branches->update($self->id, ['is_hq' => 1]);
        }
        $settings->set(['sync_role' => Sync_settings::HQ]);
        $tracker = new Change_tracker($db);
        $tracker->repair();
        $tracker->queueEverything();
        CLI::write('This install is now the head office server.');

        return EXIT_SUCCESS;
    }
}
