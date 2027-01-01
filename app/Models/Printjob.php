<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\BeamlinkSync;
use App\Libraries\Sync\Job_links;
use CodeIgniter\Model;
use DomainException;

class Printjob extends Model
{
    public const STATUSES = [
        'pending', 'designing', 'proof_sent', 'approved',
        'printing', 'finishing', 'qc', 'ready', 'collected', 'cancelled',
    ];

    /** Jobs nobody has to work on any more. */
    public const CLOSED_STATUSES = ['collected', 'cancelled'];

    /** The print shop's part is done. */
    public const FINISHED_STATUSES = ['ready', 'collected'];
    /** The types of printing on the price list, in its order. */
    public const OFFERED_TYPES = ['large_format', 'dtf', 'clothing', 'xerox', 'sublimation', 'uv_flatbed', 'plotter', 'laminating', 'other'];

    /** Everything a job can be, older ones included. */
    public const JOB_TYPES = [...self::OFFERED_TYPES, 'banner', 'brochure', 'business_card', 'branded_merch', 'sticker', 'poster', 'flyer', 'booklet'];
    public const FINISHES    = ['none', 'matte', 'gloss', 'satin', 'laminate'];
    public const COLOR_MODES = ['full_color', 'bw', 'spot_color'];
    public const MACHINES    = [
        'large_format_printer' => 'Large Format Printer',
        'digital_press'        => 'Digital Press',
        'offset_press'         => 'Offset Press',
        'laser_cutter'         => 'Laser Cutter',
        'vinyl_cutter'         => 'Vinyl Cutter',
        'sublimation_printer'  => 'Sublimation Printer',
        'screen_printing'      => 'Screen Printing',
        'binding_machine'      => 'Binding Machine',
        'lamination_machine'   => 'Lamination Machine',
        'other'                => 'Other',
    ];

