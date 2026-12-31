<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Libraries\Print_till;
use App\Libraries\Till_payments;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * This computer's own post: messages it has to send, and applying the ones it
 * gets. A message and the note that it was applied are saved together, so
 * each one takes effect exactly once.
 */
class Mailbox
{
    private const PAGE       = 50;
    private const PAGE_BYTES = 2_000_000;
    private const TRIES      = 5;

    /**
     * @var list<callable> work with the outside world, done after the message is saved
     */
    private array $after = [];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param string $subject lets the sender see whether news about the same thing is still waiting
     */
    public function send(string $toCode, string $topic, array $payload, string $subject = ''): void
    {
        $this->db->table('sync_outbox')->insert([
            'uuid'    => Sync_settings::uuid(), 'to_code' => $toCode, 'topic' => $topic, 'subject' => $subject,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function isWaiting(string $subject): bool
    {
        return $this->db->table('sync_outbox')->where('subject', $subject)->countAllResults() > 0;
    }

    /**
     * @return list<array{uuid:string,to:string,topic:string,payload:array}>
     */
    public function outgoing(): array
    {
        $page  = [];
        $bytes = 0;

        foreach ($this->db->table('sync_outbox')->orderBy('id', 'ASC')->limit(self::PAGE)->get()->getResult() as $row) {
            $bytes += strlen($row->payload);
            if ($page !== [] && $bytes > self::PAGE_BYTES) {
                break;
            }
            $page[] = ['uuid' => $row->uuid, 'to' => $row->to_code, 'topic' => $row->topic, 'payload' => json_decode($row->payload, true) ?: []];
        }

        return $page;
    }

    /**
     * @param list<string> $uuids
     */
    public function sent(array $uuids): void
    {
        if ($uuids !== []) {
            $this->db->table('sync_outbox')->whereIn('uuid', $uuids)->delete();
        }
    }

    /**
     * @return list<string> messages applied here that the server has not been told about
     */
    public function unconfirmed(): array
    {
        return array_column($this->db->table('sync_inbox')->select('uuid')->where('confirmed', 0)->limit(500)->get()->getResultArray(), 'uuid');
    }

    /**
     * @param list<string> $uuids
     */
    public function confirmed(array $uuids): void
    {
        if ($uuids !== []) {
            $this->db->table('sync_inbox')->whereIn('uuid', $uuids)->update(['confirmed' => 1]);
        }
        $this->db->table('sync_inbox')->where(['confirmed' => 1, 'error' => null])->where('applied_at <', date('Y-m-d H:i:s', strtotime('-60 days')))->delete();
    }

    /**
     * @param list<array{uuid:string,from:string,topic:string,payload:array}> $messages
     *
     * @return int how many were dealt with; it stops at one that has to be tried again
     */
    public function receive(array $messages): int
    {
        $count = 0;

        foreach ($messages as $message) {
            if (! $this->apply($message)) {
                break;
            }
            $count++;
        }

        return $count;
    }

    public function failedCount(): int
    {
        return $this->db->table('sync_inbox')->where('error IS NOT NULL')->countAllResults();
    }

    /**
     * Try the messages that were set aside again.
     */
    public function retryFailed(): int
    {
        $done = 0;

        foreach ($this->db->table('sync_inbox')->where('error IS NOT NULL')->orderBy('applied_at', 'ASC')->limit(200)->get()->getResult() as $row) {
            $message = ['uuid' => $row->uuid, 'from' => $row->from_code, 'topic' => $row->topic, 'payload' => json_decode((string) $row->payload, true) ?: []];

            try {
                $this->run($message, true);
                $done++;
            } catch (Throwable $e) {
                $this->db->table('sync_inbox')->where('uuid', $row->uuid)->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
            }
        }

        return $done;
    }

    private function apply(array $message): bool
    {
        $uuid = (string) $message['uuid'];
        if ($this->db->table('sync_inbox')->where('uuid', $uuid)->countAllResults() > 0) {
            // Applied before, but the confirmation got lost.
            $this->db->table('sync_inbox')->where('uuid', $uuid)->update(['confirmed' => 0]);

            return true;
        }

        try {
            $this->run($message);

            return true;
        } catch (Throwable $e) {
            // Busy with a sale at this very moment: simply try again.
            if ($e instanceof DatabaseException && in_array($e->getCode(), [1205, 1213], true)) {
                return false;
            }

            return $this->setAside($message, $e);
        }
    }

    private function run(array $message, bool $again = false): void
    {
        $this->after = [];
        $this->db->transException(true)->transStart();

        try {
            $row = ['uuid' => $message['uuid'], 'topic' => (string) $message['topic'], 'applied_at' => date('Y-m-d H:i:s'), 'payload' => null, 'error' => null, 'confirmed' => (int) $again];
            $this->db->table('sync_inbox')->replace($row);
            $this->handle((string) $message['from'], (string) $message['topic'], (array) $message['payload']);
            if (! $this->db->transComplete()) {
                throw new RuntimeException('The database did not keep the change.');
            }
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0 && $this->db->transRollback()) {
                // Undo everything the message did.
            }
            // The failure is dealt with here; left standing it would undo every later message too.
            $this->db->resetTransStatus();

            throw $e;
        }

        foreach ($this->after as $task) {
            try {
                $task();
            } catch (Throwable $e) {
                log_message('error', '[Sync] After a message: ' . $e->getMessage());
            }
        }
    }

    private function handle(string $from, string $topic, array $payload): void
    {
        $later = function (callable $task): void {
            $this->after[] = $task;
        };

        match ($topic) {
            'job'           => (new Job_links($this->db))->receive($from, $payload, $later),
            'stock.move'    => (new Shop_stock($this->db))->move($from, $payload),
            'stock.request' => (new Shop_stock($this->db))->sendCopy($from),
            'stock.copy'    => (new Shop_stock($this->db))->applyCopy($from, $payload),
            'job.pay'       => (new Print_till())->paidElsewhere($from, $payload),
            'payment.check' => $later(static fn () => (new Till_payments())->refreshEcocash((string) ($payload['reference'] ?? ''))),
            default         => throw new DomainException("This version of the POS does not know the message \"{$topic}\". Update it."),
        };
    }

    /**
     * A message that keeps failing must not hold up everything behind it.
     */
    private function setAside(array $message, Throwable $e): bool
    {
        $settings       = new Sync_settings($this->db);
        [$uuid, $tries] = explode(' ', $settings->get('sync_inbox_trouble', '- 0'));
        $tries          = $uuid === $message['uuid'] ? (int) $tries + 1 : 1;
        $settings->set(['sync_inbox_trouble' => $message['uuid'] . ' ' . $tries]);
        log_message('error', "[Sync] Message {$message['topic']} from {$message['from']}, try {$tries}: " . $e->getMessage());
        if ($tries < self::TRIES) {
            return false;
        }
        $this->db->table('sync_inbox')->replace([
            'uuid'    => $message['uuid'], 'topic' => $message['topic'], 'from_code' => $message['from'], 'confirmed' => 0, 'applied_at' => date('Y-m-d H:i:s'),
            'payload' => json_encode($message['payload'], JSON_INVALID_UTF8_SUBSTITUTE), 'error' => mb_substr($e->getMessage(), 0, 500),
        ]);

        return true;
    }
}
