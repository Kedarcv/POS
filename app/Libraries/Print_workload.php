<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Employee_leave;
use App\Models\Printjob;
use CodeIgniter\Database\BaseConnection;

/**
 * Who in the print shop is free, who is busy, and who should get the next job.
 */
class Print_workload
{
    public const FREE    = 'free';
    public const WAITING = 'waiting';
    public const BUSY    = 'busy';
    public const LEAVE   = 'leave';

    /**
     * Somebody has their hands on the job. The other open steps wait for a person or a customer.
     */
    private const IN_HAND = ['designing', 'printing', 'finishing', 'qc'];

    /**
     * What a job weighs until somebody scores it: the middle of 1 to 10.
     */
    private const UNSCORED = 5;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * Everyone a job can be given to, the best choice first.
     *
     * @return list<array{id: int, name: string, is_printer: bool, state: string, jobs: int, load: int, done_today: int, finished: int, current: list<object>, suggested: bool}>
     */
    public function people(): array
    {
        $onLeave = array_map('intval', model(Employee_leave::class)->getPersonIdsOnLeaveToday());
        $open    = $this->openJobs();
        $done    = $this->finishedToday();
        $people  = [];

        foreach ($this->staff() as $person) {
            $id      = (int) $person->person_id;
            $jobs    = $open[$id] ?? [];
            $current = array_values(array_filter($jobs, static fn (object $job): bool => in_array($job->status, self::IN_HAND, true)));

            $people[] = [
                'id'         => $id,
                'name'       => trim($person->first_name . ' ' . $person->last_name),
                'is_printer' => Shop_features::isPrintOperator(explode(',', $person->permissions)),
                'state'      => match (true) {
                    in_array($id, $onLeave, true) => self::LEAVE,
                    $current !== []               => self::BUSY,
                    $jobs !== []                  => self::WAITING,
                    default                       => self::FREE,
                },
                'jobs'       => count($jobs),
                'load'       => array_sum(array_map(static fn (object $job): int => (int) ($job->difficulty ?? self::UNSCORED), $jobs)),
                'done_today' => (int) ($done[$id]->points ?? 0),
                'finished'   => (int) ($done[$id]->jobs ?? 0),
                'current'    => $current,
                'suggested'  => false,
            ];
        }

        // Least work first; when that is equal, whoever has done least today.
        usort($people, static fn (array $a, array $b): int => [! $a['is_printer'], $a['state'] === self::LEAVE, $a['load'], $a['jobs'], $a['done_today'], $a['name']]
            <=> [! $b['is_printer'], $b['state'] === self::LEAVE, $b['load'], $b['jobs'], $b['done_today'], $b['name']]);

        // Managers can take a job too, but are only suggested where nobody is print staff.
        $printers = array_filter($people, static fn (array $person): bool => $person['is_printer']);

        foreach ($printers === [] ? $people : $printers as $place => $person) {
            if ($person['state'] !== self::LEAVE) {
                $people[$place]['suggested'] = true;
                break;
            }
        }

        return $people;
    }

    public static function describe(array $person): string
    {
        $jobs = $person['jobs'] . ($person['jobs'] === 1 ? ' job' : ' jobs');

        return match ($person['state']) {
            self::FREE    => 'free',
            self::WAITING => "{$jobs} waiting",
            self::BUSY    => "busy, {$jobs}",
            self::LEAVE   => 'on leave today',
        };
    }

    public static function canTakeJobs(int $personId): bool
    {
        return db_connect()->table('employees AS e')
            ->join('grants AS g', 'g.person_id = e.person_id')
            ->where(['e.person_id' => $personId, 'e.deleted' => 0, 'g.permission_id' => 'printjobs'])
            ->countAllResults() > 0;
    }

    /**
     * @return list<object>
     */
    private function staff(): array
    {
        return $this->db->table('employees AS e')
            ->select('e.person_id, p.first_name, p.last_name, GROUP_CONCAT(g.permission_id) AS permissions')
            ->join('people AS p', 'p.person_id = e.person_id')
            ->join('grants AS g', 'g.person_id = e.person_id')
            ->where('e.deleted', 0)
            ->groupBy('e.person_id, p.first_name, p.last_name')
            ->having("SUM(g.permission_id = 'printjobs') > 0", null, false)
            ->get()->getResult();
    }

    /**
     * @return array<int, list<object>> by person
     */
    private function openJobs(): array
    {
        $rows = $this->db->table('print_jobs AS j')
            ->select('j.id, j.job_number, j.status, j.difficulty, COALESCE(NULLIF(j.assigned_to, 0), j.accepted_by) AS worker_id')
            ->join('print_job_links AS l', 'l.print_job_id = j.id', 'left')
            ->whereNotIn('j.status', [...Printjob::FINISHED_STATUSES, 'cancelled'])
            // Jobs made on another computer are somebody else's work.
            ->where('IFNULL(l.is_origin, 0) = 0', null, false)
            ->orderBy('j.id', 'ASC')
            ->get()->getResult();
        $jobs = [];

        foreach ($rows as $row) {
            $jobs[(int) $row->worker_id][] = $row;
        }

        return $jobs;
    }

    /**
     * @return array<int, object> points and number of jobs, by person
     */
    private function finishedToday(): array
    {
        $rows = $this->db->table('print_jobs')
            ->select('COALESCE(NULLIF(assigned_to, 0), accepted_by) AS worker_id, SUM(IFNULL(difficulty, ' . self::UNSCORED . ')) AS points, COUNT(*) AS jobs', false)
            ->whereIn('status', Printjob::FINISHED_STATUSES)
            ->where('completed_at >=', date('Y-m-d 00:00:00'))
            ->groupBy('worker_id')
            ->get()->getResult();

        return array_column($rows, null, 'worker_id');
    }
}
