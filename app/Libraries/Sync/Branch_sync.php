<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Libraries\Webhooks;
use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use DomainException;
use RuntimeException;
use Throwable;

/**
 * One round of keeping this install and the head office server the same.
 *
 * At a branch: send what changed, then fetch transfers, the branch list and
 * new item details. At head office: copy its own changes into the combined
 * tables, so reports treat every shop alike.
 *
 * A change leaves the queue only after head office confirmed that exact
 * version. If the line drops in between, it is sent again; every record is
 * complete, so receiving it twice changes nothing.
 *
 * The same round carries the post between computers: print jobs, stock
 * movements within a shop and design files.
 */
class Branch_sync
{
    private const BATCH        = 200;
    private const BUSY_SECONDS = 600;

    private Sync_settings $settings;
    private Mailbox $mailbox;
    private bool $moreToFetch = false;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->settings = new Sync_settings($db);
        $this->mailbox  = new Mailbox($db);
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
                if ($i > 0 && $changes === [] && ! $this->moreToFetch && $this->mailbox->outgoing() === []) {
                    break;
                }
                $total += $role === Sync_settings::HQ ? $this->mirrorOwn($changes) : $this->exchange($changes);
            }
            $total += $this->files($role)->run();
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
            if (str_contains($e->getMessage(), 'connection key is not valid')) {
                throw new Unknown_key('That server does not know this key. Leave the key empty to let this computer ask for access. Nothing was changed.');
            }

            throw $e;
        }
        $this->settings->set(['sync_role' => Sync_settings::BRANCH, 'sync_last_ok' => time(), 'sync_last_error' => '', 'sync_catalogue_fingerprint' => '']);
        $tracker = new Change_tracker($this->db);
        $tracker->repair();
        $tracker->queueEverything();
        (new Shop_stock($this->db))->refresh();

        return model(Branch::class)->getSelf();
    }

    public function pending(): int
    {
        return $this->db->table('sync_changes')->countAllResults() + $this->db->table('branch_transfers')->where('dirty', 1)->countAllResults()
            + $this->db->table('sync_outbox')->countAllResults() + (new Job_links($this->db))->pendingCount() + $this->db->table('print_job_files')->where('sync_state', 'send')->countAllResults();
    }

    /**
     * Something new to send: worth going now instead of at the next round.
     */
    public function hasNews(): bool
    {
        return (new Job_links($this->db))->pendingCount() > 0 || $this->db->table('sync_outbox')->countAllResults() > 0
                                                              || $this->db->table('sync_changes')->where('changed_at <= NOW()', null, false)->limit(1)->countAllResults() > 0;
    }

    /**
     * Messages went back and forth a moment ago, so more are likely.
     */
    public function isBusy(): bool
    {
        return time() - (int) $this->settings->get('sync_last_message', '0') < self::BUSY_SECONDS;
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
        if ($self->joined_at === null) {
            model(Branch::class)->update($self->id, ['joined_at' => date('Y-m-d H:i:s')]);
        }

        foreach ($this->db->table('branch_transfers')->where('dirty', 1)->get()->getResultArray() as $transfer) {
            (new Webhooks($this->db))->emit('transfer', $transfer['status'], (int) $self->id, ['items' => json_decode($transfer['items'], true)] + array_diff_key($transfer, ['dirty' => 1]));
            (new Transfers($this->db))->markSent($transfer['uuid'], (int) $transfer['revision']);
        }
        (new Shop_stock($this->db))->refresh();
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

        // The server's own shop has a mailbox like any other computer.
        $relay = new Relay($this->db);
        (new Job_links($this->db))->queue();
        $outgoing = $this->mailbox->outgoing();
        $this->mailbox->sent($relay->accept($self, $outgoing));
        $arrived = $this->mailbox->receive($relay->waiting((int) $self->id));
        $applied = $this->mailbox->unconfirmed();
        $relay->confirm((int) $self->id, $applied);
        $this->mailbox->confirmed($applied);
        $this->noteMessages($arrived, count($outgoing));

        return count($changes) + $arrived + count($outgoing);
    }

    private function noteMessages(int $arrived, int $sent): void
    {
        $this->moreToFetch = $arrived > 0;
        if ($arrived + $sent > 0) {
            $this->settings->set(['sync_last_message' => time()]);
        }
    }

    private function files(string $role): Job_files
    {
        if ($role === Sync_settings::HQ) {
            $store = new File_store($this->db);

            return new Job_files(
                $this->db,
                static fn (string $to, string $sha, int $size, int $offset, string $bytes): array => $store->append((int) (model(Branch::class)->findByCode($to)->id ?? 0), $sha, $size, $offset, $bytes),
                static fn (string $sha, int $offset): ?string => $store->read((int) model(Branch::class)->getSelf()->id, $sha, $offset),
            );
        }

        return new Job_files(
            $this->db,
            fn (string $to, string $sha, int $size, int $offset, string $bytes): array => $this->call('POST', 'file?' . http_build_query(['to' => $to, 'sha' => $sha, 'size' => $size, 'offset' => $offset]), $bytes),
            function (string $sha, int $offset): ?string {
                $response = $this->request('GET', 'file?' . http_build_query(['sha' => $sha, 'offset' => $offset]));

                return $response->getStatusCode() === 200 ? (string) $response->getBody() : null;
            },
        );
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
        (new Job_links($this->db))->queue();
        $messages = $this->mailbox->outgoing();
        $applied  = $this->mailbox->unconfirmed();
        $batch    = max((int) (microtime(true) * 1000), (int) $this->settings->get('sync_last_batch', '0') + 1);
        $this->settings->set(['sync_last_batch' => $batch]);

        $reply = $this->call('POST', 'exchange', [
            'batch'   => $batch, 'pending' => max(0, $this->pending() - count($records) - count($outgoing) - count($messages)), 'app_version' => config('App')->application_version,
            'records' => $records, 'messages' => $messages, 'received' => $applied, 'transfers' => $outgoing, 'transfers_since' => $this->settings->get('sync_transfers_since', '2000-01-01 00:00:00'),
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
        $this->mailbox->sent($reply['messages_accepted'] ?? []);
        $this->mailbox->confirmed($applied);
        $this->saveBranches($reply['branches'], (string) $reply['code']);
        (new Shop_stock($this->db))->refresh();

        foreach ($reply['transfers'] ?? [] as $transfer) {
            $transfers->apply($transfer, (string) $reply['code']);
        }
        $server   = (string) ($reply['server'] ?? '');
        $previous = $this->settings->get('sync_server_id');
        if ($server !== '' && $server !== $previous) {
            if ($previous !== '') {
                $this->startAtNewServer((string) $reply['code']);
                $reply['time'] = '2000-01-01 00:00:00';
            }
            $this->settings->set(['sync_server_id' => $server]);
        }
        $this->settings->set(['sync_transfers_since' => (string) $reply['time'], 'sync_hq_fingerprint' => (string) $reply['catalogue']]);

        $arrived = $this->mailbox->receive($reply['messages'] ?? []);
        $this->noteMessages($arrived, count($messages));

        return count($changes) - count($rejected) + count($outgoing) + count($messages) + $arrived;
    }

    /**
     * Another server took over and knows nothing yet. Whatever the old one had
     * not delivered is lost with it, so everything the other computers may
     * still need goes out again. They recognise what they already have.
     */
    private function startAtNewServer(string $code): void
    {
        $links = $this->db->prefixTable('print_job_links');
        $jobs  = $this->db->prefixTable('print_jobs');
        $files = $this->db->prefixTable('print_job_files');
        $this->db->table('branch_transfers')->where('from_code', $code)->update(['dirty' => 1]);
        $this->db->query("UPDATE {$links} l JOIN {$jobs} j ON j.id = l.print_job_id SET l.sent_rev = LEAST(l.sent_rev, l.acked_rev), l.told_rev = 0 WHERE l.sent_rev > l.acked_rev OR j.status NOT IN ('collected', 'cancelled')");
        $this->db->query("UPDATE {$files} f JOIN {$links} l ON l.print_job_id = f.print_job_id JOIN {$jobs} j ON j.id = f.print_job_id SET f.sync_state = 'send' WHERE f.sync_state = '' AND f.file_path <> '' AND f.uuid IS NOT NULL AND j.status NOT IN ('collected', 'cancelled')");
        $tracker = new Change_tracker($this->db);
        $tracker->repair();
        $tracker->queueEverything();
    }

    /**
     * Is there a POS server at this address? Changes nothing.
     */
    public static function look(string $address): string
    {
        $address = Sync_settings::cleanAddress($address);

        try {
            $response = Services::curlrequest([], null, null, false)->request('GET', $address . '/api/sync/health', ['timeout' => 15, 'connect_timeout' => 8, 'http_errors' => false, 'allow_redirects' => false]);
        } catch (Throwable $e) {
            throw new DomainException("Nothing answers at {$address}. " . $e->getMessage());
        }
        $reply = json_decode((string) $response->getBody(), true);
        if (! is_array($reply) || ! isset($reply['server'], $reply['worker'])) {
            throw new DomainException("Something answers at {$address}, but it is not a BeamLink POS server (HTTP {$response->getStatusCode()}).");
        }
        if (! $reply['server']) {
            throw new DomainException("There is a BeamLink POS at {$address}, but it is not set up as the server.");
        }

        return $reply['worker'] ? "The server at {$address} is running." : "The server at {$address} answers, but its background worker is not running, so webhooks and the server's own print jobs wait.";
    }

    /**
     * A print job made at the server, asked for with the customer's reference.
     *
     * @return array{number: string, about: string, owed: float}
     */
    public function jobToPay(string $reference): array
    {
        return $this->call('GET', 'job?reference=' . rawurlencode($reference))['job'];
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
            $reply = $this->call('GET', 'catalogue?after=' . $after);
            $items = $reply['items'];
            if ($after === 0 && isset($reply['prices'], $reply['machines'])) {
                $catalogue->applyPrintShop($reply['prices'], $reply['machines']);
            }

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
            $row     = array_intersect_key($branch, array_flip(['code', 'name', 'address', 'city', 'phone', 'email', 'manager', 'opening_hours', 'status', 'is_hq', 'shop_code', 'print_code'])) + ['is_self' => (int) ($branch['code'] === $selfCode)];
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

    private function call(string $method, string $path, array|string|null $body = null): array
    {
        $response = $this->request($method, $path, $body);
        $reply    = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || ! is_array($reply) || empty($reply['ok'])) {
            throw new RuntimeException('Head office answered: ' . (is_array($reply) && isset($reply['error']) ? $reply['error'] : 'HTTP ' . $response->getStatusCode()));
        }

        return $reply;
    }

    private function request(string $method, string $path, array|string|null $body = null): ResponseInterface
    {
        $options = ['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false, 'headers' => [
            'Accept' => 'application/json', 'X-Branch-Key' => $this->settings->key(), 'X-Install-Id' => $this->settings->installId(),
        ]];
        if ($body !== null) {
            $options['headers']['Content-Type'] = is_string($body) ? 'application/octet-stream' : 'application/json';
            $options['body']                    = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        try {
            return Services::curlrequest([], null, null, false)->request($method, $this->settings->get('sync_hq_url') . '/api/sync/' . $path, $options);
        } catch (Throwable $e) {
            throw new RuntimeException('Head office cannot be reached: ' . $e->getMessage(), 0, $e);
        }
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
