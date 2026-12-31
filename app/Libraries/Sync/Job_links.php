<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Libraries\Print_shop;
use App\Models\Branch;
use App\Models\Notification;
use App\Models\Print_process;
use App\Models\Printjob;
use App\Models\Printjobfile;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * A print job taken on one computer and made on another.
 *
 * Both keep a copy and send the whole job whenever they change it. Each side
 * counts its own changes and says how many of the other's it has seen, so it
 * is always clear who is ahead. When both changed it at once: the work itself
 * (status, who) goes by the print shop, the order (what, how many, how hard,
 * price) by the till, and a job the till closed stays closed.
 */
class Job_links
{
    private const ORDER = ['job_type', 'quantity', 'width_mm', 'height_mm', 'material', 'finish', 'colors', 'machine', 'design_file_url', 'unit_cost', 'total_cost', 'notes',
        'deadline', 'priority', 'client_phone', 'ticket_ref', 'coverage_pct', 'sheets', 'area_m2',
        'price_source', 'price_note', 'paid_amount', 'design_answers', 'design_answer', 'design_fee', 'print_method', 'difficulty'];
    private const WORK   = ['status', 'accepted_at', 'completed_at', 'proof_url', 'proof_approved', 'design_asks', 'design_note'];
    private const NUMBER = ['quantity', 'width_mm', 'height_mm', 'unit_cost', 'total_cost', 'coverage_pct', 'sheets', 'area_m2', 'difficulty', 'proof_approved',
        'paid_amount', 'design_asks', 'design_answers', 'design_fee'];
    private const TIME   = ['deadline', 'accepted_at', 'completed_at'];
    private const LENGTH = ['notes' => 20000, 'design_file_url' => 500, 'proof_url' => 500, 'material' => 100, 'machine' => 100, 'client_phone' => 40,
        'price_source' => 10, 'price_note' => 255, 'design_note' => 500, 'design_answer' => 10, 'print_method' => 60];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function find(int $jobId): ?object
    {
        return $this->db->table('print_job_links')->where('print_job_id', $jobId)->get()->getRow();
    }

