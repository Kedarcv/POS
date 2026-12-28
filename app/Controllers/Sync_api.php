<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Sync\Catalogue;
use App\Libraries\Sync\Mirror;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Sync\Transfers;
use App\Models\Branch;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * What branch installs talk to at head office. There is no login: each call
 * carries the branch's own key, of which only a hash is stored here.
 */
class Sync_api extends BaseController
{
    private const MAX_RECORDS = 500;

    /**
     * POST /api/sync/exchange
     */
    public function exchange(): ResponseInterface
    {
        $branch = $this->authenticate();
        if ($branch instanceof ResponseInterface) {
            return $branch;
        }

        $body = json_decode((string) $this->request->getBody(), true);
        if (! is_array($body) || ! is_array($body['records'] ?? null) || count($body['records']) > self::MAX_RECORDS) {
            return $this->refuse(400, 'The request could not be read.');
        }

        $db = db_connect();
        // Batches are handled one at a time and in order, so a delayed older
        // one can never overwrite what a newer one already brought.
        if ((int) $db->query('SELECT GET_LOCK(CONCAT(DATABASE(), ?), 30) AS ok', ['_sync_in_' . $branch->id])->getRow()->ok !== 1) {
            return $this->refuse(503, 'Head office is still busy with the previous batch.');
        }

        try {
            $last = (int) model(Branch::class)->find($branch->id)->last_batch;
            if ((int) ($body['batch'] ?? 0) <= $last) {
                return $this->response->setJSON(['ok' => true, 'stale' => true, 'last_batch' => $last]);
            }

            return $this->response->setJSON($this->process($branch, $body));
        } catch (Throwable $e) {
            log_message('error', "[Branch sync] {$branch->code}: " . $e->getMessage());

            return $this->refuse(500, 'Head office could not store the batch.');
        } finally {
            $db->query('SELECT RELEASE_LOCK(CONCAT(DATABASE(), ?))', ['_sync_in_' . $branch->id]);
        }
    }

    /**
     * GET /api/sync/catalogue?after=0
     */
    public function catalogue(): ResponseInterface
    {
        $branch = $this->authenticate();
        if ($branch instanceof ResponseInterface) {
            return $branch;
        }

        return $this->response->setJSON(['ok' => true, 'items' => (new Catalogue(db_connect()))->page((int) $this->request->getGet('after'))]);
    }

    private function process(object $branch, array $body): array
    {
        $db       = db_connect();
        $start    = hrtime(true);
        $now      = date('Y-m-d H:i:s');
        $mirror   = new Mirror($db);
        $rejected = [];

        foreach (array_values($body['records']) as $i => $record) {
            try {
                $mirror->apply((int) $branch->id, (string) ($record['entity'] ?? ''), (int) ($record['id'] ?? 0), (int) ($record['sub'] ?? 0), is_array($record['data'] ?? null) ? $record['data'] : null);
            } catch (Throwable $e) {
                $rejected[$i] = mb_substr($e->getMessage(), 0, 200);
            }
        }

        $transfers = new Transfers($db);
        $self      = model(Branch::class)->getSelf();
        $accepted  = [];

        foreach (array_slice(is_array($body['transfers'] ?? null) ? $body['transfers'] : [], 0, 100) as $transfer) {
            if (! is_array($transfer) || ! is_string($transfer['uuid'] ?? null) || (int) ($transfer['revision'] ?? 0) < 1) {
                continue;
            }

            try {
                if ($this->mayReport($branch, $transfer, $transfers)) {
                    $transfers->apply($transfer, (string) $self?->code);
                }
                $accepted[$transfer['uuid']] = (int) $transfer['revision'];
            } catch (Throwable $e) {
                // Not confirmed, so the branch sends this one again; the rest goes through.
                log_message('error', "[Branch sync] transfer {$transfer['uuid']} from {$branch->code}: " . $e->getMessage());
            }
        }

        model(Branch::class)->update($branch->id, [
            'last_batch'      => (int) $body['batch'], 'last_seen_at' => $now, 'last_sync_at' => $now,
            'pending_records' => max(0, (int) ($body['pending'] ?? 0)), 'app_version' => mb_substr((string) ($body['app_version'] ?? ''), 0, 30),
        ]);
        $count = count($body['records']) + count($accepted);
        if ($count > 0) {
            $db->table('sync_log')->insert([
                'branch_id' => $branch->id, 'direction' => 'received', 'status' => $rejected === [] ? 'ok' : 'error', 'records' => $count - count($rejected),
                'message'   => $rejected === [] ? '' : count($rejected) . ' not stored: ' . reset($rejected), 'duration_ms' => (int) ((hrtime(true) - $start) / 1e6), 'created_at' => $now,
            ]);
        }
        // Two minutes of overlap: news that was being saved during the previous
        // exchange is not missed, and news seen twice is ignored.
        $since = strtotime((string) ($body['transfers_since'] ?? '')) ?: 0;

        return [
            'ok'        => true, 'code' => $branch->code, 'time' => $now, 'rejected' => (object) $rejected, 'transfers_accepted' => (object) $accepted,
            'transfers' => $transfers->changedFor($branch->code, date('Y-m-d H:i:s', max(0, $since - 120))),
            'branches'  => array_map(static fn (object $b): array => [
                'code'    => $b->code, 'name' => $b->name, 'address' => $b->address, 'city' => $b->city, 'phone' => $b->phone, 'email' => $b->email,
                'manager' => $b->manager, 'opening_hours' => $b->opening_hours, 'status' => $b->status, 'is_hq' => (int) $b->is_hq,
            ], model(Branch::class)->getAllOrdered()),
            'catalogue' => (new Catalogue($db))->fingerprint(),
        ];
    }

