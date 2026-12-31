<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printjob;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Work that must not make the person at the screen wait: WhatsApp messages
 * and updates to the BeamLink ERP.
 *
 * Jobs are stored first and retried with a growing delay, so an internet
 * outage delays them instead of losing them. `php spark sync:worker`
 * processes them. When no worker is running, dispatch() runs the job straight
 * away so nothing depends on the worker being set up.
 */
class Background_queue
{
    public const HEARTBEAT_KEY         = 'worker_heartbeat';
    private const MAX_ATTEMPTS         = 12;
    private const CLAIM_SECONDS        = 300;
    private const HEARTBEAT_STALE_SECS = 120;

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    public function dispatch(string $type, array $payload): void
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $jobs    = $this->db->table('background_jobs');

        if ($jobs->where(['type' => $type, 'payload' => $encoded, 'status' => 'pending'])->countAllResults() > 0) {
            return;
        }

        $jobs->insert([
            'type'         => $type,
            'payload'      => $encoded,
            'status'       => 'pending',
            'available_at' => date('Y-m-d H:i:s'),
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
        // Read now: the next query clears it.
        $id = (int) $this->db->insertID();

        if (! $this->isWorkerRunning()) {
            $this->process(1, $id);
        }
    }

    /**
     * @return array{done:int,failed:int}
     */
    public function process(int $limit = 20, ?int $onlyId = null): array
    {
        $result = ['done' => 0, 'failed' => 0];

        for ($i = 0; $i < $limit; $i++) {
            $job = $this->claim($onlyId);
            if ($job === null) {
                break;
            }

            try {
                $this->run($job->type, json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR));
                $this->db->table('background_jobs')->where('id', $job->id)->delete();
                $result['done']++;
            } catch (Throwable $e) {
                $this->retryLater($job, $e);
                $result['failed']++;
            }
        }

        return $result;
    }

    public function pendingCount(): int
    {
        return $this->db->table('background_jobs')->whereIn('status', ['pending', 'running'])->countAllResults();
    }

    public function failedCount(): int
    {
        return $this->db->table('background_jobs')->where('status', 'failed')->countAllResults();
    }

    public function beat(): void
    {
        $this->db->query(
            'REPLACE INTO ' . $this->db->prefixTable('app_config') . ' (`key`, `value`) VALUES (?, ?)',
            [self::HEARTBEAT_KEY, (string) time()],
        );
    }

    public function lastBeat(): ?int
    {
        $value = $this->db->table('app_config')->where('key', self::HEARTBEAT_KEY)->get()->getRow()?->value;

        return $value === null ? null : (int) $value;
    }

    public function isWorkerRunning(): bool
    {
        $beat = $this->lastBeat();

        return $beat !== null && time() - $beat < self::HEARTBEAT_STALE_SECS;
    }

    /**
     * Take one due job. The conditional UPDATE means two workers can never
     * take the same one; a job whose worker died becomes due again.
     */
    private function claim(?int $onlyId): ?object
    {
        $now     = date('Y-m-d H:i:s');
        $builder = $this->db->table('background_jobs')
            ->whereIn('status', ['pending', 'running'])
            ->where('available_at <=', $now)
            ->orderBy('id', 'ASC')
            ->limit(1);
        if ($onlyId !== null) {
            $builder->where('id', $onlyId);
        }
        $job = $builder->get()->getRow();

        if ($job === null) {
            return null;
        }

        $this->db->table('background_jobs')
            ->where(['id' => $job->id, 'attempts' => $job->attempts])
            ->set('status', 'running')
            ->set('attempts', (int) $job->attempts + 1)
            ->set('available_at', date('Y-m-d H:i:s', time() + self::CLAIM_SECONDS))
            ->update();

        if ($this->db->affectedRows() !== 1) {
            return null;
        }
        $job->attempts = (int) $job->attempts + 1;

        return $job;
    }

    private function retryLater(object $job, Throwable $e): void
    {
        $delay = min(3600, 30 * 2 ** ($job->attempts - 1));

        $this->db->table('background_jobs')->where('id', $job->id)->update([
            'status'       => $job->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
            'available_at' => date('Y-m-d H:i:s', time() + $delay),
            'last_error'   => mb_substr($e->getMessage(), 0, 500),
        ]);
        log_message('warning', "[Background] {$job->type} #{$job->id} attempt {$job->attempts}: " . $e->getMessage());
    }

    private function run(string $type, array $payload): void
    {
        match ($type) {
            'whatsapp'      => $this->sendWhatsApp($payload),
            'erp_print_job' => $this->pushPrintJob((int) $payload['id']),
            default         => throw new InvalidArgumentException("Unknown background job type {$type}"),
        };
    }

    private function sendWhatsApp(array $payload): void
    {
        // An answer that is stuck this long no longer fits the conversation.
        if (isset($payload['until']) && time() > (int) $payload['until']) {
            return;
        }
        $whatsapp = service('whatsapp');
        if (isset($payload['kind'])) {
            $whatsapp->notice((string) $payload['phone'], (string) $payload['kind'], (array) $payload['values']);
        } else {
            $whatsapp->text((string) $payload['phone'], (string) $payload['message']);
        }
    }

    /**
     * The first push creates the job on the ERP and remembers the id it was
     * given; later pushes update that same job.
     */
    private function pushPrintJob(int $id): void
    {
        $model = model(Printjob::class);
        $job   = $model->find($id);
        if ($job === null) {
            return;
        }

        $sync   = new BeamlinkSync();
        $result = empty($job->external_ref)
            ? $sync->pushPrintJob('print_job_created', (array) $job)
            : $sync->updatePrintJob([
                'id'         => $job->external_ref,
                'status'     => $job->status,
                'quantity'   => (int) $job->quantity,
                'notes'      => $job->notes ?? '',
                'material'   => $job->material,
                'width_mm'   => $job->width_mm,
                'height_mm'  => $job->height_mm,
                'unit_cost'  => $job->unit_cost,
                'total_cost' => $job->total_cost,
            ]);

        if (! ($result['ok'] ?? false)) {
            throw new RuntimeException('BeamLink ERP: ' . ($result['error'] ?? 'HTTP ' . ($result['code'] ?? '?')));
        }

        $changes = ['erp_dirty' => 0];
        $data    = $result['data'] ?? null;
        $remote  = is_array($data) ? ($data['job']['id'] ?? $data['id'] ?? $data['data']['id'] ?? null) : null;
        if (empty($job->external_ref) && is_scalar($remote) && (string) $remote !== '') {
            $changes['external_ref'] = (string) $remote;
        }
        $model->update($id, $changes);
    }
}