    /**
     * Send a new job to the computer that does the printing, if that is another one.
     */
    public function link(int $jobId): ?object
    {
        $peer = $this->printer();
        if ($peer === null) {
            return null;
        }
        $this->db->table('print_job_links')->ignore(true)->insert([
            'print_job_id' => $jobId, 'uuid' => Sync_settings::uuid(), 'peer_code' => $peer->code, 'is_origin' => 1, 'local_rev' => 1, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('print_job_files')->where(['print_job_id' => $jobId, 'uuid' => null])->update(['sync_state' => 'send']);

        return $this->find($jobId);
    }

    /**
     * The other computer that does the printing, or null when jobs are printed here.
     */
    public function printer(): ?object
    {
        $self = model(Branch::class)->getSelf();
        $code = (string) ($self->print_code ?? '');
        if ($self === null || $code === '' || $code === $self->code || (new Sync_settings($this->db))->role() === Sync_settings::OFF) {
            return null;
        }
        $peer = model(Branch::class)->findByCode($code);

        return $peer === null || $peer->status !== 'active' ? null : $peer;
    }

    /**
     * The job changed on this computer.
     */
    public function touch(int $jobId): void
    {
        $this->db->table('print_job_links')->where('print_job_id', $jobId)->set('local_rev', 'local_rev + 1', false)->update();
    }

    public function fileRemoved(int $jobId, ?string $uuid): void
    {
        $link = $this->find($jobId);
        if ($link !== null && $uuid !== null) {
            $removed = [...(json_decode((string) $link->removed_files, true) ?: []), $uuid];
            $this->db->table('print_job_links')->where('print_job_id', $jobId)->update(['removed_files' => json_encode($removed)]);
        }
    }

    public function pendingCount(): int
    {
        return $this->db->table('print_job_links')->where('(local_rev > sent_rev OR seen_rev > told_rev)', null, false)->countAllResults();
    }

    /**
     * Put every job the other side does not know the latest of in the outbox.
     */
    public function queue(): void
    {
        $mailbox = new Mailbox($this->db);

        foreach ($this->db->table('print_job_links')->where('(local_rev > sent_rev OR seen_rev > told_rev)', null, false)->orderBy('print_job_id', 'ASC')->limit(50)->get()->getResult() as $link) {
            // An earlier version has not left yet; the newest follows once it has.
            if ($mailbox->isWaiting('job ' . $link->print_job_id)) {
                continue;
            }
            $job = model(Printjob::class)->find((int) $link->print_job_id);
            if ($job === null) {
                $this->db->table('print_job_links')->where('print_job_id', $link->print_job_id)->delete();

                continue;
            }
            $this->db->transException(true)->transStart();
            $mailbox->send($link->peer_code, 'job', $this->export($job, $link), 'job ' . $link->print_job_id);
            $this->db->table('print_job_links')->where('print_job_id', $link->print_job_id)->update(['sent_rev' => $link->local_rev, 'told_rev' => $link->seen_rev]);
            $this->db->transComplete();
        }
    }

    /**
     * @param callable(callable): void $later
     */
    public function receive(string $from, array $message, callable $later): void
    {
        $uuid = (string) ($message['uuid'] ?? '');
        if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1) {
            throw new DomainException('A print job arrived without its identity.');
        }
        $link = $this->db->query('SELECT * FROM ' . $this->db->prefixTable('print_job_links') . ' WHERE uuid = ? FOR UPDATE', [$uuid])->getRow();
        if ($link === null) {
            $this->create($from, $uuid, $message);

            return;
        }
        if ($link->peer_code !== $from) {
            throw new DomainException("{$from} sent changes to a print job it has no part in.");
        }

        $changes = ['acked_rev' => max((int) $link->acked_rev, (int) ($message['seen'] ?? 0))];
        if ((int) ($message['rev'] ?? 0) > (int) $link->seen_rev) {
            $changes['seen_rev'] = (int) $message['rev'];
            $this->merge($link, $message, (int) ($message['seen'] ?? 0) >= (int) $link->local_rev, $later);
        }
        $this->db->table('print_job_links')->where('print_job_id', $link->print_job_id)->update($changes + $this->names($message, (bool) $link->is_origin));
    }

    private function create(string $from, string $uuid, array $message): void
    {
        if (empty($message['is_origin'])) {
            throw new DomainException('Changes arrived for a print job that is not on this computer.');
        }
        $values = $this->clean((array) ($message['order'] ?? []), self::ORDER) + $this->clean((array) ($message['work'] ?? []), self::WORK);
        $values += ['job_number' => mb_substr((string) ($message['job_number'] ?? ''), 0, 50), 'source' => mb_substr((string) ($message['source'] ?? 'pos'), 0, 50)];
        $id = (int) model(Printjob::class)->insert($values + $this->localIds($message), true);
        $this->db->table('print_job_links')->insert([
            'print_job_id' => $id, 'uuid' => $uuid, 'peer_code' => $from, 'is_origin' => 0, 'seen_rev' => (int) ($message['rev'] ?? 1), 'created_at' => date('Y-m-d H:i:s'),
        ] + $this->names($message, false));
        $job = model(Printjob::class)->find($id);
        $this->takeEvents($job, $message);
        $this->takeFiles($job, $message);

        if ($job->status === 'pending') {
            $sender = trim((string) ($message['names']['sent_by'] ?? ''));
            $title  = ($job->priority === 'urgent' ? 'URGENT print job: ' : 'New print job: ') . $job->job_number;
            model(Notification::class)->broadcastToGrant('printjobs', $title, (new Print_shop())->describe($job) . ' — sent from ' . $this->nameOf($from) . ($sender === '' ? '' : ' by ' . $sender), 'job_new', '/printjobs/view/' . $id);
        }
    }

    private function merge(object $link, array $message, bool $peerIsAhead, callable $later): void
    {
        $job     = model(Printjob::class)->find((int) $link->print_job_id) ?? throw new DomainException('The print job was removed from this computer.');
        $order   = $this->clean((array) ($message['order'] ?? []), self::ORDER);
        $work    = $this->clean((array) ($message['work'] ?? []), self::WORK);
        $isTill  = (bool) $link->is_origin;
        $changes = [];

        if ($peerIsAhead) {
            $changes = $order + $work;
        } elseif ($isTill) {
            $changes = in_array($job->status, Printjob::CLOSED_STATUSES, true) ? array_diff_key($work, ['status' => 1]) : $work;
        } else {
            $changes = $order + (in_array($work['status'] ?? '', Printjob::CLOSED_STATUSES, true) ? ['status' => $work['status']] : []);
        }
        if ($order !== [] && ($peerIsAhead || ! $isTill)) {
            $changes += $this->localIds($message);
        }
        if ($changes !== []) {
            model(Printjob::class)->update((int) $job->id, $changes);
        }
        $this->takeEvents($job, $message);
        $this->takeFiles($job, $message);

        $new = $changes['status'] ?? $job->status;
        if ($new !== $job->status || ($job->accepted_at === null && ! empty($changes['accepted_at']))) {
            (new Print_shop())->changedElsewhere((int) $job->id, $job, $this->nameOf($link->peer_code), $isTill, $later);
        }
    }

    private function export(object $job, object $link): array
    {
        $isTill = (bool) $link->is_origin;
        $names  = $this->db->query(
            "SELECT CONCAT(c.first_name, ' ', c.last_name) AS customer, CONCAT(s.first_name, ' ', s.last_name) AS sent_by, CONCAT(a.first_name, ' ', a.last_name) AS accepted_by, CONCAT(w.first_name, ' ', w.last_name) AS assigned_to
             FROM {$this->db->prefixTable('print_jobs')} j LEFT JOIN {$this->db->prefixTable('people')} c ON c.person_id = j.customer_id LEFT JOIN {$this->db->prefixTable('people')} s ON s.person_id = j.sent_by
             LEFT JOIN {$this->db->prefixTable('people')} a ON a.person_id = j.accepted_by LEFT JOIN {$this->db->prefixTable('people')} w ON w.person_id = j.assigned_to WHERE j.id = ?",
            [$job->id],
        )->getRowArray();
        $row    = (array) $job;
        $events = [];
        $files  = [];

        foreach ($this->db->table('print_job_events AS e')->select("e.*, CONCAT(p.first_name, ' ', p.last_name) AS local_name")->join('people AS p', 'p.person_id = e.person_id', 'left')->where('e.print_job_id', $job->id)->orderBy('e.id', 'ASC')->get()->getResult() as $e) {
            if ($e->uuid !== null) {
                $events[] = ['uuid' => $e->uuid, 'event' => $e->event, 'from' => $e->from_status, 'to' => $e->to_status, 'note' => $e->note, 'person' => trim((string) ($e->person_name ?? $e->local_name)), 'at' => $e->created_at];
            }
        }

        foreach (model(Printjobfile::class)->getForJob((int) $job->id) as $file) {
            $file = $this->identifyFile($file);
            if ($file !== null) {
                $files[] = ['uuid' => $file->uuid, 'name' => $file->file_name, 'type' => $file->file_type, 'kind' => $file->kind, 'size' => (int) $file->file_size, 'sha256' => $file->sha256, 'at' => $file->created_at];
            }
        }

        return [
            'uuid'       => $link->uuid, 'is_origin' => $isTill, 'rev' => (int) $link->local_rev, 'seen' => (int) $link->seen_rev,
            'job_number' => $job->job_number, 'source' => $job->source, 'names' => array_map(static fn (?string $n): string => trim((string) $n), $names),
            'order'      => array_intersect_key($row, array_flip(self::ORDER)), 'work' => array_intersect_key($row, array_flip(self::WORK)),
            'process'    => $job->process_id ? (string) (model(Print_process::class)->find((int) $job->process_id)->name ?? '') : '',
            'substrate'  => $job->material_id ? (string) ($this->db->table('print_materials')->where('id', $job->material_id)->get()->getRow()->name ?? '') : '',
            'events'     => $events, 'files' => $files, 'removed' => json_decode((string) $link->removed_files, true) ?: [],
        ];
    }

    /**
     * Give a file added here an identity both computers use for it.
     */
    private function identifyFile(object $file): ?object
    {
        if ($file->uuid !== null) {
            return $file;
        }
        $path = PUBLIC_DATA . $file->file_path;
        if ($file->file_path === '' || ! is_file($path)) {
            return null;
        }
        $file->uuid   = Sync_settings::uuid();
        $file->sha256 = hash_file('sha256', $path);
        $this->db->table('print_job_files')->where('id', $file->id)->update(['uuid' => $file->uuid, 'sha256' => $file->sha256, 'file_size' => filesize($path), 'sync_state' => 'send']);
        $file->file_size = filesize($path);

        return $file;
    }

    /**
     * Keep only values this version knows, whatever the other computer sent.
     *
     * @param list<string> $columns
     */
    private function clean(array $data, array $columns): array
    {
        $row = [];

        foreach (array_intersect($columns, array_keys($data)) as $column) {
            $value = is_scalar($data[$column]) ? $data[$column] : null;

            $row[$column] = match (true) {
                in_array($column, self::NUMBER, true) => is_numeric($value) ? $value : null,
                in_array($column, self::TIME, true)   => ($time = strtotime((string) $value)) === false ? null : date('Y-m-d H:i:s', $time),
                default                               => $value === null ? null : mb_substr((string) $value, 0, self::LENGTH[$column] ?? 50),
            };
        }
        $oneOf = static function (string $column, array $allowed, ?string $default) use (&$row): void {
            if (array_key_exists($column, $row) && ! in_array($row[$column], $allowed, true)) {
                $row[$column] = $default;
            }
        };
        $oneOf('job_type', Printjob::JOB_TYPES, 'other');
        $oneOf('priority', Print_shop::PRIORITIES, 'normal');
        $oneOf('finish', Printjob::FINISHES, 'none');
        $oneOf('colors', Printjob::COLOR_MODES, 'full_color');
        $oneOf('status', Printjob::STATUSES, 'pending');

        foreach (['design_file_url', 'proof_url'] as $column) {
            if (isset($row[$column]) && preg_match('#^https?://#i', $row[$column]) !== 1) {
                $row[$column] = null;
            }
        }

        foreach (['quantity' => 1, 'unit_cost' => 0, 'total_cost' => 0, 'proof_approved' => 0, 'paid_amount' => 0, 'design_asks' => 0, 'design_answers' => 0, 'design_fee' => 0, 'price_source' => ''] as $column => $default) {
            if (array_key_exists($column, $row)) {
                $row[$column] ??= $default;
            }
        }
        if (isset($row['difficulty'])) {
            $row['difficulty'] = max(1, min(Print_shop::HARDEST, (int) $row['difficulty']));
        }

        return $row;
    }

    /**
     * Print processes and materials have their own numbers on each computer; match them by name.
     */
    private function localIds(array $message): array
    {
        $ids = [];

        foreach (['process_id' => ['process', 'print_processes'], 'material_id' => ['substrate', 'print_materials']] as $column => [$key, $table]) {
            $name = trim((string) ($message[$key] ?? ''));
            $row  = $name === '' ? null : $this->db->table($table)->select('id')->where('name', $name)->limit(1)->get()->getRow();
            if ($row !== null) {
                $ids[$column] = (int) $row->id;
            }
        }

        return $ids;
    }

    private function names(array $message, bool $isTill): array
    {
        $names = (array) ($message['names'] ?? []);
        $text  = static fn (string $key): string => mb_substr(trim((string) ($names[$key] ?? '')), 0, 150);

        return $isTill ? ['accepted_by_name' => $text('accepted_by'), 'assigned_name' => $text('assigned_to')] : ['customer_name' => $text('customer'), 'sent_by_name' => $text('sent_by')];
    }

    private function takeEvents(object $job, array $message): void
    {
        $known = array_column($this->db->table('print_job_events')->select('uuid')->where('print_job_id', $job->id)->where('uuid IS NOT NULL')->get()->getResultArray(), 'uuid');

        foreach (array_slice((array) ($message['events'] ?? []), 0, 500) as $e) {
            $uuid = (string) ($e['uuid'] ?? '');
            if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1 || in_array($uuid, $known, true)) {
                continue;
            }
            $text = static fn (string $key, int $length): ?string => isset($e[$key]) && is_scalar($e[$key]) ? mb_substr((string) $e[$key], 0, $length) : null;
            $time = strtotime((string) ($e['at'] ?? ''));
            $this->db->table('print_job_events')->insert([
                'print_job_id' => $job->id, 'job_number' => $job->job_number, 'uuid' => $uuid, 'event' => (string) $text('event', 30), 'from_status' => $text('from', 50), 'to_status' => $text('to', 50),
                'note'         => $text('note', 500), 'person_name' => (string) $text('person', 120), 'created_at' => date('Y-m-d H:i:s', $time === false ? time() : $time),
            ]);
        }
    }

