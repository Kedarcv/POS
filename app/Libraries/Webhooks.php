<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Sync\Sync_settings;
use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;
use Config\Services;
use DomainException;
use Throwable;

/**
 * Tells other systems what happens in the shops. Events are stored first and
 * sent in order; when an address does not answer, only that one waits.
 *
 * Every call is signed. The receiver checks
 *   X-Beamlink-Signature: t=<time>,v1=<HMAC-SHA256 of "<time>.<body>">
 */
class Webhooks
{
    public const EVENTS = [
        'sale'    => 'Sales and returns', 'print_job' => 'Print jobs', 'stock' => 'Stock levels', 'transfer' => 'Stock transfers', 'receiving' => 'Stock received',
        'expense' => 'Expenses', 'layby' => 'Laybys', 'cashup' => 'Cash-ups', 'customer' => 'Customers',
    ];
    private const PAGE      = 50;
    private const SECONDS   = 20;
    private const KEEP_SENT = 7;
    private const GIVE_UP   = 14;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param list<string> $events
     *
     * @return string the signing secret, shown once
     */
    public function add(string $name, string $url, array $events): string
    {
        $events = array_values(array_intersect(array_keys(self::EVENTS), $events));
        if (trim($name) === '' || $events === []) {
            throw new DomainException('Give the webhook a name and choose at least one kind of event.');
        }
        helper('security');
        if (! check_encryption()) {
            throw new DomainException('The secret could not be stored safely: this install has no encryption key.');
        }
        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $this->db->table('webhooks')->insert([
            'name'   => mb_substr(trim($name), 0, 150), 'url' => self::cleanAddress($url), 'secret' => base64_encode(Services::encrypter()->encrypt($secret)),
            'events' => implode(',', $events), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $secret;
    }

    /**
     * @return list<object> with how many events are waiting for each
     */
    public function all(): array
    {
        return $this->db->table('webhooks AS w')->select('w.*, (SELECT COUNT(*) FROM ' . $this->db->prefixTable('webhook_events') . ' e WHERE e.webhook_id = w.id AND e.sent_at IS NULL) AS waiting', false)
            ->orderBy('w.id', 'ASC')->get()->getResult();
    }

    public function remove(int $id): void
    {
        $this->db->table('webhook_events')->where('webhook_id', $id)->delete();
        $this->db->table('webhooks')->where('id', $id)->delete();
    }

    /**
     * Send a test event now and say how it went.
     */
    public function test(int $id): string
    {
        $hook  = $this->db->table('webhooks')->where('id', $id)->get()->getRow() ?? throw new DomainException('That webhook does not exist.');
        $error = $this->send($hook, 'test', self::body('test', ['message' => 'BeamLink POS can reach you.'], null), 'test-' . bin2hex(random_bytes(6)));
        if ($error !== null) {
            throw new DomainException('It did not work: ' . $error);
        }
        $this->db->table('webhooks')->where('id', $id)->update(['failures' => 0, 'next_try_at' => null, 'last_error' => '', 'last_sent_at' => date('Y-m-d H:i:s')]);

        return 'It works. ' . $hook->name . ' accepted the test event.';
    }

    public function emit(string $entity, string $action, int $branchId, array $data): void
    {
        $hooks = $this->db->table('webhooks')->where('active', 1)->get()->getResult();
        $hooks = array_filter($hooks, static fn (object $h): bool => in_array($entity, explode(',', $h->events), true));
        if ($hooks === []) {
            return;
        }
        $event = $entity . '.' . $action;
        $body  = self::body($event, $data, model(Branch::class)->find($branchId));

        foreach ($hooks as $hook) {
            $this->db->table('webhook_events')->insert(['webhook_id' => $hook->id, 'event' => $event, 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]);
        }
    }

    public function deliver(): int
    {
        $until = time() + self::SECONDS;
        $sent  = 0;
        $hooks = $this->db->table('webhooks')->where('active', 1)->groupStart()->where('next_try_at', null)->orWhere('next_try_at <=', date('Y-m-d H:i:s'))->groupEnd()->get()->getResult();

        foreach ($hooks as $hook) {
            foreach ($this->db->table('webhook_events')->where(['webhook_id' => $hook->id, 'sent_at' => null])->orderBy('id', 'ASC')->limit(self::PAGE)->get()->getResult() as $event) {
                if (time() >= $until) {
                    return $sent;
                }
                $error = $this->send($hook, $event->event, $event->body, (string) $event->id);
                if ($error !== null) {
                    $failures = (int) $hook->failures + 1;
                    $this->db->table('webhooks')->where('id', $hook->id)->update([
                        'failures' => $failures, 'last_error' => mb_substr($error, 0, 300), 'next_try_at' => date('Y-m-d H:i:s', time() + min(3600, 15 * 2 ** min(8, $failures - 1))),
                    ]);

                    continue 2;
                }
                $this->db->table('webhook_events')->where('id', $event->id)->update(['sent_at' => date('Y-m-d H:i:s')]);
                $sent++;
            }
            $this->db->table('webhooks')->where('id', $hook->id)->update(['failures' => 0, 'next_try_at' => null, 'last_error' => ''] + ($sent > 0 ? ['last_sent_at' => date('Y-m-d H:i:s')] : []));
        }

        return $sent;
    }

    public function cleanUp(): void
    {
        $this->db->table('webhook_events')->where('sent_at <', date('Y-m-d H:i:s', strtotime('-' . self::KEEP_SENT . ' days')))->delete();
        $this->db->table('webhook_events')->where('created_at <', date('Y-m-d H:i:s', strtotime('-' . self::GIVE_UP . ' days')))->delete();
    }

    public static function sign(string $body, string $secret, int $time): string
    {
        return "t={$time},v1=" . hash_hmac('sha256', $time . '.' . $body, $secret);
    }

    /**
     * Shop figures only leave the building encrypted.
     */
    public static function cleanAddress(string $url): string
    {
        $url   = trim($url);
        $parts = parse_url($url);
        $local = is_array($parts) && ($parts['scheme'] ?? '') === 'http' && filter_var(gethostbyname($parts['host'] ?? ''), FILTER_VALIDATE_IP) !== false
            && filter_var(gethostbyname($parts['host']), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || strlen($url) > 500 || (($parts['scheme'] ?? '') !== 'https' && ! $local)) {
            throw new DomainException('Enter a full https:// address. Plain http is only allowed on your own network.');
        }

        return $url;
    }

    private static function body(string $event, array $data, ?object $branch): string
    {
        return json_encode([
            'id'   => Sync_settings::uuid(), 'event' => $event, 'created_at' => date('c'), 'branch' => $branch === null ? null : ['code' => $branch->code, 'name' => $branch->name],
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }

    private function send(object $hook, string $event, string $body, string $delivery): ?string
    {
        try {
            $secret   = Services::encrypter()->decrypt((string) base64_decode($hook->secret, true));
            $response = Services::curlrequest([], null, null, false)->request('POST', $hook->url, [
                'timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false, 'body' => $body,
                'headers' => [
                    'Content-Type'         => 'application/json', 'User-Agent' => 'BeamLink-POS', 'X-Beamlink-Event' => $event, 'X-Beamlink-Delivery' => $delivery,
                    'X-Beamlink-Signature' => self::sign($body, $secret, time()),
                ],
            ]);
            $status = $response->getStatusCode();

            return $status >= 200 && $status < 300 ? null : "it answered with HTTP {$status}";
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }
}
