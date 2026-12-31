<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Models\Branch;
use App\Models\Notification;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * The server's door. A new computer makes its own key and shows it here. It
 * gets in when someone approves it, or at once while the door is open.
 *
 * Knowing the address is never enough: anyone on the internet can find that.
 */
class Devices
{
    public const WAITING      = 'waiting';
    public const JOINED       = 'joined';
    public const REFUSED      = 'refused';
    private const MAX_WAITING = 50;
    private const KEEP_DAYS   = 7;
    private const OPEN_HOURS  = [1, 8];

    private Sync_settings $settings;

    public function __construct(private readonly BaseConnection $db)
    {
        $this->settings = new Sync_settings($db);
    }

    /**
     * The same four characters are shown at both ends, so the person who
     * approves can see that it is their computer.
     */
    public static function checkCode(string $keyHash): string
    {
        return strtoupper(substr(hash('sha256', 'check:' . $keyHash), 0, 4));
    }

    /**
     * A computer asks to come in, or asks again whether it may.
     */
    public function ask(string $keyHash, string $installId, string $name, string $wantedCode, string $version, string $ip): string
    {
        $branch = model(Branch::class)->where('api_key_hash', $keyHash)->where('is_self', 0)->first();
        if ($branch !== null) {
            return $branch->status === 'active' ? self::JOINED : self::REFUSED;
        }

        $now   = date('Y-m-d H:i:s');
        $known = $this->db->table('sync_devices')->where('key_hash', $keyHash)->get()->getRow();
        if ($known === null) {
            $this->cleanUp();
            // The same computer starting over replaces its earlier question.
            $this->db->table('sync_devices')->where(['install_id' => $installId, 'status' => self::WAITING])->delete();
            if ($this->db->table('sync_devices')->where('status', self::WAITING)->countAllResults() >= self::MAX_WAITING) {
                throw new DomainException('Too many computers are waiting for approval. Approve or refuse some of them first.');
            }
            $name = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $name) ?? '');
            $this->db->table('sync_devices')->ignore(true)->insert([
                'key_hash'    => $keyHash, 'install_id' => $installId, 'name' => mb_substr($name === '' ? 'New computer' : $name, 0, 120),
                'wanted_code' => preg_match('/^[A-Z0-9]{2,8}$/', $wantedCode) === 1 ? $wantedCode : '', 'app_version' => mb_substr($version, 0, 30),
                'ip_address'  => $ip, 'created_at' => $now, 'last_seen_at' => $now,
            ]);
            $known = $this->db->table('sync_devices')->where('key_hash', $keyHash)->get()->getRow();
            if (! $this->mayWalkIn($known)) {
                model(Notification::class)->broadcastToGrant('branches', 'A computer wants to connect', "{$known->name}, check code " . self::checkCode($keyHash) . '. Approve it under Branches.', 'system', '/branches');
            }
        } elseif ($known->status === self::REFUSED) {
            return self::REFUSED;
        } else {
            $this->db->table('sync_devices')->where('id', $known->id)->update(['last_seen_at' => $now, 'ip_address' => $ip]);
        }

        if ($this->mayWalkIn($known)) {
            $branch = $this->approve((int) $known->id, ['name' => $known->name, 'code' => $this->freeCode()]);
            model(Notification::class)->broadcastToGrant('branches', 'A computer has connected', "{$branch->name} joined by itself as {$branch->code}. If it is not yours, close it under Branches.", 'system', '/branches/view/' . $branch->id);

            return self::JOINED;
        }

        return self::WAITING;
    }

    /**
     * @return list<object>
     */
    public function waiting(): array
    {
        $rows = $this->db->table('sync_devices')->where('status', self::WAITING)->orderBy('id', 'ASC')->get()->getResult();

        foreach ($rows as $row) {
            $row->check  = self::checkCode($row->key_hash);
            $row->branch = (int) ($this->ownBranch($row)->id ?? 0);
        }

        return $rows;
    }

    /**
     * Branches a waiting computer can take the place of: added here before
     * their computer was installed, or the very same install asking again.
     *
     * @return list<object>
     */
    public function placesFor(object $device): array
    {
        return array_values(array_filter(model(Branch::class)->getAllOrdered(), fn (object $b): bool => $this->mayTakePlace($device, $b)));
    }

    /**
     * Let a computer in, as a new branch or in the place of one that is ready for it.
     *
     * @param array<string, string> $data name, code, shop_code and print_code of a new branch
     */
    public function approve(int $id, array $data, int $branchId = 0): object
    {
        $branches = model(Branch::class);
        $device   = $this->db->table('sync_devices')->where(['id' => $id, 'status' => self::WAITING])->get()->getRow();
        if ($device === null) {
            throw new DomainException('That computer is no longer waiting.');
        }
        $place = $branchId > 0 ? $branches->find($branchId) : null;
        if ($branchId > 0 && ($place === null || ! $this->mayTakePlace($device, $place))) {
            throw new DomainException('Another computer already works as that branch. Choose a new one.');
        }

        $this->db->transStart();
        // Two people pressing Approve together must not make two branches.
        $this->db->table('sync_devices')->where(['id' => $id, 'status' => self::WAITING])->delete();
        if ($this->db->affectedRows() !== 1) {
            $this->db->transComplete();

            throw new DomainException('That computer is no longer waiting.');
        }
        $access = ['api_key_hash' => $device->key_hash, 'api_key_issued_at' => date('Y-m-d H:i:s'), 'install_id' => $device->install_id];
        if ($place === null) {
            $branchId = (int) $branches->insert($data + ['status' => 'active'] + $access);
        } else {
            $branches->update($branchId, $access + ($place->install_id === $device->install_id ? [] : ['last_batch' => 0]));
        }
        $this->db->transComplete();
        if (! $this->db->transStatus() || $branchId === 0) {
            throw new DomainException('The computer could not be added. Try again.');
        }

        return $branches->find($branchId);
    }

    public function refuse(int $id): void
    {
        $this->db->table('sync_devices')->where(['id' => $id, 'status' => self::WAITING])->update(['status' => self::REFUSED]);
    }

    /**
     * Let new computers walk in for a while, for the day they are installed.
     */
    public function openDoor(int $hours): void
    {
        $this->settings->set(['sync_door_open_until' => in_array($hours, self::OPEN_HOURS, true) ? time() + $hours * HOUR : 0]);
    }

    public function openUntil(): int
    {
        $until = (int) $this->settings->get('sync_door_open_until', '0');

        return $until > time() ? $until : 0;
    }

    public function freeCode(): string
    {
        $taken = array_column(model(Branch::class)->findAll(), 'code');

        for ($i = 1; in_array('PC' . $i, $taken, true); $i++) {
        }

        return 'PC' . $i;
    }

    /**
     * Only computers that are new to the business. One that was connected
     * before has a code and sales of its own, so a person decides who it is.
     */
    private function mayWalkIn(object $device): bool
    {
        return $this->openUntil() > 0 && $device->wanted_code === '' && $this->ownBranch($device) === null;
    }

    private function ownBranch(object $device): ?object
    {
        $branches = model(Branch::class);

        return $branches->where('install_id', $device->install_id)->first() ?? ($device->wanted_code === '' ? null : $branches->findByCode($device->wanted_code));
    }

    private function mayTakePlace(object $device, object $branch): bool
    {
        if ($branch->is_self || $branch->status !== 'active') {
            return false;
        }

        return $branch->install_id === $device->install_id || ($branch->install_id === null && $branch->joined_at === null);
    }

    private function cleanUp(): void
    {
        $this->db->table('sync_devices')->where('last_seen_at <', date('Y-m-d H:i:s', strtotime('-' . self::KEEP_DAYS . ' days')))->delete();
    }
}
