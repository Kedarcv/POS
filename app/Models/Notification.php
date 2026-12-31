<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\Shop_features;
use CodeIgniter\Model;

class Notification extends Model
{
    /** Somebody was given a job: stays on their screen until they answer it. */
    public const ASSIGNED = 'job_assigned';

    /** News about print jobs: for the people who only work in the print shop. The till has its own counters. */
    public const PRINT_SHOP = ['job_new', 'job_status'];

    protected $table            = 'notifications';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'object';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'person_id', 'title', 'message', 'type', 'link', 'is_read', 'created_at',
    ];

    public function createNotification(int $personId, string $title, string $message = '', string $type = 'system', ?string $link = null): int|false
    {
        if (in_array($type, self::PRINT_SHOP, true) && ! $this->isPrintOperator($personId)) {
            return false;
        }

        return $this->insert([
            'person_id'  => $personId,
            'title'      => $title,
            'message'    => $message,
            'type'       => $type,
            'link'       => $link === null || $link === '' ? null : '/' . ltrim($link, '/'),
            'is_read'    => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function isPrintOperator(int $personId): bool
    {
        $grants = $this->db->table('grants')->select('permission_id')->where('person_id', $personId)->get()->getResultArray();

        return Shop_features::isPrintOperator(array_column($grants, 'permission_id'));
    }

    public function getUnread(int $personId, int $limit = 20): array
    {
        return $this->where('person_id', $personId)
            ->where('is_read', 0)
            ->orderBy('created_at', 'DESC')
            ->findAll($limit);
    }

    public function getLatestId(int $personId): int
    {
        return (int) ($this->builder()->selectMax('id')->where('person_id', $personId)->get()->getRow()->id ?? 0);
    }

    public function getUnreadCount(int $personId): int
    {
        return $this->where('person_id', $personId)
            ->where('is_read', 0)
            ->countAllResults();
    }

    public function markRead(int $id, int $personId): bool
    {
        return $this->where(['id' => $id, 'person_id' => $personId])->set(['is_read' => 1])->update();
    }

    /**
     * The job alert this person still has to answer, oldest first.
     */
    public function getUnanswered(int $personId): ?object
    {
        return $this->db->table($this->table . ' AS n')
            ->select('n.id, n.title, n.message, n.link, n.created_at, j.id AS job_id, (j.accepted_at IS NULL) AS can_accept')
            ->join($this->db->prefixTable('print_jobs') . ' AS j', "j.id = SUBSTRING_INDEX(n.link, '/', -1)", 'inner', false)
            ->where(['n.person_id' => $personId, 'n.is_read' => 0, 'n.type' => self::ASSIGNED])
            ->orderBy('n.id', 'ASC')
            ->get(1)->getRow();
    }

    /**
     * Nobody needs to answer this job alert any more.
     */
    public function settle(string $link, ?int $personId = null): void
    {
        $builder = $this->builder()->where(['link' => $link, 'type' => self::ASSIGNED, 'is_read' => 0]);
        if ($personId !== null) {
            $builder->where('person_id', $personId);
        }
        $builder->update(['is_read' => 1]);
    }

    public function markAllRead(int $personId): bool
    {
        return $this->where('person_id', $personId)
            ->where('is_read', 0)
            ->set(['is_read' => 1])
            ->update();
    }

    public function getRecentSince(int $personId, string $since, int $limit = 20): array
    {
        $sinceDate = date('Y-m-d H:i:s', strtotime($since));

        return $this->where('person_id', $personId)
            ->where('created_at >', $sinceDate)
            ->orderBy('created_at', 'DESC')
            ->findAll($limit);
    }

    public function broadcastToAll(string $title, string $message = '', string $type = 'system', ?string $link = null): int
    {
        $db = db_connect();
        $employees = $db->table('employees')->where('deleted', 0)->get()->getResult();
        $count = 0;
        foreach ($employees as $emp) {
            $result = $this->createNotification((int) $emp->person_id, $title, $message, $type, $link);
            if ($result !== false) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Tell every active employee who can use a module, except the one who
     * caused the notification.
     */
    public function broadcastToGrant(string $permission, string $title, string $message, string $type, ?string $link, ?int $exceptPersonId = null): int
    {
        $people = $this->db->table('grants AS g')
            ->select('g.person_id')
            ->join('employees AS e', 'e.person_id = g.person_id')
            ->where('g.permission_id', $permission)
            ->where('e.deleted', 0)
            ->get()->getResult();
        $count = 0;

        foreach ($people as $person) {
            if ((int) $person->person_id !== $exceptPersonId
                && $this->createNotification((int) $person->person_id, $title, $message, $type, $link) !== false) {
                $count++;
            }
        }

        return $count;
    }

    public function broadcastToPerson(int $personId, string $title, string $message = '', string $type = 'system', ?string $link = null): int|false
    {
        return $this->createNotification($personId, $title, $message, $type, $link);
    }
}
