<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Sync\Job_links;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Expense_category;
use App\Models\Inventory;
use App\Models\Item_quantity;
use App\Models\Notification;
use App\Models\Print_job_event;
use App\Models\Printjob;
use App\Models\Printmaterial;
use App\Models\Printmaterialusage;
use App\Models\Stock_location;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Everything that happens to a print job, whichever screen starts it.
 *
 * The till creates jobs, the print shop accepts and works them, and both
 * sides see the same history. Every change goes through here so that it is
 * always logged, the right people are told, and the ERP is kept up to date.
 */
class Print_shop
{
    public const LABELS = [
        'pending'   => 'Pending', 'designing' => 'Designing', 'proof_sent' => 'Proof Sent',
        'approved'  => 'Approved', 'printing' => 'Printing', 'finishing' => 'Finishing',
        'qc'        => 'Quality Check', 'ready' => 'Ready for Collection', 'collected' => 'Collected',
        'cancelled' => 'Cancelled',
    ];
    public const PRIORITIES = ['normal', 'urgent'];
    public const HARDEST = 10;

    private BaseConnection $db;
    private Printjob $jobs;
    private Print_job_event $events;
    private Notification $notifications;
    private Job_links $links;

    public function __construct()
    {
        $this->db            = db_connect();
        $this->jobs          = model(Printjob::class);
        $this->events        = model(Print_job_event::class);
        $this->notifications = model(Notification::class);
        $this->links         = new Job_links($this->db);
    }

