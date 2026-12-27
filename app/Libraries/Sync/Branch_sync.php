<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;
use Config\Services;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * One round of keeping this install and head office the same.
 *
 * At a branch: send what changed, then fetch transfers, the branch list and
 * new item details. At head office: copy its own changes into the combined
 * tables, so reports treat every shop alike.
 *
 * A change leaves the queue only after head office confirmed that exact
 * version. If the line drops in between, it is sent again; every record is
 * complete, so receiving it twice changes nothing.
 */
class Branch_sync
{
    private const BATCH = 200;

    private Sync_settings $settings;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->settings = new Sync_settings($db);
    }

    /**
     * @return array{role:string,records:int,pending:int}
     */
    public function run(int $maxBatches = 25): array
    {
        $role = $this->settings->role();
        if ($role === Sync_settings::OFF) {
            return ['role' => $role, 'records' => 0, 'pending' => 0];
        }
        // The worker and the "Sync now" button must not both send at once.
        if ((int) $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '_branch_sync'), 0) AS ok")->getRow()->ok !== 1) {
            return ['role' => $role, 'records' => 0, 'pending' => $this->pending()];
        }

        $start = hrtime(true);
        $total = 0;

        try {
            for ($i = 0; $i < $maxBatches; $i++) {
                $changes = $this->nextChanges();
                if ($i > 0 && $changes === []) {
                    break;
                }
                $total += $role === Sync_settings::HQ ? $this->mirrorOwn($changes) : $this->exchange($changes);
            }
            if ($role === Sync_settings::BRANCH) {
                $total += $this->pullCatalogue();
            }
            $this->settings->set(['sync_last_ok' => time(), 'sync_last_error' => '']);
            if ($total > 0) {
                $this->log($role === Sync_settings::HQ ? 'local' : 'sent', 'ok', $total, '', $start);
            }
        } catch (Throwable $e) {
            if ($this->settings->get('sync_last_error') !== $e->getMessage()) {
                $this->log('sent', 'error', $total, $e->getMessage(), $start);
            }
            $this->settings->set(['sync_last_error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '_branch_sync'))");
        }

        return ['role' => $role, 'records' => $total, 'pending' => $this->pending()];
    }

    /**
     * Check an address and key by asking head office who we are.
     */
    public function connect(string $address, string $key): object
    {
        $previous = ['sync_role' => $this->settings->role(), 'sync_hq_url' => $this->settings->get('sync_hq_url'), 'sync_api_key' => $this->settings->get('sync_api_key')];
        $this->settings->set(['sync_hq_url' => Sync_settings::cleanAddress($address)]);
        $this->settings->saveKey($key);

        try {
            $this->exchange([]);
        } catch (Throwable $e) {
            $this->settings->set($previous);

            throw $e;
        }
        $this->settings->set(['sync_role' => Sync_settings::BRANCH, 'sync_last_ok' => time(), 'sync_last_error' => '', 'sync_catalogue_fingerprint' => '']);
        $tracker = new Change_tracker($this->db);
        $tracker->repair();
        $tracker->queueEverything();

        return model(Branch::class)->getSelf();
    }

    public function pending(): int
    {
        return $this->db->table('sync_changes')->countAllResults() + $this->db->table('branch_transfers')->where('dirty', 1)->countAllResults();
    }

    /**
     * @return list<object>
     */
    private function nextChanges(): array
    {
        return $this->db->table('sync_changes')->where('changed_at <= NOW()', null, false)->orderBy('changed_at', 'ASC')->limit(self::BATCH)->get()->getResult();
    }

    private function mirrorOwn(array $changes): int
    {
        $self = model(Branch::class)->getSelf() ?? throw new DomainException('Head office has no branch record of its own.');
        $this->db->table('branch_transfers')->where('dirty', 1)->update(['dirty' => 0]);
        $mirror   = new Mirror($this->db);
        $snapshot = new Snapshot($this->db);

        foreach ($changes as $change) {
            try {
                $mirror->apply((int) $self->id, $change->entity, (int) $change->record_id, (int) $change->sub_id, $snapshot->build($change->entity, (int) $change->record_id, (int) $change->sub_id));
                $this->done($change);
            } catch (Throwable $e) {
                $this->postpone($change, $e->getMessage());
            }
        }
        model(Branch::class)->update($self->id, ['last_seen_at' => date('Y-m-d H:i:s'), 'last_sync_at' => date('Y-m-d H:i:s'), 'pending_records' => 0]);

        return count($changes);
    }

    private function exchange(array $changes): int
    {
        $snapshot  = new Snapshot($this->db);
        $transfers = new Transfers($this->db);
        $records   = [];

        foreach ($changes as $change) {
            $records[] = [
                'entity' => $change->entity, 'id' => (int) $change->record_id, 'sub' => (int) $change->sub_id,
                'data'   => $snapshot->build($change->entity, (int) $change->record_id, (int) $change->sub_id),
            ];
        }
        $outgoing = $transfers->unsent();
        $batch    = max((int) (microtime(true) * 1000), (int) $this->settings->get('sync_last_batch', '0') + 1);
        $this->settings->set(['sync_last_batch' => $batch]);

        $reply = $this->call('POST', 'exchange', [
            'batch'   => $batch, 'pending' => max(0, $this->pending() - count($records) - count($outgoing)), 'app_version' => config('App')->application_version,
            'records' => $records, 'transfers' => $outgoing, 'transfers_since' => $this->settings->get('sync_transfers_since', '2000-01-01 00:00:00'),
        ]);
        if (! empty($reply['stale'])) {
            $this->settings->set(['sync_last_batch' => (int) $reply['last_batch']]);

            throw new RuntimeException('Head office already has a newer batch. The next round sends this one again.');
        }

        $rejected = $reply['rejected'] ?? [];

        foreach ($changes as $i => $change) {
            isset($rejected[$i]) ? $this->postpone($change, (string) $rejected[$i]) : $this->done($change);
        }

        foreach ($reply['transfers_accepted'] ?? [] as $uuid => $revision) {
            $transfers->markSent((string) $uuid, (int) $revision);
        }
        $this->saveBranches($reply['branches'], (string) $reply['code']);

        foreach ($reply['transfers'] ?? [] as $transfer) {
            $transfers->apply($transfer, (string) $reply['code']);
        }
        $this->settings->set(['sync_transfers_since' => (string) $reply['time'], 'sync_hq_fingerprint' => (string) $reply['catalogue']]);

        return count($changes) - count($rejected) + count($outgoing);
    }

    private function pullCatalogue(): int
    {
        $latest = $this->settings->get('sync_hq_fingerprint');
        if ($this->settings->get('sync_catalogue', '1') !== '1' || $latest === '' || $latest === $this->settings->get('sync_catalogue_fingerprint')) {
            return 0;
        }
        $catalogue = new Catalogue($this->db);
        $after     = 0;
        $count     = 0;

        do {
            $items = $this->call('GET', 'catalogue?after=' . $after)['items'];

            foreach ($items as $item) {
                $catalogue->apply($item);
                $after = (int) $item['item_id'];
                $count++;
            }
        } while ($items !== []);
        $this->settings->set(['sync_catalogue_fingerprint' => $latest]);

        return $count;
    }

    private function saveBranches(array $branches, string $selfCode): void
    {
        $model = model(Branch::class);
        $codes = [];

        foreach ($branches as $branch) {
            $row     = array_intersect_key($branch, array_flip(['code', 'name', 'address', 'city', 'phone', 'email', 'manager', 'opening_hours', 'status', 'is_hq'])) + ['is_self' => (int) ($branch['code'] === $selfCode)];
            $codes[] = $branch['code'];
            $local   = $model->findByCode($branch['code']);
            if ($local === null) {
                $model->insert($row);
            } elseif (array_diff_assoc(array_map('strval', $row), array_map('strval', array_intersect_key((array) $local, $row))) !== []) {
                $model->update($local->id, $row);
            }
        }
        if ($codes !== []) {
            $model->whereNotIn('code', $codes)->delete();
        }
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        $options = ['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false, 'headers' => [
            'Accept' => 'application/json', 'X-Branch-Key' => $this->settings->key(), 'X-Install-Id' => $this->settings->installId(),
        ]];
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body']                    = json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        try {
            $response = Services::curlrequest([], null, null, false)->request($method, $this->settings->get('sync_hq_url') . '/api/sync/' . $path, $options);
        } catch (Throwable $e) {
            throw new RuntimeException('Head office cannot be reached: ' . $e->getMessage(), 0, $e);
        }
        $reply = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || ! is_array($reply) || empty($reply['ok'])) {
            throw new RuntimeException('Head office answered: ' . (is_array($reply) && isset($reply['error']) ? $reply['error'] : 'HTTP ' . $response->getStatusCode()));
        }

        return $reply;
    }

    private function done(object $change): void
    {
        $this->db->table('sync_changes')->where([
            'entity' => $change->entity, 'record_id' => $change->record_id, 'sub_id' => $change->sub_id, 'version' => $change->version,
        ])->delete();
    }

    /**
     * One bad record must not hold up the others: try it again in an hour.
     */
    private function postpone(object $change, string $reason): void
    {
        log_message('error', "[Branch sync] {$change->entity} {$change->record_id}: {$reason}");
        $this->db->table('sync_changes')->where(['entity' => $change->entity, 'record_id' => $change->record_id, 'sub_id' => $change->sub_id])
            ->set('changed_at', 'DATE_ADD(NOW(), INTERVAL 1 HOUR)', false)->update();
    }

    private function log(string $direction, string $status, int $records, string $message, int $start): void
    {
        $this->db->table('sync_log')->insert([
            'direction'   => $direction, 'status' => $status, 'records' => $records, 'message' => mb_substr($message, 0, 500),
            'duration_ms' => (int) ((hrtime(true) - $start) / 1e6), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('sync_log')->where('created_at <', date('Y-m-d H:i:s', strtotime('-90 days')))->delete();
    }
}