    protected $table            = 'print_jobs';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'object';
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'job_number', 'customer_id', 'client_phone', 'ticket_ref', 'job_type', 'quantity',
        'width_mm', 'height_mm', 'material', 'material_id', 'finish', 'colors',
        'design_file_url', 'proof_url', 'proof_approved', 'status',
        'assigned_to', 'served_by', 'unit_cost', 'total_cost', 'notes',
        'source', 'external_ref', 'completed_at', 'machine', 'deadline',
        'whatsapp_images',
        'process_id', 'area_m2', 'coverage_pct', 'sheets', 'est_ink_ml', 'est_ink_cost', 'ink_posted',
        'substrate_m2', 'substrate_cost', 'overhead_cost', 'spoilage_cost', 'est_total_cost',
        'sale_id', 'priority', 'sent_by', 'accepted_by', 'accepted_at', 'erp_dirty',
        'difficulty', 'difficulty_by',
        'price_source', 'price_note', 'paid_amount', 'design_asks', 'design_note', 'design_answers', 'design_answer', 'design_fee', 'print_method',
    ];
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * PRINT-2027-0102-001 for the first job on 2 January 2027, or PRINT-BYO-2027-0102-001
     * at a branch. The count starts again each day; the date keeps every number different.
     */
    public function generateJobNumber(string $branchCode = ''): string
    {
        $prefix = 'PRINT-' . ($branchCode !== '' ? $branchCode . '-' : '') . date('Y-md') . '-';

        return $prefix . str_pad((string) (self::highestNumber($this->db, $this->table, 'job_number', $prefix) + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * The highest number already used after $prefix, however many digits it has.
     */
    public static function highestNumber(\CodeIgniter\Database\BaseConnection $db, string $table, string $column, string $prefix): int
    {
        $row = $db->query(
            "SELECT MAX(CAST(SUBSTRING({$column}, ?) AS UNSIGNED)) AS highest FROM " . $db->prefixTable($table) . " WHERE {$column} REGEXP ?",
            [strlen($prefix) + 1, '^' . preg_quote($prefix) . '[0-9]+$'],
        )->getRow();

        return (int) ($row->highest ?? 0);
    }

    public function getByStatus(string $status): array
    {
        return $this->where('status', $status)
            ->orderBy('created_at', 'ASC')
            ->findAll();
    }

    /**
     * The board for today, by step. Each step has today's jobs and what was left
     * from earlier days. A job belongs to the day it came in until it is ready,
     * then to the day it was finished. Collected jobs stay for the day they were
     * collected; after that they are only in the history.
     *
     * @return array<string, array{today: list<object>, earlier: list<object>}>
     */
    public function getBoard(): array
    {
        $today = date('Y-m-d 00:00:00');
        $left  = "(SELECT MAX(e.created_at) FROM {$this->db->prefixTable('print_job_events')} AS e WHERE e.print_job_id = j.id AND e.to_status = 'collected')";
        $jobs  = $this->db->table($this->table . ' AS j')->select('j.*')
            ->whereNotIn('j.status', self::CLOSED_STATUSES)
            ->orWhere("(j.status = 'collected' AND COALESCE({$left}, j.updated_at) >= '{$today}')", null, false)
            ->orderBy('j.id', 'ASC')->get()->getResult();
        $board = array_fill_keys(array_diff(self::STATUSES, ['cancelled']), ['today' => [], 'earlier' => []]);

        foreach ($jobs as $job) {
            $isToday                                                 = $job->status === 'collected' || ($job->status === 'ready' ? (string) $job->completed_at : $job->created_at) >= $today;
            $board[$job->status][$isToday ? 'today' : 'earlier'][] = $job;
        }

        return $board;
    }

    /**
     * How the day is going: what came in, what was finished, what is left over
     * from earlier days and what is waiting for its customer.
     *
     * @return array{new: int, finished: int, backlog: int, ready: int}
     */
    public function getDay(): array
    {
        $today = date('Y-m-d 00:00:00');
        $row   = $this->db->table($this->table)->select("SUM(created_at >= '{$today}' AND status <> 'cancelled') AS new_jobs,
            SUM(status IN ('ready', 'collected') AND completed_at >= '{$today}') AS finished,
            SUM(created_at < '{$today}' AND status NOT IN ('ready', 'collected', 'cancelled')) AS backlog, SUM(status = 'ready') AS ready", false)->get()->getRow();

        return ['new' => (int) $row->new_jobs, 'finished' => (int) $row->finished, 'backlog' => (int) $row->backlog, 'ready' => (int) $row->ready];
    }

    /**
     * Jobs waiting for the print shop to accept them, urgent and soonest due first.
     *
     * @return list<object>
     */
    public function getIncoming(): array
    {
        return $this->db->table($this->table . ' AS j')
            ->select("j.*, l.peer_code, COALESCE(CONCAT(p.first_name, ' ', p.last_name), l.sent_by_name) AS sent_by_name, COALESCE(CONCAT(c.first_name, ' ', c.last_name), l.customer_name) AS customer_name, CONCAT(w.first_name, ' ', w.last_name) AS assigned_name")
            ->join('print_job_links AS l', 'l.print_job_id = j.id', 'left')
            ->join('people AS w', 'w.person_id = j.assigned_to', 'left')
            ->join('people AS p', 'p.person_id = j.sent_by', 'left')
            ->join('people AS c', 'c.person_id = j.customer_id', 'left')
            ->where('j.accepted_at', null)
            ->where('j.status', 'pending')
            // Jobs made on another computer are accepted there.
            ->where('IFNULL(l.is_origin, 0) = 0', null, false)
            ->orderBy("j.priority = 'urgent'", 'DESC', false)
            ->orderBy('j.deadline IS NULL', 'ASC', false)
            ->orderBy('j.deadline', 'ASC')
            ->orderBy('j.id', 'ASC')
            ->get()->getResult();
    }

    /**
     * What the till shows: open jobs, newest first.
     *
     * @return list<object>
     */
    public function getTillQueue(int $limit = 1000): array
    {
        return $this->db->table($this->table . ' AS j')
            ->select("j.id, j.job_number, j.job_type, j.material, j.print_method, j.quantity, j.status, j.priority, j.difficulty, j.deadline, j.accepted_at, j.created_at, j.sale_id, j.total_cost, j.paid_amount, j.price_source, j.design_fee, j.design_note, IF(j.design_asks > j.design_answers, 1, 0) AS design_waiting, IFNULL(l.is_origin, 1) AS taken_here,
                COALESCE(CONCAT(a.first_name, ' ', a.last_name), l.accepted_by_name, CONCAT(w.first_name, ' ', w.last_name)) AS accepted_by_name, COALESCE(CONCAT(c.first_name, ' ', c.last_name), l.customer_name) AS customer_name,
                (l.is_origin = 1 AND l.acked_rev = 0) AS undelivered")
            ->join('print_job_links AS l', 'l.print_job_id = j.id', 'left')
            ->join('people AS a', 'a.person_id = j.accepted_by', 'left')
            ->join('people AS w', 'w.person_id = j.assigned_to', 'left')
            ->join('people AS c', 'c.person_id = j.customer_id', 'left')
            ->whereNotIn('j.status', self::CLOSED_STATUSES)
            ->orderBy("j.status = 'ready'", 'DESC', false)
            ->orderBy('j.id', 'DESC')
            ->limit($limit)
            ->get()->getResult();
    }

    /**
     * The types to choose from: what the price list has, and what the job already is.
     *
     * @return array<string, string>
     */
    public static function typeOptions(?string $current = null): array
    {
        $priced = array_column(model(Printpricing::class)->select('job_type')->distinct()->where('is_active', 1)->findAll(), 'job_type');
        $types  = array_filter(self::JOB_TYPES, static fn (string $type): bool => $type === $current || in_array($type, self::OFFERED_TYPES, true) || in_array($type, $priced, true));

        return array_combine($types, array_map(self::typeLabel(...), $types));
    }

    public static function typeLabel(string $type): string
    {
        return in_array($type, self::JOB_TYPES, true) ? lang('Printjobs.' . $type) : ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * Whether the printing itself has a price; a design fee alone is not one.
     */
    public static function hasPrice(object $job): bool
    {
        return $job->price_source !== '' || (float) $job->total_cost - (float) $job->design_fee > 0;
    }

    /**
     * What the customer still has to pay for a job.
     */
    public static function owed(object $job): float
    {
        return $job->status === 'cancelled' ? 0.0 : max(0.0, round((float) $job->total_cost - (float) $job->paid_amount, 2));
    }

    /**
     * The job a customer's reference stands for. The last digits, or the date and
     * the last digits (0102-001), are enough while only one unpaid job ends in them.
     *
     * @throws DomainException when there is none, or more than one
     */
    public function findByReference(string $reference): object
    {
        $reference = strtoupper(trim($reference));
        $job       = $reference === '' ? null : $this->where('job_number', $reference)->first();
        if ($job === null && preg_match('/^(?:(\d{4})-)?(\d{1,9})$/', $reference, $part) === 1) {
            $ending = ($part[1] === '' ? '' : '-' . $part[1]) . '-0*' . (int) $part[2] . '$';
            $jobs   = $this->where("job_number REGEXP '{$ending}'", null, false)->where('status !=', 'cancelled')
                ->where('(total_cost > paid_amount OR (total_cost = 0 AND sale_id IS NULL))', null, false)->orderBy('id', 'DESC')->findAll(6);
            if (count($jobs) > 1) {
                throw new DomainException('More than one unpaid job ends in ' . $reference . ': ' . implode(', ', array_column($jobs, 'job_number')) . '. Type the whole reference.');
            }
            $job = $jobs[0] ?? null;
        }

        return $job ?? throw new DomainException('No print job to pay with the reference ' . $reference . '.');
    }

    /**
     * Changes whenever a job is added or moves on, and at midnight, so an open page knows it is out of date.
     */
    public function stamp(): string
    {
        $row = $this->db->table($this->table)->select('COUNT(*) AS jobs, MAX(updated_at) AS latest, SUM(CRC32(CONCAT(id, status, IFNULL(assigned_to, 0), paid_amount, design_asks, design_answers))) AS state')->get()->getRow();

        return md5(date('Y-m-d') . " {$row->jobs} {$row->latest} {$row->state}");
    }

    public function getActiveJobs(): array
    {
        return $this->whereNotIn('status', self::CLOSED_STATUSES)
            ->orderBy('created_at', 'DESC')
            ->findAll();
    }

    public function assign(int $printJobId, int $employeeId): bool
    {
        return $this->update($printJobId, ['assigned_to' => $employeeId]);
    }

    /**
     * What somebody still has to work on, in the order of the steps, then the
     * order the jobs came in.
     *
     * @return list<object>
     */
    public function getToDo(int $employeeId): array
    {
        return $this->where('COALESCE(NULLIF(assigned_to, 0), accepted_by) = ' . $employeeId, null, false)
            ->whereNotIn('status', [...self::FINISHED_STATUSES, 'cancelled'])
            ->orderBy("FIELD(status, '" . implode("', '", self::STATUSES) . "')", 'ASC', false)
            ->orderBy('id', 'ASC')
            ->findAll();
    }

    /**
     * Finished jobs in the order they were finished, with whose they were.
     *
     * @param int         $employeeId 0 for everyone
     * @param string|null $from       first day, or null for no limit
     * @param string|null $to         last day, or null for no limit
     * @param string      $term       part of the number, notes, phone number or customer's name
     *
     * @return list<object>
     */
    public function getFinished(int $employeeId, ?string $from, ?string $to, bool $readyOnly = false, string $term = ''): array
    {
        $worker  = 'COALESCE(NULLIF(j.assigned_to, 0), j.accepted_by, 0)';
        $builder = $this->db->table($this->table . ' AS j')
            ->select("j.id, j.job_number, j.job_type, j.quantity, j.notes, j.status, j.accepted_at, j.completed_at, {$worker} AS worker_id, CONCAT(p.first_name, ' ', p.last_name) AS worker_name, CONCAT(c.first_name, ' ', c.last_name) AS customer_name", false)
            ->join($this->db->prefixTable('people') . ' AS p', "p.person_id = {$worker}", 'left', false)
            ->join('people AS c', 'c.person_id = j.customer_id', 'left')
            ->whereIn('j.status', $readyOnly ? ['ready'] : self::FINISHED_STATUSES);

        if ($employeeId > 0) {
            $builder->where("{$worker} = {$employeeId}", null, false);
        }
        if ($term !== '') {
            $builder->groupStart()->like('j.job_number', $term)->orLike('j.notes', $term)->orLike('j.client_phone', $term)
                ->orWhere("CONCAT(c.first_name, ' ', c.last_name) LIKE " . $this->db->escape('%' . $this->db->escapeLikeString($term) . '%') . " ESCAPE '!'", null, false)->groupEnd();
        }
        if ($from !== null) {
            $builder->where('j.completed_at >=', $from . ' 00:00:00');
        }
        if ($to !== null) {
            // Ready without a time still has to be collected, so it stays on that list.
            $builder->groupStart()->where('j.completed_at <=', $to . ' 23:59:59');
            if ($readyOnly) {
                $builder->orWhere('j.completed_at', null);
            }
            $builder->groupEnd();
        }

        return $builder->orderBy('j.completed_at', 'ASC')->orderBy('j.id', 'ASC')->get()->getResult();
    }

    /**
     * Who has each job and who it is for, by job.
     *
     * @param list<object> $jobs
     *
     * @return array<int, array{worker: string, client: string}>
     */
    public function names(array $jobs): array
    {
        if ($jobs === []) {
            return [];
        }
        $rows = $this->db->table($this->table . ' AS j')
            ->select("j.id, COALESCE(CONCAT(w.first_name, ' ', w.last_name), l.accepted_by_name, l.assigned_name) AS worker, COALESCE(CONCAT(c.first_name, ' ', c.last_name), l.customer_name) AS client", false)
            ->join('print_job_links AS l', 'l.print_job_id = j.id', 'left')
            ->join($this->db->prefixTable('people') . ' AS w', 'w.person_id = COALESCE(NULLIF(j.assigned_to, 0), j.accepted_by)', 'left', false)
            ->join('people AS c', 'c.person_id = j.customer_id', 'left')
            ->whereIn('j.id', array_map(static fn (object $job): int => (int) $job->id, $jobs))
            ->get()->getResult();
        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row->id] = ['worker' => trim((string) $row->worker), 'client' => trim((string) $row->client)];
        }

        return $names;
    }

    /**
     * Jobs finished in a period plus everything being worked on now, with the
     * person each one counts for.
     *
     * @return list<object>
     */
    public function getWorkDone(string $from, string $to): array
    {
        $worker = 'COALESCE(NULLIF(j.assigned_to, 0), j.accepted_by, 0)';

        return $this->db->table($this->table . ' AS j')
            ->select("j.id, j.job_number, j.job_type, j.quantity, j.machine, j.notes, j.status, j.deadline, j.accepted_at, j.completed_at, j.difficulty, j.difficulty_by, {$worker} AS worker_id, CONCAT(p.first_name, ' ', p.last_name) AS worker_name", false)
            ->join($this->db->prefixTable('people') . ' AS p', "p.person_id = {$worker}", 'left', false)
            ->groupStart()
            ->groupStart()
            ->whereIn('j.status', self::FINISHED_STATUSES)
            ->where('j.completed_at >=', $from . ' 00:00:00')
            ->where('j.completed_at <=', $to . ' 23:59:59')
            ->groupEnd()
            ->orGroupStart()
            ->whereNotIn('j.status', [...self::FINISHED_STATUSES, 'cancelled'])
            ->where("{$worker} > 0", null, false)
            ->groupEnd()
            ->groupEnd()
            ->orderBy('j.completed_at', 'DESC')->orderBy('j.id', 'DESC')->get()->getResult();
    }

    public function getAssignedCount(int $employeeId): int
    {
        return $this->where('assigned_to', $employeeId)
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->countAllResults();
    }

    public function updateStatus(int $id, string $newStatus): bool
    {
        $update = ['status' => $newStatus];
        // Collection comes later, sometimes days later: the job was finished when it was ready.
        $job          = $newStatus === 'collected' ? $this->find($id) : null;
        $alreadyTimed = $job !== null && $job->status === 'ready' && $job->completed_at !== null;
        if (in_array($newStatus, self::FINISHED_STATUSES, true) && ! $alreadyTimed) {
            $update['completed_at'] = date('Y-m-d H:i:s');
        }
        if ($newStatus === 'approved') {
            $update['proof_approved'] = 1;
        }

        return $this->update($id, $update);
    }

    /**
     * Insert or update a local job from a GET /api/pos/print-jobs record.
     * The ERP identifies jobs by its own `id` (uuid) — there is no
     * `external_ref`/`job_number` in that response, so `id` is what we
     * store in our `external_ref` column and match future syncs against.
     * `assigned_to` on the ERP side is one of ITS staff uuids, not one of
     * our local employee ids, so it's deliberately not carried over — a
     * local operator claims the job from the POS side instead. The same
     * goes for `customer_id`.
     *
     * @return string 'imported' | 'updated' | 'skipped'
     */
    public function upsertFromRemote(array $remote): string
    {
        $externalRef = (string) ($remote['id'] ?? $remote['external_ref'] ?? $remote['ticket_ref'] ?? '');
        $jobNumber   = (string) ($remote['job_number'] ?? '');

        if ($externalRef === '' && $jobNumber === '') {
            return 'skipped';
        }

        $existing = null;
        if ($externalRef !== '') {
            $existing = $this->where('external_ref', $externalRef)->first();
        }
        if (! $existing && $jobNumber !== '') {
            $existing = $this->where('job_number', $jobNumber)->first();
        }

        $status = in_array($remote['status'] ?? '', self::STATUSES, true) ? $remote['status'] : null;

        if ($existing) {
            if ((int) $existing->erp_dirty === 1) {
                return 'skipped'; // Our own newer change has not reached the ERP yet.
            }

            $changes = [];
            if ($externalRef !== '' && empty($existing->external_ref)) {
                $changes['external_ref'] = $externalRef;
            }
            if ($status !== null && $status !== $existing->status) {
                $changes['status'] = $status;
                if (in_array($status, self::FINISHED_STATUSES, true) && ! in_array($existing->status, self::FINISHED_STATUSES, true)) {
                    $changes['completed_at'] = date('Y-m-d H:i:s');
                }
            }
            if (isset($remote['total_cost']) && (float) $remote['total_cost'] !== (float) $existing->total_cost) {
                $changes['total_cost'] = (float) $remote['total_cost'];
            }
            if (isset($remote['notes']) && $remote['notes'] !== $existing->notes) {
                $changes['notes'] = $remote['notes'];
            }

            if (empty($changes)) {
                return 'skipped';
            }

            $this->update($existing->id, $changes);
            if (isset($changes['status'])) {
                model(Print_job_event::class)->record($existing, 'status', null, $existing->status, $changes['status'], 'From BeamLink ERP');
            } else {
                (new Job_links($this->db))->touch((int) $existing->id);
            }

            return 'updated';
        }

        $createdAt = null;
        if (! empty($remote['created_at'])) {
            $timestamp = strtotime((string) $remote['created_at']);
            $createdAt = $timestamp !== false ? date('Y-m-d H:i:s', $timestamp) : null;
        }

        $this->insert(array_filter([
            'job_number'   => $jobNumber !== '' ? $jobNumber : $this->generateJobNumber(),
            'ticket_ref'   => $remote['ticket_id'] ?? ($remote['ticket_ref'] ?? ''),
            'job_type'     => in_array($remote['job_type'] ?? '', self::JOB_TYPES, true) ? $remote['job_type'] : 'other',
            'quantity'     => (int) ($remote['quantity'] ?? 1),
            'width_mm'     => $remote['width_mm'] ?? null,
            'height_mm'    => $remote['height_mm'] ?? null,
            'material'     => $remote['material'] ?? null,
            'finish'       => in_array($remote['finish'] ?? '', self::FINISHES, true) ? $remote['finish'] : null,
            'unit_cost'    => (float) ($remote['unit_cost'] ?? 0),
            'total_cost'   => (float) ($remote['total_cost'] ?? 0),
            'notes'        => $remote['notes'] ?? '',
            'client_phone' => $remote['client_phone'] ?? null,
            'status'       => $status ?? 'pending',
            'source'       => $remote['source'] ?? 'beamlink-erp',
            'external_ref' => $externalRef,
            'created_at'   => $createdAt,
        ], static fn ($v) => $v !== null && $v !== ''));

        (new Job_links($this->db))->link((int) $this->getInsertID());

        return 'imported';
    }

    /**
     * Pull every job currently on the ERP and upsert it locally. Shared by
     * the authenticated "Sync" button (Printjobs::sync) and the
     * unauthenticated background/webhook triggers (Webhook::pullPrintJobs)
     * so there's exactly one place that knows how to reconcile a remote
     * job list against the local table.
     *
     * @return array{imported:int,updated:int,skipped:int}|null null if the ERP couldn't be reached
     */
    public function pullAndUpsertFromErp(BeamlinkSync $sync): ?array
    {
        $result = $sync->pullPrintJobs();
        if (! $result['ok']) {
            return null;
        }

        $jobs = $result['data']['jobs'] ?? ($result['data'] ?? []);
        if (! is_array($jobs)) {
            $jobs = [];
        }

        $counts = ['imported' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($jobs as $remote) {
            if (! is_array($remote)) {
                continue;
            }
            $counts[$this->upsertFromRemote($remote)]++;
        }

        return $counts;
    }
}
