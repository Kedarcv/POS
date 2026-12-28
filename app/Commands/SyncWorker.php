<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Background_queue;
use App\Libraries\Sync\Branch_sync;
use App\Libraries\Sync\Change_tracker;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Zimra_lib;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Runs in the background on every install: sends WhatsApp messages and ERP
 * updates, sends fiscal receipts to ZIMRA, and keeps branches and head
 * office in step.
 */
class SyncWorker extends BaseCommand
{
    private const QUEUE_SECONDS = 3;
    private const SYNC_SECONDS  = 15;
    private const MAX_BACKOFF   = 300;

    protected $group       = 'POS';
    protected $name        = 'sync:worker';
    protected $description = 'Sends queued messages and keeps this branch in step with head office.';
    protected $usage       = 'sync:worker [--once] [--minutes 60]';
    protected $options     = [
        '--once'    => 'Do one round and stop (for cron).',
        '--minutes' => 'Stop after this many minutes so the supervisor starts a fresh process. Default 60.',
    ];

    public function run(array $params): int
    {
        $once     = CLI::getOption('once') !== null || array_key_exists('once', $params);
        $until    = time() + 60 * max(1, (int) (CLI::getOption('minutes') ?? $params['minutes'] ?? 60));
        $nextSync = 0;
        $failures = 0;
        $ok       = true;
        $checked  = false;

        do {
            try {
                $db = db_connect();
                $db->reconnect();
                // One worker per database, whatever starts it.
                if ((int) $db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '_worker'), 0) AS ok")->getRow()->ok !== 1) {
                    CLI::write('Another worker is already running.');

                    return $once ? EXIT_SUCCESS : EXIT_ERROR;
                }
                if (! $checked) {
                    // The web pages use the shop's time zone from the settings, the
                    // command line does not. Due times must mean the same in both.
                    date_default_timezone_set((new Sync_settings($db))->get('timezone') ?: date_default_timezone_get());
                    (new Change_tracker($db))->repair();
                    $checked = true;
                }
                $queue = new Background_queue($db);
                $queue->beat();
                $queue->process();
                (new Zimra_lib())->work();

                if (time() >= $nextSync) {
                    try {
                        $result   = (new Branch_sync($db))->run();
                        $failures = 0;
                        if ($result['records'] > 0) {
                            CLI::write(date('H:i:s') . " {$result['role']}: {$result['records']} records, {$result['pending']} waiting");
                        }
                        $nextSync = time() + ($result['pending'] > 0 ? self::QUEUE_SECONDS : self::SYNC_SECONDS);
                    } catch (Throwable $e) {
                        $ok       = false;
                        $nextSync = time() + min(self::MAX_BACKOFF, self::SYNC_SECONDS * 2 ** min(5, $failures++));
                        CLI::error(date('H:i:s') . ' ' . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                // Usually the database restarting: wait and carry on.
                $ok = false;
                CLI::error(date('H:i:s') . ' ' . $e->getMessage());
            }
            if (! $once) {
                sleep(self::QUEUE_SECONDS);
            }
        } while (! $once && time() < $until);

        return $ok ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