    /**
     * @param array<string, mixed> $input    print_jobs columns
     * @param int|null             $personId null when a customer or another system sent the job
     * @param bool                 $fromTill true when a till operator hands the job over
     */
    public function create(array $input, ?int $personId, bool $fromTill = false): object
    {
        $input['job_type'] = in_array($input['job_type'] ?? '', Printjob::JOB_TYPES, true) ? $input['job_type'] : 'other';
        $input['priority'] = in_array($input['priority'] ?? '', self::PRIORITIES, true) ? $input['priority'] : 'normal';
        $input['quantity'] = max(1, (int) ($input['quantity'] ?? 1));
        $input['status']   = 'pending';
        $input['source']   = $fromTill ? 'till' : ($input['source'] ?? 'pos');
        $input['sent_by']  = $personId;
        $input['served_by'] ??= $personId;
        if (isset($input['difficulty'])) {
            $this->assertDifficulty((int) $input['difficulty']);
            $input['difficulty_by'] = $personId;
        }

        // Numbers are taken one at a time so two tills never issue the same one.
        $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '_print_job_number'), 10)");

        try {
            $input['job_number'] = $this->jobs->generateJobNumber(Branch::localCode());
            $id                  = $this->jobs->insert($input, true);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '_print_job_number'))");
        }

        if (! $id) {
            throw new DomainException('The print job could not be saved.');
        }

        $job = $this->jobs->find($id);
        $this->events->record($job, $fromTill ? 'sent_from_till' : 'created', $personId, null, 'pending');
        // Made on another computer: the people there are told when it arrives.
        if ($this->links->link((int) $id) !== null) {
            $this->queueErpUpdate((int) $id);

            return $job;
        }

        $title   = ($job->priority === 'urgent' ? 'URGENT print job: ' : 'New print job: ') . $job->job_number;
        $message = $this->describe($job) . ($fromTill ? ' — sent from the till by ' . $this->personName((int) $personId) : '');
        $this->notifications->broadcastToGrant('printjobs', $title, $message, 'job_new', '/printjobs/view/' . $id, $personId);
        $this->queueErpUpdate((int) $id);

        return $job;
    }

    /**
     * The print shop confirms it has the job. This is what turns the till's
     * indicator from "sent" to "received".
     */
    public function accept(int $id, int $personId, ?int $difficulty = null): object
    {
        $job = $this->mustFind($id);
        $this->assertMadeHere($job);
        if ($difficulty !== null) {
            $this->assertDifficulty($difficulty);
        }

        $this->db->table('print_jobs')
            ->where('id', $id)
            ->where('accepted_at', null)
            ->update(['accepted_by' => $personId, 'accepted_at' => date('Y-m-d H:i:s')]);

        if ($this->db->affectedRows() !== 1) {
            throw new DomainException('This job was already accepted by ' . $this->personName((int) $job->accepted_by) . '.');
        }
        if (empty($job->assigned_to)) {
            $this->jobs->update($id, ['assigned_to' => $personId]);
        }

        $this->events->record($job, 'accepted', $personId);
        if ($difficulty !== null) {
            $this->setDifficulty($id, $difficulty, $personId);
        }
        $this->tellSender($job, $personId, 'Print shop received ' . $job->job_number, $this->personName($personId) . ' accepted the job.');

        return $this->mustFind($id);
    }

    /**
     * @param string|null $expected the status the person was looking at; if somebody
     *                              moved the job in the meantime the change is refused
     */
    public function changeStatus(int $id, string $status, int $personId, string $note = '', ?string $expected = null): object
    {
        if (! in_array($status, Printjob::STATUSES, true)) {
            throw new DomainException('Invalid status.');
        }

        $job  = $this->mustFind($id);
        $from = (string) $job->status;

        if ($from === $status) {
            return $job;
        }
        if ($expected !== null && $expected !== '' && $expected !== $from) {
            throw new DomainException("{$job->job_number} was already moved to " . self::LABELS[$from] . '. Refresh to see the latest.');
        }
        // The till may hand over or cancel; the rest is up to whoever does the work.
        if (! in_array($status, Printjob::CLOSED_STATUSES, true)) {
            $this->assertMadeHere($job);
        }

        $this->db->transStart();

        $this->jobs->updateStatus($id, $status);
        if ($job->accepted_at === null && $status !== 'cancelled') {
            $this->jobs->update($id, ['accepted_by' => $personId, 'accepted_at' => date('Y-m-d H:i:s')]);
        }
        if ($status === 'printing' && (int) $job->ink_posted === 0 && $job->process_id) {
            $this->postProcessInkConsumption($job, $personId);
        }
        $this->events->record($job, 'status', $personId, $from, $status, $note);

        $this->db->transComplete();

        if ($this->db->transStatus() === false) {
            throw new DomainException('The status could not be saved. Please try again.');
        }

        $job   = $this->mustFind($id);
        $title = $status === 'ready' ? "Ready to collect: {$job->job_number}" : "{$job->job_number}: " . self::LABELS[$status];
        $this->tellSender($job, $personId, $title, $this->describe($job) . ($note !== '' ? " — {$note}" : ''));

        if ($job->assigned_to && (int) $job->assigned_to !== $personId && (int) $job->assigned_to !== (int) $job->sent_by) {
            $this->notifications->createNotification((int) $job->assigned_to, $title, 'Status changed to ' . self::LABELS[$status], 'job_status', '/printjobs/view/' . $id);
        }

        $this->messageClient($job);
        $this->queueErpUpdate($id);

        return $job;
    }

    /**
     * Say how hard a job is, 1 (easy) to 10. Scores decide who did the most
     * work, so once a job is finished only a manager can change its score.
     */
    public function setDifficulty(int $id, int $difficulty, int $personId, bool $isManager = false): void
    {
        $this->assertDifficulty($difficulty);

        $job    = $this->mustFind($id);
        $before = $job->difficulty === null ? null : (int) $job->difficulty;

        if ($before === $difficulty) {
            return;
        }
        if ($before !== null && ! $isManager && in_array($job->status, Printjob::FINISHED_STATUSES, true)) {
            throw new DomainException('This job is finished. Only a manager can change its score now.');
        }

        $this->jobs->update($id, ['difficulty' => $difficulty, 'difficulty_by' => $personId]);
        $this->events->record($job, 'difficulty', $personId, null, null, $before === null ? "{$difficulty} out of 10" : "{$before} → {$difficulty} out of 10");
    }

    public function assign(int $id, int $employeeId, int $personId): void
    {
        $job = $this->mustFind($id);
        $this->assertMadeHere($job);
        $this->jobs->update($id, ['assigned_to' => $employeeId > 0 ? $employeeId : null]);
        $this->events->record($job, 'assigned', $personId, null, null, $employeeId > 0 ? 'To ' . $this->personName($employeeId) : 'Unassigned');

        if ($employeeId > 0 && $employeeId !== $personId) {
            $this->notifications->createNotification(
                $employeeId,
                'Job Assigned: ' . $job->job_number,
                'Assigned by ' . $this->personName($personId) . ' — ' . $this->describe($job),
                'job_assigned',
                '/printjobs/view/' . $id,
            );
        }
    }

    /**
     * Remove a job, returning the stock it used and voiding the matching
     * internal expense, so stock and books stay in balance.
     */
    public function delete(int $id, int $personId): void
    {
        $job = $this->mustFind($id);
        if ($this->links->find($id) !== null) {
            throw new DomainException('Another computer has this job too, so it cannot be deleted. Cancel it instead.');
        }
        $usageModel   = model(Printmaterialusage::class);
        $materials    = model(Printmaterial::class);
        $itemQuantity = model(Item_quantity::class);
        $expenses     = [];

        $this->db->transStart();

        foreach ($usageModel->where('print_job_id', $id)->findAll() as $usage) {
            $material = $materials->find((int) $usage->material_id);
            $itemId   = $material && $material->item_id ? (int) $material->item_id : null;
            $quantity = (float) $usage->quantity_used;

            if ($itemId !== null && $usage->location_id !== null) {
                $itemQuantity->change_quantity($itemId, (int) $usage->location_id, $quantity);
                $this->logMovement($itemId, (int) $usage->location_id, $quantity, "Print job {$job->job_number} deleted", $personId);
            } elseif ($material) {
                $materials->changeStock((int) $usage->material_id, $quantity);
            }
            if ($usage->expense_id) {
                $expenses[(int) $usage->expense_id] = (int) $usage->expense_id;
            }
        }

        if ($expenses !== []) {
            model(Expense::class)->delete_list(array_values($expenses));
        }
        $usageModel->where('print_job_id', $id)->delete();
        $this->events->record($job, 'deleted', $personId, (string) $job->status, null, $this->describe($job));
        $this->jobs->delete($id);

        $this->db->transComplete();

        if ($this->db->transStatus() === false) {
            throw new DomainException('The job could not be deleted.');
        }
    }

    public function record(int $id, string $event, int $personId, string $note = ''): void
    {
        $this->events->record($this->mustFind($id), $event, $personId ?: null, null, null, $note);
    }

    /**
     * The other computer moved the job on. Tell the people here, and let the
     * computer that took the order tell the customer and the ERP.
     *
     * @param callable(callable): void $later
     */
    public function changedElsewhere(int $id, object $before, string $where, bool $isTill, callable $later): void
    {
        $job     = $this->mustFind($id);
        $title   = match (true) {
            $job->status === 'ready'         => "Ready to collect: {$job->job_number}",
            $job->status !== $before->status => "{$job->job_number}: " . self::LABELS[$job->status],
            default                          => 'Print shop received ' . $job->job_number,
        };
        $message = $this->describe($job) . ' — ' . $where;

        if (! $isTill) {
            $worker = (int) ($job->assigned_to ?: $job->accepted_by);
            if ($worker > 0) {
                $this->notifications->createNotification($worker, $title, $message, 'job_status', '/printjobs/view/' . $id);
            }

            return;
        }
        $this->tellSender($job, 0, $title, $message);
        $later(function () use ($job, $before, $id): void {
            if ($job->status !== $before->status) {
                $this->messageClient($job);
            }
            $this->queueErpUpdate($id);
        });
    }

    public function queueErpUpdate(int $id): void
    {
        if ((getenv('BEAMLINK_API_URL') ?: '') === '' || ! $this->speaksForJob($id)) {
            return;
        }
        $this->jobs->update($id, ['erp_dirty' => 1]);
        (new Background_queue())->dispatch('erp_print_job', ['id' => $id]);
    }

    public function logMovement(int $itemId, int $locationId, float $quantity, string $comment, int $personId): void
    {
        model(Inventory::class)->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $itemId,
            'trans_user'      => $personId,
            'trans_location'  => $locationId,
            'trans_comment'   => $comment,
            'trans_inventory' => $quantity,
        ], false);
    }

    public function describe(object $job): string
    {
        return $job->quantity . ' × ' . ucwords(str_replace('_', ' ', (string) $job->job_type));
    }

    private function assertDifficulty(int $difficulty): void
    {
        if ($difficulty < 1 || $difficulty > self::HARDEST) {
            throw new DomainException('Choose a difficulty from 1 to 10.');
        }
    }

    /**
     * Only the computer that took the order talks to the customer and the ERP.
     */
    private function speaksForJob(int $id): bool
    {
        return (int) ($this->links->find($id)->is_origin ?? 1) === 1;
    }

    private function assertMadeHere(object $job): void
    {
        $link = $this->links->find((int) $job->id);
        if ($link !== null && (int) $link->is_origin === 1) {
            throw new DomainException("{$job->job_number} is made at " . (model(Branch::class)->findByCode($link->peer_code)->name ?? $link->peer_code) . '. Its progress is updated there.');
        }
    }

    private function mustFind(int $id): object
    {
        return $this->jobs->find($id) ?? throw new DomainException('This print job no longer exists.');
    }

    private function personName(int $personId): string
    {
        $row = $this->db->table('people')->where('person_id', $personId)->get()->getRow();

        return $row === null ? 'someone' : trim($row->first_name . ' ' . $row->last_name);
    }

    private function tellSender(object $job, int $personId, string $title, string $message): void
    {
        $sender = (int) ($job->sent_by ?: $job->served_by);
        if ($sender > 0 && $sender !== $personId) {
            $link = model(Employee::class)->has_grant('printjobs', $sender) ? '/printjobs/view/' . $job->id : '/sales?print_queue=1';
            $this->notifications->createNotification($sender, $title, $message, 'job_status', $link);
        }
    }

    private function messageClient(object $job): void
    {
        if ((getenv('WHATSAPP_ACCESS_TOKEN') ?: '') === '' || ! $this->speaksForJob((int) $job->id)) {
            return;
        }

        $phone = (string) $job->client_phone;
        if ($phone === '' && ! empty($job->customer_id)) {
            $phone = (string) (model(Customer::class)->get_info((int) $job->customer_id)->phone_number ?? '');
        }
        if ($phone === '') {
            return;
        }

        $message = "Hello! Your print job {$job->job_number} (" . str_replace('_', ' ', (string) $job->job_type)
            . ') has been updated to: ' . self::LABELS[$job->status] . '.';
        if ($job->status === 'ready') {
            $message .= ' Your order is ready for collection at BeamLink. Please come collect at your convenience.';
        }

        (new Background_queue())->dispatch('whatsapp', ['phone' => $phone, 'message' => $message]);
    }

    /**
     * Draw a job's estimated ink and media from stock and book one internal
     * expense for the lot. Runs once per job, inside the status transaction.
     */
    private function postProcessInkConsumption(object $job, int $personId): void
    {
        $this->db->table('print_jobs')->where(['id' => $job->id, 'ink_posted' => 0])->update(['ink_posted' => 1]);
        if ($this->db->affectedRows() !== 1) {
            return;
        }

        $estimate = (new Print_ink_estimator())->estimate(
            (int) $job->process_id,
            $job->width_mm !== null ? (float) $job->width_mm : null,
            $job->height_mm !== null ? (float) $job->height_mm : null,
            (float) ($job->quantity ?: 1),
            $job->coverage_pct !== null ? (float) $job->coverage_pct : null,
            $job->sheets !== null ? (int) $job->sheets : null,
            ! empty($job->material_id) ? (int) $job->material_id : null,
            (float) ($job->total_cost ?: 0) ?: null,
        );
        if ($estimate === null) {
            return;
        }

        // Overhead and spoilage are costing-only; ink channels and media leave the shelf.
        $lines = [];

        foreach ($estimate['channels'] as $c) {
            if ($c['material_id'] !== null && $c['ml'] > 0) {
                $lines[] = ['material_id' => (int) $c['material_id'], 'qty' => (float) $c['ml'], 'unit_cost' => (float) $c['unit_cost'], 'cost' => (float) $c['cost'], 'channel' => $c['channel']];
            }
        }
        $s = $estimate['substrate'] ?? null;
        if (! empty($s) && $s['material_id'] && $s['m2'] > 0) {
            $lines[] = ['material_id' => (int) $s['material_id'], 'qty' => (float) $s['m2'], 'unit_cost' => (float) $s['unit_cost'], 'cost' => (float) $s['cost'], 'channel' => 'substrate'];
        }
        if ($lines === []) {
            return;
        }

        $trim      = static fn (float $n, int $decimals): string => rtrim(rtrim(number_format($n, $decimals, '.', ''), '0'), '.');
        $location  = model(Stock_location::class)->get_main_location_id();
        $totalCost = array_sum(array_column($lines, 'cost'));
        $expenseId = $totalCost <= 0 ? null : $this->bookMaterialExpense(
            round($totalCost, 2),
            sprintf('%s ink + media — %s m² @ %s%% coverage (job %s)', $estimate['process_name'], $trim((float) $estimate['area_m2'], 4), $trim((float) $estimate['coverage_pct'], 2), $job->job_number),
            $personId,
        );

        foreach ($lines as $line) {
            $material = model(Printmaterial::class)->find($line['material_id']);
            if (! $material) {
                continue;
            }
            $itemId = $material->item_id ? (int) $material->item_id : null;

            if ($itemId !== null) {
                model(Item_quantity::class)->change_quantity($itemId, $location, -$line['qty']);
                $this->logMovement($itemId, $location, -$line['qty'], "Print job {$job->job_number} — {$line['channel']}", $personId);
            } else {
                model(Printmaterial::class)->changeStock($line['material_id'], -$line['qty']);
            }

            model(Printmaterialusage::class)->insert([
                'print_job_id'  => (int) $job->id,
                'material_id'   => $line['material_id'],
                'quantity_used' => $line['qty'],
                'location_id'   => $itemId !== null ? $location : null,
                'unit_cost'     => $line['unit_cost'],
                'total_cost'    => $line['cost'],
                'expense_id'    => $expenseId,
                'channel'       => $line['channel'],
                'estimated_ml'  => $line['channel'] === 'substrate' ? null : $line['qty'],
                'source'        => 'process_estimate',
            ]);
        }

        $this->jobs->update((int) $job->id, [
            'est_ink_ml'     => $estimate['total_ml'],
            'est_ink_cost'   => $estimate['total_ink_cost'],
            'substrate_m2'   => $s['m2'] ?? null,
            'substrate_cost' => $estimate['substrate_cost'],
            'overhead_cost'  => $estimate['overhead_cost'],
            'spoilage_cost'  => $estimate['spoilage_cost'],
            'est_total_cost' => $estimate['total_cost'],
        ]);
    }

    /**
     * Internal transfer: reallocates stock that was already paid for to the
     * print department. The category is flagged so it stays out of P&L totals.
     */
    public function bookMaterialExpense(float $amount, string $description, int $personId): ?int
    {
        $expense = [
            'date'                => date('Y-m-d H:i:s'),
            'amount'              => $amount,
            'tax_amount'          => 0,
            'payment_type'        => lang('Printjobs.expense_payment_type'),
            'expense_category_id' => model(Expense_category::class)->get_print_materials_category_id(),
            'description'         => mb_substr($description, 0, 255),
            'employee_id'         => $personId,
            'supplier_id'         => null,
            'deleted'             => 0,
        ];
        model(Expense::class)->save_value($expense);

        return isset($expense['expense_id']) ? (int) $expense['expense_id'] : null;
    }
}
