<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\BeamlinkSync;
use App\Libraries\Print_ink_estimator;
use App\Libraries\Print_performance;
use App\Libraries\Print_shop;
use App\Libraries\Sync\Job_links;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Machine;
use App\Models\Print_job_event;
use App\Models\Print_process;
use App\Models\Print_process_channel;
use App\Models\Printjob;
use App\Models\Printjobfile;
use App\Models\Printmaterial;
use App\Models\Printmaterialusage;
use App\Models\Printpricing;
use App\Models\Stock_location;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;

/**
 * Print Shop Module — full lifecycle matching BeamLink ERP.
 *
 * Dashboard (Kanban) → Job Detail (status pipeline) → Materials → Pricing
 */
class Printjobs extends Secure_Controller
{
    protected Printjob $printJob;
    protected Printjobfile $printJobFile;
    protected Printmaterial $printMaterial;
    protected Printpricing $printPricing;
    protected Print_process $printProcess;
    protected Customer $customer;
    protected Machine $machine;
    private Print_shop $printShop;

    /** Orders, prices and set-up. People who only print see their jobs, not these. */
    private const OFFICE_ONLY = [
        'new', 'edit', 'save', 'delete', 'assign', 'sync', 'estimate', 'quickAddClient', 'pricing', 'savePricing', 'deletePricing', 'processes', 'saveProcess', 'deleteProcess',
        'settings', 'saveSettings', 'saveMaterial', 'deleteMaterial', 'receiveMaterial',
    ];

    public function __construct()
    {
        parent::__construct('printjobs');
        if ($this->isPrintOperator && in_array(service('router')->methodName(), self::OFFICE_ONLY, true)) {
            throw new RedirectException(redirect()->to(base_url('printjobs'))->with('error', 'That is done by the till or a manager.'));
        }
        $this->printJob      = model(Printjob::class);
        $this->printJobFile  = model(Printjobfile::class);
        $this->printMaterial = model(Printmaterial::class);
        $this->printPricing  = model(Printpricing::class);
        $this->printProcess  = model(Print_process::class);
        $this->customer      = model(Customer::class);
        $this->machine       = model(Machine::class);
        $this->printShop     = new Print_shop();
    }

    /**
     * GET /printjobs — Kanban dashboard
     */
    public function index()
    {
        $data['title']          = lang('Printjobs.title');
        $data['status_counts']  = $this->printJob->getStatusCounts();
        $data['kanban']         = $this->printJob->getKanbanData();
        $activeJobs             = $this->printJob->getActiveJobs();
        $data['active_count']   = count($activeJobs);
        $data['pipeline_value'] = array_sum(array_column($activeJobs, 'total_cost'));
        $data['low_stock']      = $this->printMaterial->getLowStock();
        $data['customers']      = $this->customer->get_all()->getResult();
        $data['incoming']       = $this->printJob->getIncoming();
        $data['person_id']      = $this->personId();

        echo view('printjobs/index', $data);
    }

    /**
     * GET /printjobs/myjobs — An operator's own queue: everything assigned
     * to them, waiting to be worked, soonest deadline first.
     */
    public function myJobs()
    {
        $employeeInfo = $this->employee->get_logged_in_employee_info();

        $data['title']  = 'My Print Jobs';
        $data['jobs']   = $this->printJob->getAssignedToEmployee((int) $employeeInfo->person_id);
        $data['status_counts'] = $this->printJob->getStatusCounts();

        echo view('printjobs/my_jobs', $data);
    }

    /**
     * GET /printjobs/view/(:num) — Job detail with status pipeline
     */
    public function view(int $id = 0)
    {
        $data['job'] = $this->printJob->find($id);
        if (! $data['job']) {
            return redirect()->to('/printjobs');
        }

        $data['title']         = lang('Printjobs.job_number') . ' ' . $data['job']->job_number;
        $data['employees']     = $this->employee->get_all()->getResult();
        // So the assignment dropdown can flag who's actually available today
        // instead of a manager finding out only after handing someone a job.
        $data['on_leave_ids']  = model(\App\Models\Employee_leave::class)->getPersonIdsOnLeaveToday();
        $data['customer']  = ! empty($data['job']->customer_id)
            ? $this->customer->get_info((int) $data['job']->customer_id)
            : null;

        // Artwork/reference files — a design sent over WhatsApp, a customer's
        // own PDF, whatever the team needs on hand to actually run the job.
        $data['attachments'] = $this->printJobFile->getForJob($id);
        $data['may_change']  = $this->mayChangeOwn($data['job']);

        // Load material usage for this job
        $usageModel             = model(Printmaterialusage::class);
        $data['material_usage'] = $usageModel->getByJob($id);
        $data['events']         = model(Print_job_event::class)->getForJob($id);
        $data['link']           = (new Job_links(db_connect()))->find($id);
        $data['link_name']      = $data['link'] === null ? '' : (string) (model(Branch::class)->findByCode($data['link']->peer_code)->name ?? $data['link']->peer_code);
        $data['sender']         = $data['job']->sent_by ? $this->employee->get_info((int) $data['job']->sent_by) : null;

        // Process + ink estimate (recomputed live so it reflects current rates)
        $data['process']      = null;
        $data['ink_estimate'] = null;
        if (! empty($data['job']->process_id)) {
            $data['process']      = $this->printProcess->find((int) $data['job']->process_id);
            $data['ink_estimate'] = (new Print_ink_estimator())->estimate(
                (int) $data['job']->process_id,
                $data['job']->width_mm !== null ? (float) $data['job']->width_mm : null,
                $data['job']->height_mm !== null ? (float) $data['job']->height_mm : null,
                (float) ($data['job']->quantity ?: 1),
                $data['job']->coverage_pct !== null ? (float) $data['job']->coverage_pct : null,
                $data['job']->sheets !== null ? (int) $data['job']->sheets : null,
                ! empty($data['job']->material_id) ? (int) $data['job']->material_id : null,
                (float) ($data['job']->total_cost ?: 0) ?: null,
            );
        }

        // For materials linked to a POS item, show live stock at the main
        // location instead of the standalone print_materials counter.
        $materials     = $this->printMaterial->findAll();
        $itemQuantity  = model(Item_quantity::class);
        $mainLocation  = model(Stock_location::class)->get_main_location_id();
        foreach ($materials as $material) {
            $material->available = $material->item_id
                ? (float)$itemQuantity->get_item_quantity((int)$material->item_id, $mainLocation)->quantity
                : (float)$material->current_stock;
        }
        $data['materials'] = $materials;

        echo view('printjobs/view', $data);
    }