    /**
     * A branch can send stock of its own, and answer for stock sent to it. Nothing else.
     */
    private function mayReport(object $branch, array &$transfer, Transfers $transfers): bool
    {
        if (preg_match('/^[0-9a-f-]{36}$/', (string) ($transfer['uuid'] ?? '')) !== 1 || ! is_array(json_decode((string) ($transfer['items'] ?? ''), true))) {
            return false;
        }
        $known = $transfers->find($transfer['uuid']);
        if ($known === null) {
            return ($transfer['from_code'] ?? '') === $branch->code && model(Branch::class)->findByCode((string) ($transfer['to_code'] ?? '')) !== null;
        }
        if ($known->to_code !== $branch->code || $known->status !== 'sent' || ! in_array($transfer['status'] ?? '', ['received', 'declined'], true)) {
            return false;
        }
        $transfer = array_intersect_key($transfer, array_flip(['uuid', 'status', 'items', 'received_by', 'received_at', 'revision'])) + (array) $known;

        return true;
    }

    private function authenticate(): object
    {
        if ((new Sync_settings(db_connect()))->role() !== Sync_settings::HQ) {
            return $this->refuse(404, 'This install is not head office.');
        }
        $key    = $this->request->getHeaderLine('X-Branch-Key');
        $branch = $key === '' ? null : model(Branch::class)->where('api_key_hash', hash('sha256', $key))->where('status', 'active')->where('is_self', 0)->first();
        if ($branch === null) {
            // Slows down guessing; a branch with the right key never gets here.
            if (! service('throttler')->check('sync' . md5($this->request->getIPAddress()), 30, MINUTE)) {
                return $this->refuse(429, 'Too many wrong keys. Try again in a minute.');
            }

            return $this->refuse(401, 'The connection key is not valid. Ask head office for a new one.');
        }

        $install = $this->request->getHeaderLine('X-Install-Id');
        if (preg_match('/^[0-9a-f-]{36}$/', $install) !== 1) {
            return $this->refuse(400, 'The install did not identify itself.');
        }
        if ($branch->install_id === null) {
            model(Branch::class)->update($branch->id, ['install_id' => $install]);
        } elseif ($branch->install_id !== $install) {
            // Two computers sharing one key would overwrite each other's sales.
            return $this->refuse(409, "{$branch->name} already runs on another computer. Restore that computer's backup here, or add a new branch.");
        }

        return $branch;
    }

    private function refuse(int $status, string $message): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON(['ok' => false, 'error' => $message]);
    }
}