    private function takeFiles(object $job, array $message): void
    {
        $link    = $this->find((int) $job->id);
        $removed = json_decode((string) $link?->removed_files, true) ?: [];

        foreach (array_slice((array) ($message['files'] ?? []), 0, 100) as $file) {
            $uuid = (string) ($file['uuid'] ?? '');
            $type = strtolower((string) ($file['type'] ?? ''));
            if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1 || preg_match('/^[0-9a-f]{64}$/', (string) ($file['sha256'] ?? '')) !== 1 || in_array($uuid, $removed, true)
                                                             || ! in_array($type, [...Printjobfile::IMAGE_TYPES, ...Printjobfile::DOC_TYPES], true) || $this->db->table('print_job_files')->where('uuid', $uuid)->countAllResults() > 0) {
                continue;
            }
            $this->db->table('print_job_files')->insert([
                'print_job_id' => $job->id, 'uuid' => $uuid, 'sha256' => $file['sha256'], 'file_name' => mb_substr((string) ($file['name'] ?? 'file'), 0, 255), 'file_path' => '',
                'kind'         => ($file['kind'] ?? '') === Printjobfile::READY ? Printjobfile::READY : Printjobfile::RAW,
                'file_type'    => $type, 'file_size' => max(0, (int) ($file['size'] ?? 0)), 'sync_state' => 'wait', 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        foreach ((array) ($message['removed'] ?? []) as $uuid) {
            $file = is_string($uuid) ? $this->db->table('print_job_files')->where(['uuid' => $uuid, 'print_job_id' => $job->id])->get()->getRow() : null;
            if ($file !== null) {
                $this->db->table('print_job_files')->where('id', $file->id)->delete();
                if ($file->file_path !== '' && is_file(PUBLIC_DATA . $file->file_path)) {
                    unlink(PUBLIC_DATA . $file->file_path);
                }
            }
        }
    }

    private function nameOf(string $code): string
    {
        return (string) (model(Branch::class)->findByCode($code)->name ?? $code);
    }
}