    /**
     * POST /printjobs/upload_file/(:num) — attach an artwork/reference file
     * (an image or PDF forwarded from WhatsApp, a customer's own file,
     * whatever the team needs on hand) to a job.
     */
    public function postUploadFile(int $jobId = 0): ResponseInterface
    {
        $page = '/printjobs/view/' . $jobId;
        if (! $this->printJob->find($jobId)) {
            return redirect()->to('/printjobs')->with('error', 'Print job not found.');
        }

        $kind   = $this->request->getPost('kind') === Printjobfile::READY ? Printjobfile::READY : Printjobfile::RAW;
        $files  = $this->request->getFileMultiple('attachments') ?? array_filter([$this->request->getFile('attachment')]);
        $result = $this->storeFiles($jobId, $files, $kind);
        if ($result['problems'] !== []) {
            return redirect()->to($page)->with('error', implode(' ', $result['problems']) . ($result['added'] > 0 ? " The other {$result['added']} were added." : ''));
        }

        return $result['added'] === 0
            ? redirect()->to($page)->with('error', 'Choose a file first.')
            : redirect()->to($page)->with('message', $result['added'] === 1 ? 'File added.' : $result['added'] . ' files added.');
    }

    /**
     * Keep the pictures and PDFs among the uploaded files.
     *
     * @param array<UploadedFile> $files
     *
     * @return array{added: int, problems: list<string>}
     */
    private function storeFiles(int $jobId, array $files, string $kind): array
    {
        $types     = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
        $uploadDir = PUBLIC_DATA . 'uploads/print_jobs/';
        $added     = 0;
        $problems  = [];
        if (! is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        foreach ($files as $file) {
            if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name    = mb_substr($file->getClientName(), 0, 255);
            $tooBig  = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->getSize() > Printjobfile::MAX_MB * 1024 * 1024;
            // Decided by what is in the file, not by what it is called.
            $type    = ! $tooBig && $file->isValid() ? $types[$file->getMimeType()] ?? null : null;
            $problem = match (true) {
                $tooBig            => "{$name} is larger than " . Printjobfile::MAX_MB . ' MB.',
                ! $file->isValid() => "{$name} did not arrive completely. Try again.",
                $type === null     => "{$name} is not a picture or a PDF.",
                default            => null,
            };
            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }
            $size   = $file->getSize();
            $stored = $jobId . '_' . bin2hex(random_bytes(6)) . '.' . $type;
            $file->move($uploadDir, $stored, true);
            $this->printJobFile->insert([
                'print_job_id' => $jobId, 'file_name' => $name, 'file_path' => 'uploads/print_jobs/' . $stored, 'file_type' => $type, 'kind' => $kind, 'file_size' => $size,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
            $this->printShop->record($jobId, 'file_added', $this->personId(), ($kind === Printjobfile::READY ? 'Ready to print: ' : 'Raw: ') . $name);
            $added++;
        }

        return ['added' => $added, 'problems' => $problems];
    }

    /**
     * GET /printjobs/download_file/(:num) — serves an attachment for
     * viewing/downloading, named after the file the team actually recognizes
     * rather than the randomized on-disk filename.
     */
    public function getDownloadFile(int $fileId = 0): ResponseInterface
    {
        $file = $this->printJobFile->find($fileId);
        if (! $file) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $fullPath = PUBLIC_DATA . $file->file_path;
        if (! is_file($fullPath)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $answer = $this->response->download($fullPath, null, true)->setFileName($file->file_name);

        return $this->request->getGet('show') === null ? $answer : $answer->inline();
    }

    /**
     * POST /printjobs/delete_file/(:num)
     */
    public function postDeleteFile(int $fileId = 0): ResponseInterface
    {
        $file = $this->printJobFile->find($fileId);
        if (! $file) {
            return redirect()->to('/printjobs')->with('error', 'File not found.');
        }

        $this->removeFile($file);
        $this->printShop->record((int) $file->print_job_id, 'file_removed', $this->personId(), $file->file_name);

        return redirect()->to('/printjobs/view/' . $file->print_job_id)->with('message', 'File removed.');
    }

    /**
     * GET /printjobs/mine and /printjobs/mine/(:num) — a job made in the print
     * shop itself, by someone who does not see prices.
     */
    public function mine(int $id = 0): ResponseInterface|string
    {
        $job = $id > 0 ? $this->printJob->find($id) : null;
        if ($id > 0 && ! $this->mayChangeOwn($job)) {
            return redirect()->to($job === null ? '/printjobs' : '/printjobs/view/' . $id)->with('error', 'This job can only be changed by the office now.');
        }

        return view('printjobs/my_form', ['title' => $job === null ? lang('Printjobs.new_job') : lang('Printjobs.edit_job') . ' ' . $job->job_number, 'job' => $job, 'machines' => $this->machine->getAvailable()]);
    }

    /**
     * POST /printjobs/mine and /printjobs/mine/(:num)
     */
    public function saveMine(int $id = 0): ResponseInterface
    {
        $job = $id > 0 ? $this->printJob->find($id) : null;
        if ($id > 0 && ! $this->mayChangeOwn($job)) {
            return redirect()->to($job === null ? '/printjobs' : '/printjobs/view/' . $id)->with('error', 'This job can only be changed by the office now.');
        }
        $back  = '/printjobs/mine' . ($id > 0 ? '/' . $id : '');
        $rules = [
            'job_type' => 'required|in_list[' . implode(',', Printjob::JOB_TYPES) . ']', 'quantity' => 'required|is_natural_no_zero|less_than_equal_to[1000000]',
            'notes'    => ['label' => 'What has to be done', 'rules' => 'required|max_length[5000]'], 'client_name' => 'permit_empty|max_length[120]', 'client_phone' => 'permit_empty|max_length[40]',
            'width_mm' => 'permit_empty|is_natural_no_zero|less_than_equal_to[1000000]', 'height_mm' => 'permit_empty|is_natural_no_zero|less_than_equal_to[1000000]', 'material' => 'permit_empty|max_length[100]',
            'finish'   => 'required|in_list[' . implode(',', Printjob::FINISHES) . ']', 'colors' => 'required|in_list[' . implode(',', Printjob::COLOR_MODES) . ']', 'machine' => 'permit_empty|max_length[100]',
            'priority' => 'required|in_list[' . implode(',', Print_shop::PRIORITIES) . ']', 'deadline' => 'permit_empty|valid_date',
            'difficulty' => ['label' => 'How hard is this job', 'rules' => 'required|is_natural_no_zero|less_than_equal_to[' . Print_shop::HARDEST . ']'],
        ];
        if (! $this->validate($rules)) {
            return redirect()->to($back)->withInput()->with('error', implode(' ', $this->validator->getErrors()));
        }

        $text  = fn (string $field): ?string => trim((string) $this->request->getPost($field)) ?: null;
        $input = [
            'job_type' => $text('job_type'), 'quantity' => (int) $text('quantity'), 'priority' => $text('priority'), 'notes' => $text('notes'), 'client_phone' => $text('client_phone'),
            'width_mm' => $text('width_mm'), 'height_mm' => $text('height_mm'), 'material' => $text('material'), 'finish' => $text('finish'), 'colors' => $text('colors'), 'machine' => $text('machine'),
            'deadline' => $text('deadline') === null ? null : date('Y-m-d H:i:s', strtotime($text('deadline'))),
        ];

        try {
            $difficulty = (int) $text('difficulty');
            if ($job !== null) {
                $this->printShop->setDifficulty($id, $difficulty, $this->personId());
                $this->printJob->update($id, $input);
                $this->printShop->record($id, 'edited', $this->personId());
                $this->printShop->queueErpUpdate($id);

                return redirect()->to('/printjobs/view/' . $id)->with('message', lang('Printjobs.saved'));
            }
            if ($text('client_name') !== null) {
                $input['notes'] = 'Customer: ' . $text('client_name') . "\n" . $input['notes'];
            }
            $id = (int) $this->printShop->create($input + ['difficulty' => $difficulty], $this->personId())->id;
            // Whoever makes a job here works on it, unless another computer does the printing.
            if ((new Job_links(db_connect()))->find($id) === null) {
                $this->printShop->accept($id, $this->personId());
            }
        } catch (DomainException $e) {
            return redirect()->to($back)->withInput()->with('error', $e->getMessage());
        }

        $problems = [];

        foreach (['raw_files' => Printjobfile::RAW, 'ready_files' => Printjobfile::READY] as $field => $kind) {
            $problems = [...$problems, ...$this->storeFiles($id, $this->request->getFileMultiple($field) ?? [], $kind)['problems']];
        }

        return $problems === []
            ? redirect()->to('/printjobs/view/' . $id)->with('message', 'Job created and put on your list.')
            : redirect()->to('/printjobs/view/' . $id)->with('error', 'The job was created. ' . implode(' ', $problems));
    }

    /**
     * Until the office has priced it, the person who made a job may correct it.
     */
    private function mayChangeOwn(?object $job): bool
    {
        return $job !== null && (int) $job->sent_by === $this->personId() && (float) $job->total_cost === 0.0 && $job->sale_id === null && ! in_array($job->status, ['collected', 'cancelled'], true);
    }

    /**
     * GET /printjobs/new — Create new print job
     */
    public function new()
    {
        $data['title']         = lang('Printjobs.new_job');
        $data['job']           = null;
        $data['employees']     = $this->employee->get_all()->getResult();
        $data['customers']     = $this->customer->get_all()->getResult();
        $data['pricing']       = $this->printPricing->getActive();
        $data['processes']     = $this->printProcess->getAllWithChannels();
        $data['substrates']    = $this->printMaterial->getSubstrates();
        $data['machines']      = $this->machine->getAvailable();
        $data['employee_info'] = $this->employee->get_logged_in_employee_info();

        echo view('printjobs/form', $data);
    }

    /**
     * GET /printjobs/edit/(:num) — Edit existing print job
     */
    public function edit(int $id = 0)
    {
        $data['job'] = $this->printJob->find($id);
        if (! $data['job']) {
            return redirect()->to('/printjobs');
        }

        $data['title']         = lang('Printjobs.edit_job') . ' #' . $data['job']->job_number;
        $data['employees']     = $this->employee->get_all()->getResult();
        $data['customers']     = $this->customer->get_all()->getResult();
        $data['pricing']       = $this->printPricing->getActive();
        $data['processes']     = $this->printProcess->getAllWithChannels();
        $data['substrates']    = $this->printMaterial->getSubstrates();
        $data['machines']      = $this->machine->getAvailable();
        $data['employee_info'] = $this->employee->get_logged_in_employee_info();

        echo view('printjobs/form', $data);
    }

    /**
     * POST /printjobs/save — Save new or update existing print job
     */
    public function save()
    {
        $id = (int) $this->request->getPost('id');

        $processId   = (int) ($this->request->getPost('process_id') ?: 0) ?: null;
        $widthMm     = (float) ($this->request->getPost('width_mm') ?: 0) ?: null;
        $heightMm    = (float) ($this->request->getPost('height_mm') ?: 0) ?: null;
        $quantity    = (int) ($this->request->getPost('quantity') ?: 1);
        $coveragePct = $this->request->getPost('coverage_pct');
        $coveragePct = ($coveragePct !== null && $coveragePct !== '') ? (float) $coveragePct : null;
        $sheets      = (int) ($this->request->getPost('sheets') ?: 0) ?: null;
        $substrateId = (int) ($this->request->getPost('substrate_material_id') ?: 0) ?: null;
        $totalCost   = (float) ($this->request->getPost('total_cost') ?: 0);

        $deadlineRaw = trim((string) $this->request->getPost('deadline'));
        $deadline    = $deadlineRaw === '' ? null : strtotime($deadlineRaw);

        $problem = match (true) {
            ! in_array($this->request->getPost('job_type'), Printjob::JOB_TYPES, true) => 'Choose a job type.',
            $quantity < 1                                                              => 'The quantity must be at least 1.',
            $totalCost < 0 || (float) $this->request->getPost('unit_cost') < 0         => 'Prices cannot be negative.',
            $deadline === false                                                        => 'Enter a valid deadline.',
            default                                                                    => null,
        };
        if ($problem !== null) {
            return redirect()->to($id > 0 ? '/printjobs/edit/' . $id : '/printjobs/new')->withInput()->with('error', $problem);
        }
        $deadline   = $deadline === null ? null : date('Y-m-d H:i:s', $deadline);
        $difficulty = (int) $this->request->getPost('difficulty');

        $input = [
            'job_type'    => $this->request->getPost('job_type'),
            'process_id'  => $processId,
            'quantity'    => $quantity,
            'width_mm'    => $widthMm !== null ? (int) $widthMm : null,
            'height_mm'   => $heightMm !== null ? (int) $heightMm : null,
            'coverage_pct' => $coveragePct,
            'sheets'      => $sheets,
            'material_id' => $substrateId,
            'material'    => $this->request->getPost('material'),
            'finish'      => $this->request->getPost('finish') ?: 'matte',
            'colors'      => $this->request->getPost('colors') ?: 'full_color',
            'machine'     => $this->request->getPost('machine') ?: null,
            'unit_cost'   => (float) ($this->request->getPost('unit_cost') ?: 0),
            'total_cost'  => $totalCost,
            'notes'       => $this->request->getPost('notes'),
            'customer_id'     => (int) ($this->request->getPost('customer_id') ?: 0) ?: null,
            'client_phone'    => $this->request->getPost('client_phone') ?: null,
            'assigned_to'     => (int) ($this->request->getPost('assigned_to') ?: 0) ?: null,
            'ticket_ref'  => $this->request->getPost('ticket_ref'),
            'deadline'    => $deadline,
        ];
        $priority = $this->request->getPost('priority');
        if (in_array($priority, Print_shop::PRIORITIES, true)) {
            $input['priority'] = $priority;
        }

        // Full cost estimate (ink + substrate + overhead + spoilage) and the
        // suggested price. The customer price is area x sell_rate (decision:
        // rate is the price); the cost figures drive margin only.
        if ($processId !== null) {
            $estimate = (new Print_ink_estimator())->estimate(
                $processId, $widthMm, $heightMm, (float) $quantity, $coveragePct, $sheets, $substrateId,
                $totalCost > 0 ? $totalCost : null
            );
            if ($estimate !== null) {
                $input['area_m2']       = $estimate['area_m2'];
                $input['coverage_pct']  = $estimate['coverage_pct'];
                $input['est_ink_ml']    = $estimate['total_ml'];
                $input['est_ink_cost']  = $estimate['total_ink_cost'];
                $input['substrate_m2']  = $estimate['substrate']['m2'] ?? null;
                $input['substrate_cost'] = $estimate['substrate_cost'];
                $input['overhead_cost'] = $estimate['overhead_cost'];
                $input['spoilage_cost'] = $estimate['spoilage_cost'];
                $input['est_total_cost'] = $estimate['total_cost'];

                // Fill the price from the estimate only when the operator left it
                // blank and the process actually has a sell rate configured.
                if ($totalCost <= 0 && $estimate['suggested_price'] > 0) {
                    $input['total_cost'] = $estimate['suggested_price'];
                    $input['unit_cost']  = $quantity > 0 ? round($estimate['suggested_price'] / $quantity, 2) : $estimate['suggested_price'];
                }
            }
        }

        try {
            if ($id > 0) {
                if (! $this->printJob->find($id)) {
                    return redirect()->to('/printjobs')->with('error', 'This print job no longer exists.');
                }
                if ($difficulty !== 0) {
                    $this->printShop->setDifficulty($id, $difficulty, $this->personId(), $this->isManager());
                }
                $this->printJob->update($id, $input);
                $this->printShop->record($id, 'edited', $this->personId());
                $this->printShop->queueErpUpdate($id);
            } else {
                if ($difficulty !== 0) {
                    $input['difficulty'] = $difficulty;
                }
                $id = (int) $this->printShop->create($input, $this->personId())->id;
            }
        } catch (DomainException $e) {
            return redirect()->to($id > 0 ? '/printjobs/edit/' . $id : '/printjobs/new')->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/view/' . $id)->with('message', lang('Printjobs.saved'));
    }

    /**
     * POST /printjobs/accept/(:num) — the print shop confirms it has the job
     */
    public function accept(int $id = 0): ResponseInterface
    {
        $difficulty = $this->request->getPost('difficulty');

        return $this->respond(fn () => $this->printShop->accept($id, $this->personId(), empty($difficulty) ? null : (int) $difficulty));
    }

    /**
     * POST /printjobs/difficulty/(:num) — say how hard a job is, 1 to 10
     */
    public function difficulty(int $id = 0): ResponseInterface
    {
        return $this->respond(fn () => $this->printShop->setDifficulty($id, (int) $this->request->getPost('difficulty'), $this->personId(), $this->isManager()));
    }

    /**
     * GET /printjobs/performance — who finished what. Managers (the "employees"
     * report permission) see everyone; a worker sees their own work.
     */
    public function performance(): string
    {
        $from    = $this->dateFrom('from', date('Y-m-01'));
        $to      = $this->dateFrom('to', date('Y-m-d'));
        $manager = $this->isManager();

        return view('printjobs/performance', [
            'title'         => $manager ? 'Print worker performance' : 'My performance',
            'from'          => $from,
            'to'            => $to,
            'sees_everyone' => $manager,
            'workers'       => (new Print_performance())->workers($from, $to, $manager ? null : $this->personId()),
        ]);
    }

    /**
     * GET /printjobs/incoming — jobs the till has sent that nobody accepted yet
     */
    public function incoming(): ResponseInterface
    {
        $jobs = $this->printJob->getIncoming();

        return $this->response->setJSON(['count' => count($jobs), 'ids' => array_map(static fn ($job) => (int) $job->id, $jobs), 'stamp' => $this->printJob->stamp()]);
    }

    /**
     * GET /printjobs/history — every action on every job
     */
    public function history(): string
    {
        $data = [
            'title' => 'Print job history',
            'from'  => $this->dateFrom('from', date('Y-m-d', strtotime('-30 days'))),
            'to'    => $this->dateFrom('to', date('Y-m-d')),
            'event' => (string) $this->request->getGet('event'),
            'term'  => trim((string) $this->request->getGet('q')),
        ];
        $data['events'] = model(Print_job_event::class)->search($data['from'], $data['to'], $data['event'], $data['term']);

        return view('printjobs/history', $data);
    }

    /**
     * POST /printjobs/update_status/(:num) — Change job status (Ajax)
     */
    public function updateStatus(int $id = 0): ResponseInterface
    {
        return $this->respond(fn () => $this->printShop->changeStatus(
            $id,
            (string) $this->request->getPost('status'),
            $this->personId(),
            trim((string) $this->request->getPost('note')),
            $this->request->getPost('from'),
        ));
    }

    /**
     * POST /printjobs/assign/(:num) — Assign to employee
     */
    public function assign(int $id = 0)
    {
        try {
            $this->printShop->assign($id, (int) $this->request->getPost('employee_id'), $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/printjobs')->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/view/' . $id)->with('message', lang('Printjobs.assigned'));
    }

    /**
     * POST /printjobs/add_material_usage/(:num) — Log material used for a job.
     *
     * If the material is linked to a POS item, the quantity is drawn from the
     * main stock location (item_quantities + inventory movement, exactly like a
     * sale) and an internal expense is booked against the "Print Dept -
     * Materials" category at the material's unit cost. Print-only materials
     * (no linked item) keep decrementing the standalone print_materials counter.
     */
    public function addMaterialUsage(int $jobId = 0)
    {
        $job = $this->printJob->find($jobId);
        if (! $job) {
            return redirect()->to('/printjobs')->with('error', lang('Printjobs.material_invalid'));
        }

        $materialId   = (int) $this->request->getPost('material_id');
        $quantity     = (float) $this->request->getPost('quantity_used');
        $allowNegative = (bool) $this->request->getPost('allow_negative');

        if ($materialId <= 0 || $quantity <= 0) {
            return redirect()->to('/printjobs/view/' . $jobId)->with('error', lang('Printjobs.material_invalid'));
        }

        $material = $this->printMaterial->find($materialId);
        if (! $material) {
            return redirect()->to('/printjobs/view/' . $jobId)->with('error', lang('Printjobs.material_invalid'));
        }

        $employeeId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        $itemId     = $material->item_id ? (int) $material->item_id : null;
        $unitCost   = (float) $material->unit_cost;
        $totalCost  = round($unitCost * $quantity, 2);
        $jobRef     = $job->job_number ?: ('#' . $jobId);

        $db = \Config\Database::connect();
        $db->transStart();

        $locationId = null;
        $expenseId  = null;

        if ($itemId !== null) {
            $itemQuantity = model(Item_quantity::class);
            $locationId   = model(Stock_location::class)->get_main_location_id();
            $onHand       = (float) $itemQuantity->get_item_quantity($itemId, $locationId)->quantity;

            if ($onHand - $quantity < 0 && ! $allowNegative) {
                $db->transComplete();

                return redirect()->to('/printjobs/view/' . $jobId)->with(
                    'error',
                    sprintf(lang('Printjobs.insufficient_stock'), esc($material->name), number_format($onHand, 2), esc($material->unit))
                );
            }

            $itemQuantity->change_quantity($itemId, $locationId, -$quantity);
            $this->printShop->logMovement($itemId, $locationId, -$quantity, 'Print job ' . $jobRef, $employeeId);

            // Internal transfer: reallocate the already-paid stock cost to the
            // print department. Flagged category keeps it out of P&L totals.
            if ($totalCost > 0) {
                $expenseId = $this->printShop->bookMaterialExpense(
                    $totalCost,
                    sprintf(
                        '%s — %s %s @ %s (job %s)',
                        $material->name,
                        rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.'),
                        $material->unit,
                        to_currency($unitCost),
                        $jobRef,
                    ),
                    $employeeId,
                );
            }
        } else {
            // Print-only consumable — legacy standalone counter.
            $this->printMaterial->deductStock($materialId, $quantity);
        }

        model(Printmaterialusage::class)->insert([
            'print_job_id'  => $jobId,
            'material_id'   => $materialId,
            'quantity_used' => $quantity,
            'location_id'   => $locationId,
            'unit_cost'     => $unitCost,
            'total_cost'    => $totalCost,
            'expense_id'    => $expenseId,
        ]);
        $this->printShop->record($jobId, 'material', $employeeId, "{$quantity} {$material->unit} {$material->name}");

        $db->transComplete();

        if ($db->transStatus() === false) {
            return redirect()->to('/printjobs/view/' . $jobId)->with('error', lang('Printjobs.material_invalid'));
        }

        return redirect()->to('/printjobs/view/' . $jobId)->with('message', lang('Printjobs.material_added'));
    }

    /**
     * POST /printjobs/delete/(:num)
     */
    public function delete(int $id = 0)
    {
        $files = $this->printJobFile->getForJob($id);

        try {
            $this->printShop->delete($id, $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/printjobs')->with('error', $e->getMessage());
        }

        foreach ($files as $file) {
            $this->removeFile($file);
        }

        return redirect()->to('/printjobs')->with('message', 'Print job deleted.');
    }

    private function dateFrom(string $field, string $default): string
    {
        $date = $this->request->getGet($field);

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? $date : $default;
    }

    private function isManager(): bool
    {
        return $this->employee->has_grant('reports_employees', $this->personId());
    }

    private function personId(): int
    {
        return (int) $this->session->get('person_id');
    }

    /**
     * Run a change and tell the browser how it went.
     */
    private function respond(callable $change): ResponseInterface
    {
        try {
            $change();

            return $this->response->setJSON(['success' => true]);
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    private function removeFile(object $file): void
    {
        $path = PUBLIC_DATA . $file->file_path;
        if ($file->file_path !== '' && is_file($path)) {
            unlink($path);
        }
        $this->printJobFile->delete($file->id);
        (new Job_links(db_connect()))->fileRemoved((int) $file->print_job_id, $file->uuid);
    }

    // ═══════════════════════════════════════════
    // MATERIALS INVENTORY
    // ═══════════════════════════════════════════

    /**
     * GET /printjobs/materials — Materials inventory
     */
    public function materials()
    {
        $data['title']      = lang('Printjobs.materials');
        $data['grouped']    = $this->printMaterial->getGroupedByCategory();
        $data['low_stock']  = $this->printMaterial->getLowStock();
        $data['categories'] = Printmaterial::CATEGORIES;
        $data['units']      = Printmaterial::UNITS;

        // POS items a material can be linked to, so consumption draws from the
        // same stock we sell.
        $data['pos_items'] = model(Item::class)->get_all(NEW_ENTRY)->getResult();

        echo view('printjobs/materials', $data);
    }

    /**
     * POST /printjobs/save_material — Create or update a material
     */
    public function saveMaterial()
    {
        $id = (int) $this->request->getPost('id');

        $input = [
            'name'          => $this->request->getPost('name'),
            'sku'           => $this->request->getPost('sku'),
            'category'      => $this->request->getPost('category') ?: 'other',
            'unit'          => $this->request->getPost('unit') ?: 'sheet',
            'current_stock' => (float) ($this->request->getPost('current_stock') ?: 0),
            'reorder_level' => (float) ($this->request->getPost('reorder_level') ?: 10),
            'unit_cost'     => (float) ($this->request->getPost('unit_cost') ?: 0),
            'supplier'      => $this->request->getPost('supplier'),
            'item_id'       => (int) ($this->request->getPost('item_id') ?: 0) ?: null,
        ];

        if ($id > 0) {
            $this->printMaterial->update($id, $input);
        } else {
            $this->printMaterial->insert($input);
        }

        return redirect()->to('/printjobs/materials')->with('message', lang('Printjobs.material_saved'));
    }

    /**
     * POST /printjobs/delete_material/(:num)
     */
    public function deleteMaterial(int $id = 0)
    {
        $this->printMaterial->delete($id);

        return redirect()->to('/printjobs/materials')->with('message', 'Material deleted.');
    }

    /**
     * POST /printjobs/receive_material/(:num) — record a delivery/stock
     * intake without having to re-enter the whole material record.
     */
    public function receiveMaterial(int $id = 0)
    {
        $quantity = (float) ($this->request->getPost('quantity_received') ?: 0);
        $unitCost = $this->request->getPost('unit_cost');
        $supplier = $this->request->getPost('supplier');

        if ($quantity <= 0) {
            return redirect()->to('/printjobs/materials')->with('error', 'Enter a quantity received greater than zero.');
        }

        $this->printMaterial->receiveStock(
            $id,
            $quantity,
            $unitCost !== null && $unitCost !== '' ? (float) $unitCost : null,
            $supplier ?: null,
        );

        return redirect()->to('/printjobs/materials')->with('message', 'Stock received.');
    }

    // ═══════════════════════════════════════════
    // PRICING
    // ═══════════════════════════════════════════

    /**
     * GET /printjobs/pricing — Price list management
     */
    public function pricing()
    {
        $data['title']     = lang('Printjobs.pricing');
        $data['grouped']   = $this->printPricing->getGroupedByType();
        $data['job_types'] = Printjob::JOB_TYPES;

        echo view('printjobs/pricing', $data);
    }

    /**
     * POST /printjobs/save_pricing — Create or update pricing entry
     */
    public function savePricing()
    {
        $id = (int) $this->request->getPost('id');

        $input = [
            'name'             => $this->request->getPost('name'),
            'job_type'         => $this->request->getPost('job_type'),
            'material'         => $this->request->getPost('material'),
            'size_description' => $this->request->getPost('size_description'),
            'min_quantity'     => (int) ($this->request->getPost('min_quantity') ?: 1),
            'price_per_unit'   => (float) ($this->request->getPost('price_per_unit') ?: 0),
            'setup_fee'        => (float) ($this->request->getPost('setup_fee') ?: 0),
            'currency'         => $this->request->getPost('currency') ?: 'USD',
            'is_active'        => 1,
        ];

        if ($id > 0) {
            $this->printPricing->update($id, $input);
        } else {
            $this->printPricing->insert($input);
        }

        return redirect()->to('/printjobs/pricing')->with('message', lang('Printjobs.pricing_saved'));
    }

    /**
     * POST /printjobs/delete_pricing/(:num)
     */
    public function deletePricing(int $id = 0)
    {
        $this->printPricing->delete($id);

        return redirect()->to('/printjobs/pricing')->with('message', 'Pricing entry deleted.');
    }

    /**
     * GET /printjobs/sync — Pull all jobs from Vercel ERP into local DB
     */
    public function sync()
    {
        $counts = $this->printJob->pullAndUpsertFromErp(new BeamlinkSync());

        if ($counts === null) {
            return redirect()->to('/printjobs')->with('error', 'Sync failed: could not reach BeamLink ERP');
        }

        return redirect()->to('/printjobs')->with(
            'message',
            "Sync complete: {$counts['imported']} imported, {$counts['updated']} updated, {$counts['skipped']} unchanged",
        );
    }

    // ═══════════════════════════════════════════
    // INK ESTIMATE / CONSUMPTION
    // ═══════════════════════════════════════════

    /**
     * POST /printjobs/estimate — live ink + suggested-price estimate for the
     * job form (Ajax). Body: process_id, width_mm, height_mm, quantity,
     * coverage_pct, sheets.
     */
    public function estimate()
    {
        $processId = (int) $this->request->getPost('process_id');
        if ($processId <= 0) {
            return $this->response->setJSON(['success' => false, 'message' => 'No process selected']);
        }

        $coverage = $this->request->getPost('coverage_pct');
        $charged  = $this->request->getPost('charged_price');

        $result = (new Print_ink_estimator())->estimate(
            $processId,
            (float) ($this->request->getPost('width_mm') ?: 0) ?: null,
            (float) ($this->request->getPost('height_mm') ?: 0) ?: null,
            (float) ($this->request->getPost('quantity') ?: 1),
            ($coverage !== null && $coverage !== '') ? (float) $coverage : null,
            (int) ($this->request->getPost('sheets') ?: 0) ?: null,
            (int) ($this->request->getPost('substrate_material_id') ?: 0) ?: null,
            ($charged !== null && $charged !== '') ? (float) $charged : null,
        );

        if ($result === null) {
            return $this->response->setJSON(['success' => false, 'message' => 'Unknown process']);
        }

        return $this->response->setJSON(['success' => true, 'estimate' => $result]);
    }

    // ═══════════════════════════════════════════
    // PROCESS TYPES (DTF / UV / Xerox / Eco-solvent)
    // ═══════════════════════════════════════════

    /**
     * GET /printjobs/processes — process types + per-channel ink rates.
     */
    public function processes()
    {
        $data['title']    = lang('Printjobs.processes');
        $list             = $this->printProcess->orderBy('name', 'ASC')->findAll();
        $channelModel     = model(Print_process_channel::class);
        foreach ($list as $p) {
            $p->channels = $channelModel->getForProcess((int) $p->id);
        }
        $data['processes']     = $list;
        $data['pricing_bases'] = Print_process::PRICING_BASES;
        $data['channels']      = Print_process_channel::CHANNELS;
        $data['materials']     = $this->printMaterial->findAll();
        $data['shop_defaults'] = Print_process::effectiveEconomics(null);

        echo view('printjobs/processes', $data);
    }

    /**
     * GET /printjobs/settings — shop-wide print economics defaults.
     */
    public function settings()
    {
        $s = config(\Config\OSPOS::class)->settings;
        $data['title']    = lang('Printjobs.settings');
        $data['settings'] = [
            'print_overhead_per_sqm'  => $s['print_overhead_per_sqm'] ?? '0',
            'print_overhead_per_job'  => $s['print_overhead_per_job'] ?? '0',
            'print_overhead_pct'      => $s['print_overhead_pct'] ?? '0',
            'print_spoilage_pct'      => $s['print_spoilage_pct'] ?? '5',
            'print_target_margin_pct' => $s['print_target_margin_pct'] ?? '0',
        ];

        echo view('printjobs/settings', $data);
    }

    /**
     * POST /printjobs/save_settings
     */
    public function saveSettings()
    {
        $save = [];
        foreach ([
            'print_overhead_per_sqm', 'print_overhead_per_job', 'print_overhead_pct',
            'print_spoilage_pct', 'print_target_margin_pct',
        ] as $key) {
            $save[$key] = (string) (float) ($this->request->getPost($key) ?: 0);
        }

        model(\App\Models\Appconfig::class)->batch_save($save);

        return redirect()->to('/printjobs/settings')->with('message', lang('Printjobs.settings_saved'));
    }

    /**
     * POST /printjobs/save_process — create/update a process and its channels.
     * Channel rows come as parallel arrays: channel[], material_id[], ml_per_sqm[].
     */
    public function saveProcess()
    {
        $id = (int) $this->request->getPost('id');

        $name = trim((string) $this->request->getPost('name'));
        $code = trim((string) ($this->request->getPost('code') ?: $name));
        $code = strtolower(preg_replace('/[^a-z0-9]+/i', '', $code)) ?: ('proc' . time());

        $input = [
            'name'                 => $name,
            'code'                 => $code,
            'pricing_basis'        => array_key_exists($this->request->getPost('pricing_basis'), Print_process::PRICING_BASES)
                ? $this->request->getPost('pricing_basis') : 'per_sqm',
            'sell_rate'            => parse_decimals($this->request->getPost('sell_rate') ?? '0'),
            'min_charge'           => parse_decimals($this->request->getPost('min_charge') ?? '0'),
            'setup_fee'            => parse_decimals($this->request->getPost('setup_fee') ?? '0'),
            'waste_pct'            => (float) ($this->request->getPost('waste_pct') ?: 0),
            'default_coverage_pct' => (float) ($this->request->getPost('default_coverage_pct') ?: 70),
            'sheet_area_m2'        => ($v = $this->request->getPost('sheet_area_m2')) !== null && $v !== '' ? (float) $v : null,
            'currency'             => $this->request->getPost('currency') ?: 'USD',
            'is_active'            => $this->request->getPost('is_active') !== null ? 1 : 0,
            // Economic overrides — blank means "inherit the shop default".
            'overhead_per_sqm'    => ($v = $this->request->getPost('overhead_per_sqm')) !== null && $v !== '' ? (float) $v : null,
            'overhead_per_job'    => ($v = $this->request->getPost('overhead_per_job')) !== null && $v !== '' ? (float) $v : null,
            'overhead_pct'        => ($v = $this->request->getPost('overhead_pct')) !== null && $v !== '' ? (float) $v : null,
            'spoilage_pct'        => ($v = $this->request->getPost('spoilage_pct')) !== null && $v !== '' ? (float) $v : null,
            'target_margin_pct'   => ($v = $this->request->getPost('target_margin_pct')) !== null && $v !== '' ? (float) $v : null,
        ];

        if ($id > 0) {
            $this->printProcess->update($id, $input);
        } else {
            $id = (int) $this->printProcess->insert($input, true);
        }

        // Rebuild channel rows from scratch — simplest reconciliation.
        $channelModel = model(Print_process_channel::class);
        $channelModel->deleteForProcess($id);

        $chNames   = (array) $this->request->getPost('channel');
        $chMats    = (array) $this->request->getPost('material_id');
        $chRates   = (array) $this->request->getPost('ml_per_sqm');
        foreach ($chNames as $i => $chName) {
            $chName = trim((string) $chName);
            if ($chName === '') {
                continue;
            }
            $channelModel->insert([
                'process_id'  => $id,
                'channel'     => $chName,
                'material_id' => ! empty($chMats[$i]) ? (int) $chMats[$i] : null,
                'ml_per_sqm'  => (float) ($chRates[$i] ?? 0),
            ]);
        }

        return redirect()->to('/printjobs/processes')->with('message', lang('Printjobs.process_saved'));
    }

    /**
     * POST /printjobs/delete_process/(:num)
     */
    public function deleteProcess(int $id = 0)
    {
        model(Print_process_channel::class)->deleteForProcess($id);
        $this->printProcess->delete($id);

        return redirect()->to('/printjobs/processes')->with('message', lang('Printjobs.process_deleted'));
    }

    /**
     * POST /printjobs/quick_add_client — Quickly create an Individual or Corporate
     * customer right from the Create Print Job screen and return JSON so the
     * dropdown selects it immediately without losing form state.
     */
    public function quickAddClient()
    {
        $customerType = $this->request->getPost('customer_type') === 'corporate' ? 'corporate' : 'individual';
        $companyName  = trim((string) $this->request->getPost('company_name'));
        $firstName    = trim((string) $this->request->getPost('first_name'));
        $lastName     = trim((string) $this->request->getPost('last_name'));
        $phoneNumber  = trim((string) $this->request->getPost('phone_number'));
        $email        = strtolower(trim((string) $this->request->getPost('email', FILTER_SANITIZE_EMAIL)));
        $address1     = trim((string) $this->request->getPost('address_1'));
        $taxId        = trim((string) $this->request->getPost('tax_id'));

        if ($customerType === 'corporate') {
            if ($companyName === '') {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Company name is required for corporate clients.',
                ]);
            }
            if ($firstName === '') {
                $firstName = $companyName;
            }
        } else {
            if ($firstName === '') {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'First name is required for individual clients.',
                ]);
            }
        }

        $personData = [
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'gender'       => null,
            'email'        => $email,
            'phone_number' => $phoneNumber,
            'address_1'    => $address1,
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ];

        $employeeInfo = $this->employee->get_logged_in_employee_info();
        $customerData = [
            'consent'           => 1,
            'customer_type'     => $customerType,
            'account_number'    => null,
            'tax_id'            => $taxId,
            'company_name'      => $companyName !== '' ? $companyName : null,
            'discount'          => 0.00,
            'discount_type'     => PERCENT,
            'package_id'        => null,
            'taxable'           => 1,
            'date'              => date('Y-m-d H:i:s'),
            'employee_id'       => $employeeInfo ? (int) $employeeInfo->person_id : 1,
            'sales_tax_code_id' => null,
        ];

        if (! $this->customer->save_customer($personData, $customerData, NEW_ENTRY)) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Could not save client. Please check details and try again.',
            ]);
        }

        $personId = (int) ($customerData['person_id'] ?? 0);
        $contactName = trim($firstName . ' ' . $lastName);
        if ($customerType === 'corporate' && $companyName !== '') {
            $label = ($contactName !== '' && strcasecmp($contactName, $companyName) !== 0)
                ? "{$companyName} ({$contactName})"
                : $companyName;
        } else {
            $label = $contactName;
        }

        return $this->response->setJSON([
            'success'  => true,
            'message'  => 'Client added successfully.',
            'customer' => [
                'person_id'     => $personId,
                'label'         => $label,
                'phone_number'  => $phoneNumber,
                'customer_type' => $customerType,
            ],
            'csrf_hash' => csrf_hash(),
        ]);
    }
}
