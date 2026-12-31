<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;

/**
 * The server's post office. A message waits here until the computer it is for
 * says it has applied it, so a line that drops never loses or repeats one.
 */
class Relay
{
    public const TOPICS       = ['job', 'job.pay', 'stock.request', 'stock.copy'];
    private const PAGE        = 50;
    private const PAGE_BYTES  = 2_000_000;
    private const KEEP_DAYS   = 30;
    private const FORGET_DAYS = 120;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Take in messages a computer wants passed on.
     *
     * @return list<string> ids it no longer has to send
     */
    public function accept(object $from, array $messages): array
    {
        $done = [];

        foreach (array_slice($messages, 0, 200) as $message) {
            $uuid = is_array($message) ? (string) ($message['uuid'] ?? '') : '';
            if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1) {
                continue;
            }
            $to    = model(Branch::class)->findByCode((string) ($message['to'] ?? ''));
            $topic = (string) ($message['topic'] ?? '');
            if ($to === null || $to->status !== 'active' || $to->id === $from->id || ! in_array($topic, self::TOPICS, true) || ! is_array($message['payload'] ?? null)
                             || (str_starts_with($topic, 'stock.') && self::shopOf($to) !== self::shopOf($from))) {
                log_message('error', "[Sync server] {$from->code} sent a message that cannot be delivered: {$topic} to " . mb_substr((string) ($message['to'] ?? ''), 0, 12));
            } else {
                $this->push($uuid, $from->code, [(int) $to->id], $topic, $message['payload']);
            }
            $done[] = $uuid;
        }

        return $done;
    }

    /**
     * @param list<int> $branchIds who has to get it
     */
    public function push(string $uuid, string $fromCode, array $branchIds, string $topic, array $payload): void
    {
        if ($branchIds === []) {
            return;
        }
        $this->db->transException(true)->transStart();
        $this->db->table('sync_messages')->ignore(true)->insert([
            'uuid'    => $uuid, 'from_code' => $fromCode, 'topic' => $topic,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        // Nothing added: this is a repeat of one we already have.
        if ($this->db->affectedRows() === 1) {
            $id = $this->db->insertID();

            foreach ($branchIds as $branchId) {
                $this->db->table('sync_deliveries')->insert(['branch_id' => $branchId, 'message_id' => $id]);
            }
        }
        $this->db->transComplete();
    }

    /**
     * @param list<string> $uuids messages this computer has applied
     */
    public function confirm(int $branchId, array $uuids): void
    {
        $uuids = array_values(array_filter(array_slice($uuids, 0, 1000), is_string(...)));
        if ($uuids === []) {
            return;
        }
        $this->db->query(
            'UPDATE ' . $this->db->prefixTable('sync_deliveries') . ' d JOIN ' . $this->db->prefixTable('sync_messages') . ' m ON m.id = d.message_id
             SET d.delivered_at = ? WHERE d.branch_id = ? AND d.delivered_at IS NULL AND m.uuid IN ?',
            [date('Y-m-d H:i:s'), $branchId, $uuids],
        );
    }

    /**
     * The oldest messages still waiting for this computer.
     *
     * @return list<array{uuid:string,from:string,topic:string,payload:array}>
     */
    public function waiting(int $branchId): array
    {
        $rows = $this->db->table('sync_deliveries AS d')->select('m.uuid, m.from_code, m.topic, m.payload')
            ->join('sync_messages AS m', 'm.id = d.message_id')->where(['d.branch_id' => $branchId, 'd.delivered_at' => null])
            ->orderBy('m.id', 'ASC')->limit(self::PAGE)->get()->getResult();
        $page  = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $bytes += strlen($row->payload);
            if ($page !== [] && $bytes > self::PAGE_BYTES) {
                break;
            }
            $page[] = ['uuid' => $row->uuid, 'from' => $row->from_code, 'topic' => $row->topic, 'payload' => json_decode($row->payload, true) ?: []];
        }

        return $page;
    }

    /**
     * @return array<int, int> branch id => messages it has not collected yet
     */
    public function waitingCounts(): array
    {
        $rows = $this->db->table('sync_deliveries')->select('branch_id, COUNT(*) AS total')->where('delivered_at', null)->groupBy('branch_id')->get()->getResult();

        return array_map(intval(...), array_column($rows, 'total', 'branch_id'));
    }

    /**
     * Pass a stock movement to the other computers of the same shop.
     */
    public function stockMoved(object $from, int $movementId, array $move): void
    {
        $ids = array_map(static fn (object $b): int => (int) $b->id, self::siblings($from, model(Branch::class)->getAllOrdered()));
        // The id follows from the movement, so it can only ever be passed on once.
        $hash = md5("move:{$from->install_id}:{$from->code}:{$movementId}");
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hash, 4));
        $this->push($uuid, $from->code, $ids, 'stock.move', $move);
    }

    public function cleanUp(): void
    {
        $messages   = $this->db->prefixTable('sync_messages');
        $deliveries = $this->db->prefixTable('sync_deliveries');
        $this->db->query("DELETE m, d FROM {$messages} m JOIN {$deliveries} d ON d.message_id = m.id WHERE m.created_at < ?", [date('Y-m-d H:i:s', strtotime('-' . self::FORGET_DAYS . ' days'))]);
        $this->db->query(
            "DELETE m, d FROM {$messages} m JOIN {$deliveries} d ON d.message_id = m.id
             WHERE m.created_at < ? AND NOT EXISTS (SELECT 1 FROM (SELECT message_id FROM {$deliveries} WHERE delivered_at IS NULL) w WHERE w.message_id = m.id)",
            [date('Y-m-d H:i:s', strtotime('-' . self::KEEP_DAYS . ' days'))],
        );
    }

    /**
     * The main computer of the shop this one stands in.
     */
    public static function shopOf(object $branch): string
    {
        return (string) $branch->shop_code !== '' ? $branch->shop_code : $branch->code;
    }

    /**
     * @param list<object> $branches
     *
     * @return list<object> the other open computers in the same shop
     */
    public static function siblings(object $branch, array $branches): array
    {
        return array_values(array_filter($branches, static fn (object $b): bool => $b->status === 'active' && $b->code !== $branch->code && self::shopOf($b) === self::shopOf($branch)));
    }
}
