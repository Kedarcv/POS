<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printjob;

/**
 * Who in the print shop did what, and how hard it was.
 *
 * A finished job counts for the person it is assigned to, or whoever accepted
 * it. Its difficulty (1-10) is worth that many points, so ten easy jobs and
 * two hard ones can be compared.
 */
class Print_performance
{
    public const LEVELS = [3 => 'Easy', 6 => 'Medium', 8 => 'Hard', 10 => 'Very hard'];

    public static function level(int $difficulty): string
    {
        foreach (self::LEVELS as $upTo => $label) {
            if ($difficulty <= $upTo) {
                return $label;
            }
        }

        return self::LEVELS[10];
    }

    /**
     * @param string   $from     Y-m-d
     * @param string   $to       Y-m-d
     * @param int|null $workerId one person only
     *
     * @return list<array<string, mixed>> most points first
     */
    public function workers(string $from, string $to, ?int $workerId = null): array
    {
        $workers = [];

        foreach (model(Printjob::class)->getWorkDone($from, $to, $workerId) as $job) {
            $id = (int) $job->worker_id;
            $workers[$id] ??= [
                'id'     => $id, 'name' => trim((string) $job->worker_name) ?: 'Nobody assigned', 'finished' => [], 'open' => [], 'types' => [],
                'points' => 0, 'scored' => 0, 'timed' => 0, 'seconds' => 0, 'due' => 0, 'on_time' => 0,
            ];
            $worker = &$workers[$id];

            if (! in_array($job->status, Printjob::FINISHED_STATUSES, true)) {
                $worker['open'][] = $job;
                unset($worker);

                continue;
            }

            $worker['finished'][]            = $job;
            $worker['types'][$job->job_type] = ($worker['types'][$job->job_type] ?? 0) + 1;
            $done                            = strtotime((string) $job->completed_at);

            if ($job->difficulty !== null) {
                $worker['points'] += (int) $job->difficulty;
                $worker['scored']++;
            }
            if ($job->accepted_at !== null && $done >= strtotime($job->accepted_at)) {
                $worker['seconds'] += $done - strtotime($job->accepted_at);
                $worker['timed']++;
            }
            if ($job->deadline !== null) {
                $worker['due']++;
                $worker['on_time'] += $done <= strtotime($job->deadline) ? 1 : 0;
            }
            unset($worker);
        }

        $total = array_sum(array_column($workers, 'points'));

        foreach ($workers as &$worker) {
            $worker['share']              = $total > 0 ? $worker['points'] / $total * 100 : 0.0;
            $worker['average_difficulty'] = $worker['scored'] > 0 ? $worker['points'] / $worker['scored'] : null;
            $worker['average_seconds']    = $worker['timed'] > 0 ? intdiv($worker['seconds'], $worker['timed']) : null;
            arsort($worker['types']);
        }
        unset($worker);

        usort($workers, static fn (array $a, array $b): int => [$b['points'], count($b['finished']), $a['name']] <=> [$a['points'], count($a['finished']), $b['name']]);

        return $workers;
    }
}
