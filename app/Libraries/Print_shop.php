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
        if (! empty($input['assigned_to'])) {
            $this->assertCanTakeJobs((int) $input['assigned_to']);
        }

        if ((float) ($input['total_cost'] ?? 0) > 0) {
            $input['price_source'] ??= 'manual';
        } else {
            $input = self::priced($input) + $input;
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
        // Somebody was chosen for it, so only that person has to act.
        if (! empty($job->assigned_to)) {
            $this->events->record($job, 'assigned', $personId, null, null, 'To ' . $this->personName((int) $job->assigned_to));
            $this->alertWorker($job, (int) $personId);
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
     * Price columns from the price list; the job stays without a price when the list has none.
     *
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private static function priced(array $job): array
    {
        $quote = (new Print_prices())->forJob($job);

        return ['total_cost' => round($quote['total'] + (float) ($job['design_fee'] ?? 0), 2), 'unit_cost' => $quote['unit'], 'price_source' => $quote['total'] > 0 ? 'list' : '', 'price_note' => $quote['note'] ?: null,
            'print_method' => ($quote['method'] !== '' ? $quote['method'] : ($job['print_method'] ?? null)) ?: null, 'machine' => ($job['machine'] ?? null) ?: ($quote['machine'] ?: null)];
    }

    /**
     * Work the price out again after the job changed. A price somebody typed is left alone, and so is a paid job.
     */
    public function reprice(int $id): void
    {
        $job = $this->mustFind($id);
        if ($job->price_source !== 'manual' && (float) $job->paid_amount === 0.0 && $job->sale_id === null) {
            $this->jobs->update($id, self::priced((array) $job));
        }
    }

    /**
     * The till gives a job without a price its price.
     */
    public function setPrice(int $id, float $price, int $personId): object
    {
        $job = $this->mustFind($id);
        $this->assertTakenHere($job);
        if ($price <= 0 || $price > 1_000_000) {
            throw new DomainException('Enter a price above zero.');
        }
        if (Printjob::hasPrice($job)) {
            throw new DomainException($job->job_number . ' already has a price. A manager can change it on the job.');
        }
        $this->jobs->update($id, ['total_cost' => round($price + (float) $job->design_fee, 2), 'unit_cost' => round($price / max(1, (int) $job->quantity), 2), 'price_source' => 'manual', 'price_note' => null]);
        $this->events->record($job, 'priced', $personId);

        return $this->mustFind($id);
    }

    /**
     * The print shop found that the artwork needs design work. It says what, never how much.
     */
    public function askForDesign(int $id, string $note, int $personId, bool $tellClient = false): bool
    {
        $job  = $this->mustFind($id);
        $note = trim($note);
        $this->assertMadeHere($job);
        if ($note === '') {
            throw new DomainException('Say what has to be designed or fixed.');
        }
        if (in_array($job->status, [...Printjob::FINISHED_STATUSES, 'cancelled'], true)) {
            throw new DomainException('This job is finished.');
        }
        if ((int) $job->design_asks > (int) $job->design_answers) {
            throw new DomainException('The till has not answered the last request yet.');
        }
        // Set from the counter so an answer that crossed on its way cannot count for this question.
        $this->jobs->update($id, ['design_asks' => min(255, (int) $job->design_answers + 1), 'design_note' => mb_substr($note, 0, 500)]);
        $this->events->record($job, 'design_asked', $personId, null, null, $note);
        $told = $tellClient && $this->messageClient($job, 'job_redesign', rtrim($note, '. '));
        if ($this->links->find($id) !== null) {
            return $told;
        }
        $title  = "Design work needed: {$job->job_number}";
        $sender = (int) $job->sent_by;
        if ($sender > 0 && $sender !== $personId) {
            $this->notifications->createNotification($sender, $title, $note, 'job_status', '/sales?print_queue=1');
        } else {
            $this->notifications->broadcastToGrant('sales', $title, $note, 'job_status', '/sales?print_queue=1', $personId);
        }

        return $told;
    }

    /**
     * The till agreed a fee with the customer (0 for free), or the customer does not want it.
     */
    public function answerDesign(int $id, bool $approved, float $fee, int $personId): object
    {
        $job = $this->mustFind($id);
        $this->assertTakenHere($job);
        if ((int) $job->design_asks <= (int) $job->design_answers) {
            throw new DomainException('No design work is waiting for an answer on ' . $job->job_number . '.');
        }
        if ($fee < 0 || $fee > 1_000_000) {
            throw new DomainException('Enter a design fee of zero or more.');
        }
        $fee = $approved ? round($fee, 2) : 0.0;
        $this->jobs->update($id, [
            'design_answers' => (int) $job->design_asks, 'design_answer' => $approved ? 'approved' : 'declined',
            // A second round of design work is charged on top of the first.
            'design_fee' => round((float) $job->design_fee + $fee, 2), 'total_cost' => round((float) $job->total_cost + $fee, 2),
        ]);
        $this->events->record($job, $approved ? 'design_approved' : 'design_declined', $personId);

        $worker = (int) ($job->assigned_to ?: $job->accepted_by);
        if ($worker > 0 && $worker !== $personId) {
            $this->notifications->createNotification($worker, $job->job_number . ': ' . ($approved ? 'go ahead with the design work' : 'no design work'), $approved ? 'The till agreed it with the customer.' : 'Print it with the artwork as it is.', 'job_status', self::link($id));
        }

        return $this->mustFind($id);
    }

    /**
     * A sale that paid for a job was completed, or refunded when the amount is below zero.
     */
    public function recordPayment(int $id, ?int $saleId, float $amount, ?int $personId, string $where = ''): void
    {
        $job = $this->jobs->find($id);
        if ($job === null) {
            return;
        }
        $this->jobs->update($id, ['paid_amount' => max(0, round((float) $job->paid_amount + $amount, 2))] + ($job->sale_id === null && $saleId !== null && $amount >= 0 ? ['sale_id' => $saleId] : []));
        $this->events->record($job, $amount < 0 ? 'refunded' : 'paid', $personId, null, null, $where !== '' ? $where : 'POS ' . $saleId);
        $this->queueErpUpdate($id);
    }

    /**
     * Jobs handed over from a sale that already charged for them.
     */
    public function paidWithSale(int $saleId, int $personId): void
    {
        foreach ($this->jobs->where(['sale_id' => $saleId, 'paid_amount' => 0, 'total_cost >' => 0])->findAll() as $job) {
            $this->recordPayment((int) $job->id, $saleId, (float) $job->total_cost, $personId);
        }
    }

    /**
     * Put shop stock into the print store: the shop has less, the material more, and the cost is an expense.
     *
     * @param array{id: int, name: string, unit: string, category: string} $material id 0 for a new one
     */
    public function takeFromStock(int $itemId, int $locationId, float $items, float $gives, array $material, int $personId): string
    {
        $item = $this->db->table('items')->where(['item_id' => $itemId, 'deleted' => 0, 'stock_type' => HAS_STOCK])->get()->getRow();
        if ($item === null) {
            throw new DomainException('Choose the item from the list.');
        }
        if ($this->db->table('stock_locations')->where(['location_id' => $locationId, 'deleted' => 0])->countAllResults() === 0) {
            throw new DomainException('Choose where it is taken from.');
        }
        if ($items <= 0 || $gives <= 0) {
            throw new DomainException('Enter how many you take and how much material that is.');
        }
        $materials = model(Printmaterial::class);
        $existing  = $material['id'] > 0 ? $materials->find($material['id']) : null;
        if ($material['id'] > 0 && $existing === null) {
            throw new DomainException('Choose the material from the list.');
        }
        if ($existing === null && (trim($material['name']) === '' || ! in_array($material['unit'], Printmaterial::UNITS, true) || ! in_array($material['category'], Printmaterial::CATEGORIES, true))) {
            throw new DomainException('Give the new material a name, a category and a unit.');
        }

        $this->db->transStart();
        // Locked, so two people cannot take the last one.
        $onHand = (float) ($this->db->query('SELECT quantity FROM ' . $this->db->prefixTable('item_quantities') . ' WHERE item_id = ? AND location_id = ? FOR UPDATE', [$itemId, $locationId])->getRow()->quantity ?? 0);
        if ($onHand < $items) {
            $this->db->transComplete();

            throw new DomainException('There are only ' . (float) $onHand . " of {$item->name} there.");
        }
        $cost    = round($items * (float) $item->cost_price, 2);
        $details = ['unit_cost' => round($cost / $gives, 4), 'per_item' => round($gives / $items, 3), 'item_id' => $itemId];
        if ($existing === null) {
            $id = (int) $materials->insert(['name' => mb_substr(trim($material['name']), 0, 100), 'unit' => $material['unit'], 'category' => $material['category'], 'current_stock' => 0, 'reorder_level' => 0] + $details, true);
        } else {
            $id = (int) $existing->id;
            $materials->update($id, $details);
        }
        $name = $existing->name ?? trim($material['name']);
        model(Item_quantity::class)->change_quantity($itemId, $locationId, -$items);
        $this->logMovement($itemId, $locationId, -$items, "Print shop: {$name}", $personId);
        $materials->changeStock($id, $gives);
        if ($cost > 0) {
            $this->bookMaterialExpense($cost, (float) $items . " x {$item->name} taken for {$name}", $personId);
        }
        $this->db->transComplete();
        if ($this->db->transStatus() === false) {
            throw new DomainException('It could not be saved. Nothing was taken from stock.');
        }

        return $name;
    }

    /**
     * Use material: from the print store while it has enough, otherwise straight from the shop item behind it.
     *
     * @return array{location_id: int|null, stock_quantity: float|null, expense: float} expense is what the shop's stock lost
     */
    private function draw(object $material, float $quantity, string $comment, int $personId, bool $allowNegative): array
    {
        $itemId = (int) $material->item_id;
        if ($itemId === 0 || (float) $material->current_stock >= $quantity) {
            model(Printmaterial::class)->changeStock((int) $material->id, -$quantity);

            // Paid for when it was bought or taken from stock.
            return ['location_id' => null, 'stock_quantity' => null, 'expense' => 0.0];
        }
        $location = model(Stock_location::class)->get_main_location_id();
        $perItem  = (float) $material->per_item > 0 ? (float) $material->per_item : 1.0;
        $items    = round($quantity / $perItem, 3);
        $onHand   = (float) model(Item_quantity::class)->get_item_quantity($itemId, $location)->quantity;
        if ($onHand < $items && ! $allowNegative) {
            throw new DomainException(sprintf(lang('Printjobs.insufficient_stock'), $material->name, number_format($onHand * $perItem, 2), $material->unit));
        }
        model(Item_quantity::class)->change_quantity($itemId, $location, -$items);
        $this->logMovement($itemId, $location, -$items, $comment, $personId);

        return ['location_id' => $location, 'stock_quantity' => $items, 'expense' => round($quantity * (float) $material->unit_cost, 2)];
    }

    /**
     * Material used on a job, written down by the person who used it.
     */
    public function useMaterial(int $jobId, int $materialId, float $quantity, bool $allowNegative, int $personId): void
    {
        $job      = $this->mustFind($jobId);
        $material = $materialId > 0 ? model(Printmaterial::class)->find($materialId) : null;
        if ($material === null || $quantity <= 0) {
            throw new DomainException(lang('Printjobs.material_invalid'));
        }
        $amount = rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.') . ' ' . $material->unit;
        $this->db->transStart();

        try {
            $drawn = $this->draw($material, $quantity, 'Print job ' . $job->job_number, $personId, $allowNegative);
        } catch (DomainException $e) {
            $this->db->transComplete();

            throw $e;
        }
        model(Printmaterialusage::class)->insert([
            'print_job_id' => $jobId, 'material_id' => $materialId, 'quantity_used' => $quantity, 'location_id' => $drawn['location_id'], 'stock_quantity' => $drawn['stock_quantity'],
            'unit_cost'    => (float) $material->unit_cost, 'total_cost' => round((float) $material->unit_cost * $quantity, 2),
            'expense_id'   => $drawn['expense'] > 0 ? $this->bookMaterialExpense($drawn['expense'], "{$material->name}: {$amount} (job {$job->job_number})", $personId) : null,
        ]);
        $this->record($jobId, 'material', $personId, "{$amount} {$material->name}");
        $this->db->transComplete();
        if ($this->db->transStatus() === false) {
            throw new DomainException(lang('Printjobs.material_invalid'));
        }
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
        if (! empty($job->assigned_to) && (int) $job->assigned_to !== $personId) {
            throw new DomainException('This job is assigned to ' . $this->personName((int) $job->assigned_to) . '. Assign it to someone else first.');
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

        $this->notifications->settle(self::link($id), $personId);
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
        if (in_array($status, [...Printjob::FINISHED_STATUSES, 'cancelled'], true)) {
            $this->notifications->settle(self::link($id));
        }
        $title = $status === 'ready' ? "Ready to collect: {$job->job_number}" : "{$job->job_number}: " . self::LABELS[$status];
        $this->tellSender($job, $personId, $title, $this->describe($job) . ($note !== '' ? " — {$note}" : ''));

        if ($job->assigned_to && (int) $job->assigned_to !== $personId && (int) $job->assigned_to !== (int) $job->sent_by) {
            $this->notifications->createNotification((int) $job->assigned_to, $title, 'Status changed to ' . self::LABELS[$status], 'job_status', '/printjobs/view/' . $id);
        }

        if ($job->status === 'ready') {
            $this->messageClient($job, 'job_ready');
        }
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
        $job      = $this->mustFind($id);
        $previous = (int) $job->assigned_to;
        if ($previous === max(0, $employeeId)) {
            return;
        }
        $this->assertMadeHere($job);
        if ($employeeId > 0) {
            $this->assertCanTakeJobs($employeeId);
        }
        $this->jobs->update($id, ['assigned_to' => $employeeId > 0 ? $employeeId : null]);
        $this->events->record($job, 'assigned', $personId, null, null, $employeeId > 0 ? 'To ' . $this->personName($employeeId) : 'Unassigned');

        if ($previous > 0) {
            $this->notifications->settle(self::link($id), $previous);
            if ($previous !== $personId) {
                $this->notifications->createNotification($previous, $job->job_number . ' is no longer yours', $employeeId > 0 ? 'It was given to ' . $this->personName($employeeId) . '.' : 'It was taken off your list.', 'job_status', self::link($id));
            }
        }
        if ($employeeId > 0) {
            $this->alertWorker($this->mustFind($id), $personId);
        }
    }

    /**
     * Remove a job, returning the stock it used and voiding the matching
     * expense, so stock and books stay in balance.
     */
    public function delete(int $id, int $personId): void
    {
        $job = $this->mustFind($id);
        if ((float) $job->paid_amount > 0) {
            throw new DomainException('This job is paid, so it cannot be deleted. Return the sale and cancel the job instead.');
        }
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
                $items = (float) ($usage->stock_quantity ?? $quantity);
                $itemQuantity->change_quantity($itemId, (int) $usage->location_id, $items);
                $this->logMovement($itemId, (int) $usage->location_id, $items, "Print job {$job->job_number} deleted", $personId);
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
            if ($job->status !== $before->status && $job->status === 'ready') {
                $this->messageClient($job, 'job_ready');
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
        $what   = trim((string) $job->material) !== '' ? $job->material : Printjob::typeLabel((string) $job->job_type);
        $method = trim((string) ($job->print_method ?? ''));

        return $job->quantity . ' × ' . $what . ($method === '' ? '' : " ({$method})");
    }

    /**
     * The alert that stays on the worker's screen until they answer it.
     */
    private function alertWorker(object $job, int $byPersonId): void
    {
        if ((int) $job->assigned_to === $byPersonId || in_array($job->status, [...Printjob::FINISHED_STATUSES, 'cancelled'], true)) {
            return;
        }
        $message = $this->describe($job)
            . ($job->deadline ? ', needed by ' . date('d M H:i', strtotime($job->deadline)) : '')
            . '. Given to you by ' . $this->personName($byPersonId) . '.';
        $this->notifications->createNotification((int) $job->assigned_to, ($job->priority === 'urgent' ? 'URGENT job for you: ' : 'New job for you: ') . $job->job_number, $message, Notification::ASSIGNED, self::link((int) $job->id));
    }

    private static function link(int $id): string
    {
        return '/printjobs/view/' . $id;
    }

    private function assertCanTakeJobs(int $employeeId): void
    {
        if (! Print_workload::canTakeJobs($employeeId)) {
            throw new DomainException($this->personName($employeeId) . ' has no access to print jobs, so they would never see it.');
        }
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

    /**
     * Prices and fees belong to the computer that took the order.
     */
    private function assertTakenHere(object $job): void
    {
        $link = $this->links->find((int) $job->id);
        if ($link !== null && (int) $link->is_origin === 0) {
            throw new DomainException("{$job->job_number} was taken at " . (model(Branch::class)->findByCode($link->peer_code)->name ?? $link->peer_code) . '. It is priced and paid there.');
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

    /**
     * WhatsApp the customer: the job is ready, or its design needs a change.
     */
    private function messageClient(object $job, string $kind, string $note = ''): bool
    {
        if (! Whatsapp::isSetUp() || ! $this->speaksForJob((int) $job->id)) {
            return false;
        }
        $client = empty($job->customer_id) ? null : model(Customer::class)->get_info((int) $job->customer_id);
        $phone  = Whatsapp::phone((string) $job->client_phone) !== '' ? (string) $job->client_phone : (string) ($client->phone_number ?? '');
        if (Whatsapp::phone($phone) === '') {
            return false;
        }
        $values = [trim((string) ($client->first_name ?? '')) ?: 'there', $job->job_number];
        (new Background_queue())->dispatch('whatsapp', ['phone' => $phone, 'kind' => $kind, 'values' => $note === '' ? $values : [...$values, $note]]);

        return true;
    }

    /**
     * Draw a job's estimated ink and media from stock and book one expense for
     * what came off the shop's shelves. Runs once per job, inside the status transaction.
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
        $used      = [];
        $fromShelf = 0.0;

        foreach ($lines as $line) {
            $material = model(Printmaterial::class)->find($line['material_id']);
            if ($material !== null) {
                $drawn = $this->draw($material, $line['qty'], "Print job {$job->job_number}: {$line['channel']}", $personId, true);
                $fromShelf += $drawn['expense'];
                $used[] = $line + $drawn;
            }
        }
        $fromShelf = round($fromShelf, 2);
        $expenseId = $fromShelf <= 0 ? null : $this->bookMaterialExpense(
            $fromShelf,
            sprintf('%s ink + media: %s m² @ %s%% coverage (job %s)', $estimate['process_name'], $trim((float) $estimate['area_m2'], 4), $trim((float) $estimate['coverage_pct'], 2), $job->job_number),
            $personId,
        );

        foreach ($used as $line) {
            model(Printmaterialusage::class)->insert([
                'print_job_id'   => (int) $job->id,
                'material_id'    => $line['material_id'],
                'quantity_used'  => $line['qty'],
                'location_id'    => $line['location_id'],
                'stock_quantity' => $line['stock_quantity'],
                'unit_cost'      => $line['unit_cost'],
                'total_cost'     => $line['cost'],
                'expense_id'     => $line['expense'] > 0 ? $expenseId : null,
                'channel'        => $line['channel'],
                'estimated_ml'   => $line['channel'] === 'substrate' ? null : $line['qty'],
                'source'         => 'process_estimate',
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
     * Shop stock the print shop used up. It is sold to nobody, so this is where its cost is counted.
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
