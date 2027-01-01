<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\BeamlinkSync;
use App\Libraries\Print_ink_estimator;
use App\Libraries\Print_job_files;
use App\Libraries\Print_performance;
use App\Libraries\Print_prices;
use App\Libraries\Print_shop;
use App\Libraries\Print_ticket;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Print_workload;
use App\Libraries\Sync\Job_links;
use App\Models\Appconfig;
use App\Models\Branch;
use App\Models\Customer;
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
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\RedirectResponse;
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

    private const CLIENTS_PER_PAGE = 50;

    /** Orders, prices and set-up. People who only print see their jobs, not these. */
    private const OFFICE_ONLY = [
        'new', 'edit', 'save', 'delete', 'assign', 'sync', 'estimate', 'quickAddClient', 'pricing', 'savePricing', 'deletePricing', 'saveRounding', 'processes', 'saveProcess', 'deleteProcess',
        'settings', 'saveSettings', 'deleteMaterial', 'answerDesign', 'difficulty', 'performance',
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
        $data['board']          = $this->printJob->getBoard();
        $data['day']            = $this->printJob->getDay();
        $activeJobs             = $this->printJob->getActiveJobs();
        $data['pipeline_value'] = array_sum(array_column($activeJobs, 'total_cost'));
        $data['low_stock']      = $this->printMaterial->getLowStock();
        $data['names']          = $this->printJob->names(array_merge(...array_merge(...array_map(array_values(...), array_values($data['board'])))));
        $data['incoming']       = $this->printJob->getIncoming();
        $data['person_id']      = $this->personId();
        $data['sees_performance'] = $this->isManager();
        $data['workers']        = $this->isPrintOperator ? [] : (new Print_workload())->people();

        echo view('printjobs/index', $data);
    }

    /**
     * GET /printjobs/myjobs: somebody's own work. What is still to do in the
     * order of the steps, then what they finished.
     */
    public function myJobs()
    {
        $employeeInfo = $this->employee->get_logged_in_employee_info();

        $data['title']            = 'My Print Jobs';
        $data['person_id']        = (int) $employeeInfo->person_id;
        $data['sees_performance'] = $this->isManager();
        $toDo                     = $this->printJob->getToDo((int) $employeeInfo->person_id);
        $isToday                  = static fn (object $job): bool => $job->created_at >= date('Y-m-d 00:00:00');
        $data['today']            = array_values(array_filter($toDo, $isToday));
        $data['backlog']          = array_values(array_filter($toDo, static fn (object $job): bool => ! $isToday($job)));
        $data['finished']         = $this->printJob->getFinished((int) $employeeInfo->person_id, date('Y-m-d'), date('Y-m-d'));
        $data['uncollected']      = $this->printJob->getFinished((int) $employeeInfo->person_id, null, date('Y-m-d', strtotime('-1 day')), true);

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
        $data['workers']       = $this->isPrintOperator ? [] : (new Print_workload())->people();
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
        $data['ticket']         = Print_ticket::text($data['job'], $this->clientName($data['job']));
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

        // For materials backed by a shop item, what the shop could still give
        // counts too.
        $materials     = $this->printMaterial->orderBy('name', 'ASC')->findAll();
        $itemQuantity  = model(Item_quantity::class);
        $mainLocation  = model(Stock_location::class)->get_main_location_id();
        foreach ($materials as $material) {
            $material->available = $material->item_id
                ? max((float) $material->current_stock, (float) $itemQuantity->get_item_quantity((int) $material->item_id, $mainLocation)->quantity * (float) $material->per_item)
                : (float) $material->current_stock;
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
        $result = (new Print_job_files())->store($jobId, $files, $kind, $this->personId());
        if ($result['problems'] !== []) {
            return redirect()->to($page)->with('error', implode(' ', $result['problems']) . ($result['added'] > 0 ? " The other {$result['added']} were added." : ''));
        }

        return $result['added'] === 0
            ? redirect()->to($page)->with('error', 'Choose a file first.')
            : redirect()->to($page)->with('message', $result['added'] === 1 ? 'File added.' : $result['added'] . ' files added.');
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

        return view('printjobs/my_form', ['title' => $job === null ? lang('Printjobs.new_job') : lang('Printjobs.edit_job') . ' ' . $job->job_number, 'job' => $job, 'machines' => $this->machine->getAvailable(), 'material_list' => $this->printMaterial->orderBy('name', 'ASC')->findAll(),
            'client' => $this->client((int) (old('customer_id') ?? $job->customer_id ?? $this->request->getGet('client')))]);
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
            'width_mm' => 'permit_empty|is_natural_no_zero|less_than_equal_to[1000000]', 'height_mm' => 'permit_empty|is_natural_no_zero|less_than_equal_to[1000000]', 'material' => 'permit_empty|max_length[100]', 'print_method' => 'permit_empty|max_length[60]',
            'finish'   => 'required|in_list[' . implode(',', Printjob::FINISHES) . ']', 'colors' => 'required|in_list[' . implode(',', Printjob::COLOR_MODES) . ']', 'machine' => 'permit_empty|max_length[100]',
            'priority' => 'required|in_list[' . implode(',', Print_shop::PRIORITIES) . ']', 'deadline' => 'permit_empty|valid_date',
        ];
        if (! $this->validate($rules)) {
            return redirect()->to($back)->withInput()->with('error', implode(' ', $this->validator->getErrors()));
        }

        $text  = fn (string $field): ?string => trim((string) $this->request->getPost($field)) ?: null;
        $input = [
            'job_type' => $text('job_type'), 'quantity' => (int) $text('quantity'), 'priority' => $text('priority'), 'notes' => $text('notes'), 'client_phone' => $text('client_phone'),
            'width_mm' => $text('width_mm'), 'height_mm' => $text('height_mm'), 'material' => $text('material'), 'print_method' => $text('print_method'), 'finish' => $text('finish'), 'colors' => $text('colors'), 'machine' => $text('machine'),
            'deadline' => $text('deadline') === null ? null : date('Y-m-d H:i:s', strtotime($text('deadline'))),
        ];
        $missing = (new Print_prices())->missingMethod($input);
        if ($missing !== null) {
            return redirect()->to($back)->withInput()->with('error', $missing);
        }
        $client = $this->client((int) $text('customer_id'));
        if ($client !== null) {
            $input['customer_id'] = (int) $client->person_id;
            $input['client_phone'] ??= trim((string) $client->phone_number) ?: null;
        }

        try {
            if ($job !== null) {
                $this->printJob->update($id, $input);
                $this->printShop->reprice($id);
                $this->printShop->record($id, 'edited', $this->personId());
                $this->printShop->queueErpUpdate($id);

                return redirect()->to('/printjobs/view/' . $id)->with('message', lang('Printjobs.saved'));
            }
            if ($client === null && $text('client_name') !== null && $this->request->getPost('save_client') !== null) {
                $input['customer_id'] = $this->addClient(['first_name' => $text('client_name'), 'phone_number' => (string) $text('client_phone')]);
            } elseif ($client === null && $text('client_name') !== null) {
                $input['notes'] = 'Customer: ' . $text('client_name') . "\n" . $input['notes'];
            }
            $id = (int) $this->printShop->create($input, $this->personId())->id;
            // Whoever makes a job here works on it, unless another computer does the printing.
            if ((new Job_links(db_connect()))->find($id) === null) {
                $this->printShop->accept($id, $this->personId());
            }
        } catch (DomainException $e) {
            return redirect()->to($back)->withInput()->with('error', $e->getMessage());
        }

        $problems = [];
        $message  = 'Job created and put on your list. Give the customer the reference ' . $this->printJob->find($id)->job_number . ' to pay at the till.';

        foreach (['raw_files' => Printjobfile::RAW, 'ready_files' => Printjobfile::READY] as $field => $kind) {
            $problems = [...$problems, ...(new Print_job_files())->store($id, $this->request->getFileMultiple($field) ?? [], $kind, $this->personId())['problems']];
        }

        return $problems === []
            ? redirect()->to('/printjobs/view/' . $id)->with('message', $message)
            : redirect()->to('/printjobs/view/' . $id)->with('error', $message . ' ' . implode(' ', $problems));
    }

    /**
     * GET /printjobs/clients: who the print shop works for. Names and contact
     * details only; discounts, balances and laybys stay with the office.
     */
    public function clients(): string
    {
        $search = trim((string) $this->request->getGet('q'));
        $page   = max(1, (int) $this->request->getGet('page'));
        $total  = (int) $this->customer->search($search, 0, 0, 'last_name', 'asc', true);

        return view('printjobs/clients', [
            'title' => lang('Module.print_clients'), 'search' => $search, 'page' => $page, 'pages' => (int) ceil($total / self::CLIENTS_PER_PAGE), 'total' => $total,
            'clients' => $this->customer->search($search, self::CLIENTS_PER_PAGE, ($page - 1) * self::CLIENTS_PER_PAGE, 'first_name')->getResult(),
        ]);
    }

    /**
     * GET /printjobs/client_search?term=
     */
    public function clientSearch(): ResponseInterface
    {
        $term = trim((string) $this->request->getGet('term'));

        return $this->response->setJSON($term === '' ? [] : $this->customer->get_search_suggestions($term, 15));
    }

    /**
     * POST /printjobs/clients and /printjobs/clients/(:num)
     */
    public function saveClient(int $id = 0): ResponseInterface
    {
        $rules = ['first_name' => ['label' => 'First name', 'rules' => 'required|max_length[255]'], 'last_name' => 'permit_empty|max_length[255]', 'phone_number' => 'permit_empty|max_length[40]',
            'email' => 'permit_empty|valid_email|max_length[255]', 'company_name' => 'permit_empty|max_length[255]', 'address_1' => 'permit_empty|max_length[255]'];
        if (! $this->validate($rules)) {
            return redirect()->to('/printjobs/clients')->with('error', implode(' ', $this->validator->getErrors()));
        }
        $details = array_map(fn (string $field): string => trim((string) $this->request->getPost($field)), array_combine(array_keys($rules), array_keys($rules)));

        try {
            if ($id === 0) {
                $this->addClient($details);
            } elseif ($this->client($id) === null) {
                throw new DomainException('That client is not in the system any more.');
            } else {
                $company = ['company_name' => $details['company_name'] ?: null];
                unset($details['company_name']);
                if (! $this->customer->save_customer($details, $company, $id)) {
                    throw new DomainException('The client could not be saved. Try again.');
                }
            }
        } catch (DomainException $e) {
            return redirect()->to('/printjobs/clients')->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/clients?q=' . rawurlencode($details['first_name']))->with('message', 'Client saved.');
    }

    private function client(int $id): ?object
    {
        $client = $id > 0 && $this->customer->exists($id) ? $this->customer->get_info($id) : null;

        return $client === null || (int) $client->deleted === 1 ? null : $client;
    }

    /**
     * @param array<string, string> $details
     *
     * @throws DomainException when it could not be saved
     */
    private function addClient(array $details): int
    {
        $company = $details['company_name'] ?? '';
        unset($details['company_name']);
        $person   = $details + ['last_name' => '', 'gender' => null, 'email' => '', 'phone_number' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        $customer = ['consent' => 1, 'customer_type' => $company === '' ? 'individual' : 'corporate', 'account_number' => null, 'tax_id' => '', 'company_name' => $company ?: null, 'discount' => 0.00,
            'discount_type' => PERCENT, 'package_id' => null, 'taxable' => 1, 'date' => date('Y-m-d H:i:s'), 'employee_id' => $this->personId(), 'sales_tax_code_id' => null];
        if (! $this->customer->save_customer($person, $customer)) {
            throw new DomainException('The client could not be saved. Try again.');
        }

        return (int) $customer['person_id'];
    }

    /**
     * Until it is paid or the office has set the price, the person who made a job may correct it. The price follows from the price list.
     */
    private function mayChangeOwn(?object $job): bool
    {
        return $job !== null && (int) $job->sent_by === $this->personId() && $job->price_source !== 'manual' && ($job->price_source === 'list' || ! Printjob::hasPrice($job)) && (float) $job->paid_amount === 0.0 && $job->sale_id === null && ! in_array($job->status, ['collected', 'cancelled'], true);
    }

    /**
     * GET /printjobs/new — Create new print job
     */
    public function new()
    {
        $data['title']         = lang('Printjobs.new_job');
        $data['job']           = null;
        $data['workers']       = (new Print_workload())->people();
        $data['client']        = $this->client((int) (old('customer_id') ?? $data['job']->customer_id ?? 0));
        $data['pricing']       = $this->printPricing->getActive();
        $data['processes']     = $this->printProcess->getAllWithChannels();
        $data['substrates']    = $this->printMaterial->getSubstrates();
        $data['machines']      = $this->machine->getAvailable();
        $data['material_list'] = $this->printMaterial->orderBy('name', 'ASC')->findAll();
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
        $data['workers']       = (new Print_workload())->people();
        $data['client']        = $this->client((int) (old('customer_id') ?? $data['job']->customer_id ?? 0));
        $data['pricing']       = $this->printPricing->getActive();
        $data['processes']     = $this->printProcess->getAllWithChannels();
        $data['substrates']    = $this->printMaterial->getSubstrates();
        $data['machines']      = $this->machine->getAvailable();
        $data['material_list'] = $this->printMaterial->orderBy('name', 'ASC')->findAll();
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
        $before     = $id > 0 ? $this->printJob->find($id) : null;
        $source     = $totalCost > 0 ? 'manual' : '';
        $quote      = (new Print_prices())->quote((string) $this->request->getPost('job_type'), (string) $this->request->getPost('material'), $widthMm, $heightMm, $quantity, (string) $this->request->getPost('print_method'));
        // Left empty or never touched: the price list decides.
        if ($quote['total'] > 0 && ($totalCost <= 0 || $this->request->getPost('price_auto') === '1')) {
            $totalCost = $quote['total'];
            $source    = 'list';
        }
        $customerId = (int) ($this->request->getPost('customer_id') ?: 0) ?: null;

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
            'print_method' => mb_substr(trim((string) ($quote['method'] ?: $this->request->getPost('print_method'))), 0, 60) ?: null,
            'finish'      => in_array($this->request->getPost('finish'), Printjob::FINISHES, true) ? $this->request->getPost('finish') : 'none',
            'colors'      => $this->request->getPost('colors') ?: 'full_color',
            'machine'     => $this->request->getPost('machine') ?: ($quote['machine'] ?: null),
            'unit_cost'   => $source === 'list' ? $quote['unit'] : (float) ($this->request->getPost('unit_cost') ?: 0),
            'total_cost'  => $totalCost,
            'price_source' => $source,
            'price_note'   => $source === 'list' ? $quote['note'] : null,
            'notes'       => $this->request->getPost('notes'),
            'customer_id'     => $customerId,
            'client_phone'    => $this->request->getPost('client_phone') ?: (trim((string) $this->client((int) $customerId)?->phone_number) ?: null),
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
                    $input['price_source'] = 'manual';
                    $input['total_cost'] = Print_prices::rounded((float) $estimate['suggested_price']);
                    $input['unit_cost']  = round($input['total_cost'] / $quantity, 2);
                }
            }
        }

        // The form shows the printing only; what the till agreed for design work is added again.
        $input['total_cost'] = round($input['total_cost'] + (float) ($before->design_fee ?? 0), 2);

        try {
            if ($id > 0) {
                if ($before === null) {
                    return redirect()->to('/printjobs')->with('error', 'This print job no longer exists.');
                }
                if ($difficulty !== 0) {
                    $this->printShop->setDifficulty($id, $difficulty, $this->personId(), $this->isManager());
                }
                $this->printShop->assign($id, (int) $input['assigned_to'], $this->personId());
                unset($input['assigned_to']);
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
        return $this->respond(fn () => $this->printShop->accept($id, $this->personId()));
    }

    /**
     * POST /printjobs/difficulty/(:num) — say how hard a job is, 1 to 10
     */
    public function difficulty(int $id = 0): ResponseInterface
    {
        return $this->respond(fn () => $this->printShop->setDifficulty($id, (int) $this->request->getPost('difficulty'), $this->personId(), $this->isManager()));
    }

    /**
     * GET /printjobs/performance — who finished what. Only for managers (the
     * "employees" report permission).
     */
    public function performance(): RedirectResponse|string
    {
        if (! $this->isManager()) {
            return redirect()->to(base_url('printjobs'))->with('error', 'Only people who can see the employee reports can open this.');
        }
        $from = $this->dateFrom('from', date('Y-m-01'));
        $to   = $this->dateFrom('to', date('Y-m-d'));

        return view('printjobs/performance', [
            'title'   => 'Print worker performance',
            'from'    => $from,
            'to'      => $to,
            'workers' => (new Print_performance())->workers($from, $to),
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
     * GET /printjobs/log: every action on every job
     */
    public function log(): string
    {
        $data = [
            'title' => 'Every action on print jobs',
            'from'  => $this->dateFrom('from', date('Y-m-d', strtotime('-30 days'))),
            'to'    => $this->dateFrom('to', date('Y-m-d')),
            'event' => (string) $this->request->getGet('event'),
            'term'  => trim((string) $this->request->getGet('q')),
        ];
        $data['events'] = model(Print_job_event::class)->search($data['from'], $data['to'], $data['event'], $data['term']);

        return view('printjobs/log', $data);
    }

    /**
     * GET /printjobs/history: finished jobs by day, for one person or everyone.
     * People who only print see their own, whoever they ask for.
     */
    public function history(): string
    {
        $worker = $this->isPrintOperator ? $this->personId() : max(0, (int) $this->request->getGet('worker'));
        $from   = $this->dateFrom('from', date('Y-m-d', strtotime('-6 days')));
        $to     = $this->dateFrom('to', date('Y-m-d'));
        $term   = is_string($this->request->getGet('q')) ? trim((string) $this->request->getGet('q')) : '';

        return view('printjobs/history', [
            'title'  => $this->isPrintOperator ? 'My finished jobs' : 'Finished jobs',
            'from'   => $from,
            'to'     => $to,
            'worker' => $worker,
            'people' => $this->isPrintOperator ? [] : array_column((new Print_workload())->people(), 'name', 'id'),
            'term'   => $term,
            'jobs'   => $this->printJob->getFinished($worker, $from, $to, false, $term),
        ]);
    }

    /**
     * POST /printjobs/update_status/(:num) — Change job status (Ajax)
     */
    public function updateStatus(int $id = 0): ResponseInterface
    {
        return $this->respond(function () use ($id) {
            $status = (string) $this->request->getPost('status');
            if ($status === 'collected' && $this->isPrintOperator) {
                $this->assertPaid($id);
            }

            return $this->printShop->changeStatus($id, $status, $this->personId(), trim((string) $this->request->getPost('note')), $this->request->getPost('from'));
        });
    }

    /**
     * Only the till lets a job go before it is paid.
     */
    private function assertPaid(int $id): void
    {
        $job  = $this->printJob->find($id);
        $link = (new Job_links(db_connect()))->find($id);
        // Paid as an ordinary line of a sale, or where the order was taken.
        if ($job === null || $job->sale_id !== null || ($link !== null && (int) $link->is_origin === 0)) {
            return;
        }
        if (! Printjob::hasPrice($job) || Printjob::owed($job) > 0) {
            throw new DomainException($job->job_number . ' is not paid yet. The customer pays at the till with this reference first.');
        }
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

        return redirect()->to($this->request->getPost('from_list') ? '/printjobs' : '/printjobs/view/' . $id)->with('message', lang('Printjobs.assigned'));
    }

    /**
     * POST /printjobs/add_material_usage/(:num): write down material used on a job.
     */
    public function addMaterialUsage(int $jobId = 0): ResponseInterface
    {
        try {
            $this->printShop->useMaterial($jobId, (int) $this->request->getPost('material_id'), (float) $this->request->getPost('quantity_used'), $this->request->getPost('allow_negative') !== null, $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/printjobs/view/' . $jobId)->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/view/' . $jobId)->with('message', lang('Printjobs.material_added'));
    }

    /**
     * GET /printjobs/quote: the price list's price for what is on the form.
     * People who only print learn whether there is one, not how much it is.
     */
    public function quote(): ResponseInterface
    {
        $get   = fn (string $field): string => is_string($this->request->getGet($field)) ? (string) $this->request->getGet($field) : '';
        $quote = (new Print_prices())->quote($get('job_type'), $get('material'), (float) $get('width_mm'), (float) $get('height_mm'), (int) $get('quantity'), $get('print_method'));

        return $this->response->setJSON($this->isPrintOperator ? ['priced' => $quote['total'] > 0] + array_intersect_key($quote, ['problem' => 1, 'methods' => 1, 'method' => 1, 'machine' => 1]) : $quote);
    }

    /**
     * POST /printjobs/quick_add/(material|machine): add one that is missing from a list without leaving the job.
     */
    public function quickAdd(string $kind = ''): ResponseInterface
    {
        $name = trim((string) $this->request->getPost('name'));

        return $this->respond(function () use ($kind, $name): array {
            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('Enter a name of up to 100 letters.');
            }
            $model = $kind === 'machine' ? $this->machine : $this->printMaterial;
            $known = $model->where('name', $name)->first();
            if ($known !== null) {
                return ['id' => (int) $known->id, 'name' => $known->name];
            }
            if ($kind === 'machine') {
                $type = (string) $this->request->getPost('machine_type');
                $id   = $this->machine->insert(['name' => $name, 'machine_type' => isset(Machine::MACHINE_TYPES[$type]) ? $type : 'other', 'status' => 'active'], true);
            } else {
                $category = (string) $this->request->getPost('category');
                $unit     = (string) $this->request->getPost('unit');
                if (! in_array($category, Printmaterial::CATEGORIES, true) || ! in_array($unit, Printmaterial::UNITS, true)) {
                    throw new DomainException('Choose a category and a unit.');
                }
                $id = $this->printMaterial->insert(['name' => $name, 'category' => $category, 'unit' => $unit, 'current_stock' => 0, 'reorder_level' => 0, 'unit_cost' => 0], true);
            }

            return ['id' => (int) $id, 'name' => $name];
        });
    }

    /**
     * GET /printjobs/stock_search?term= or ?item=: shop items and how many each place has, for taking into the print store. No prices.
     */
    public function stockSearch(): ResponseInterface
    {
        $get     = fn (string $field): string => is_string($this->request->getGet($field)) ? trim((string) $this->request->getGet($field)) : '';
        $db      = db_connect();
        $builder = $db->table('items AS i')->select('i.item_id, i.name, i.item_number, IF(SUM(q.quantity) > 0, 1, 0) AS has_stock', false)
            ->join('item_quantities AS q', 'q.item_id = i.item_id')->join('stock_locations AS l', 'l.location_id = q.location_id AND l.deleted = 0')
            ->where(['i.deleted' => 0, 'i.stock_type' => HAS_STOCK])->groupBy('i.item_id, i.name, i.item_number');
        if ((int) $get('item') > 0) {
            $builder->where('i.item_id', (int) $get('item'));
        } elseif ($get('term') === '') {
            $builder->having('has_stock', 1);
        } else {
            $builder->groupStart()->like('i.item_number', $get('term'))->orGroupStart();

            // Every word has to be there, in any order.
            foreach (array_slice(preg_split('/\s+/', $get('term')), 0, 8) as $word) {
                $builder->groupStart()->like('i.name', $word)->orLike('i.category', $word)->groupEnd();
            }
            $builder->groupEnd()->groupEnd();
        }
        if ($get('term') !== '') {
            // The number that was scanned or typed comes first.
            $builder->orderBy('i.item_number = ' . $db->escape($get('term')), 'DESC', false);
        }
        $rows = $builder->orderBy('has_stock', 'DESC')->orderBy('i.name', 'ASC')->orderBy('i.item_id', 'ASC')->limit(40)->get()->getResult();
        $left = $this->leftInShop(array_map(static fn (object $row): int => (int) $row->item_id, $rows));

        return $this->response->setJSON(array_map(static fn (object $row): array => [
            'value' => (int) $row->item_id, 'name' => $row->name, 'number' => (string) $row->item_number, 'label' => $row->name . ((string) $row->item_number === '' ? '' : " [{$row->item_number}]"), 'stock' => (object) ($left[$row->item_id] ?? []),
        ], $rows));
    }

    /**
     * @param list<int> $items
     *
     * @return array<int, array<int, float>> how many of each item every place has
     */
    private function leftInShop(array $items): array
    {
        $left = [];
        if ($items !== []) {
            foreach (db_connect()->table('item_quantities')->select('item_id, location_id, quantity')->whereIn('item_id', $items)->get()->getResult() as $row) {
                $left[(int) $row->item_id][(int) $row->location_id] = (float) $row->quantity;
            }
        }

        return $left;
    }

    /**
     * POST /printjobs/take_stock: ink is low, so take some from the shop's shelves.
     */
    public function takeStock(): ResponseInterface
    {
        $post = fn (string $field): string => trim((string) $this->request->getPost($field));

        try {
            $name = $this->printShop->takeFromStock(
                (int) $post('item_id'),
                (int) $post('location_id'),
                (float) $post('items'),
                (float) $post('gives'),
                ['id' => (int) $post('material_id'), 'name' => $post('name'), 'unit' => $post('unit'), 'category' => $post('category')],
                $this->personId(),
            );
        } catch (DomainException $e) {
            return redirect()->to('/printjobs/materials')->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/materials')->with('message', "Taken from stock and added to {$name}. The cost is in the expenses.");
    }

    /**
     * POST /printjobs/design_request/(:num): the artwork needs design work; the till agrees the fee with the customer.
     */
    public function askForDesign(int $id = 0): ResponseInterface
    {
        try {
            $tell = (bool) $this->request->getPost('tell_client');
            $told = $this->printShop->askForDesign($id, (string) $this->request->getPost('note'), $this->personId(), $tell);
        } catch (DomainException $e) {
            return redirect()->to('/printjobs/view/' . $id)->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/view/' . $id)->with('message', 'Sent back to the till. You get an alert when they answer.' . ($told ? ' The customer is told on WhatsApp.' : ($tell ? ' The customer was not told: there is no phone number on the job, or WhatsApp is not set up.' : '')));
    }

    /**
     * POST /printjobs/design_answer/(:num): the office answers instead of the till.
     */
    public function answerDesign(int $id = 0): ResponseInterface
    {
        try {
            $this->printShop->answerDesign($id, $this->request->getPost('answer') === 'approved', (float) $this->request->getPost('fee'), $this->personId());
        } catch (DomainException $e) {
            return redirect()->to('/printjobs/view/' . $id)->with('error', $e->getMessage());
        }

        return redirect()->to('/printjobs/view/' . $id)->with('message', 'The print shop has your answer.');
    }

    /**
     * GET /printjobs/slip/(:num): the reference the customer pays with at the till.
     */
    public function slip(int $id = 0): ResponseInterface|string
    {
        $job = $this->printJob->find($id);

        return $job === null ? redirect()->to('/printjobs') : view('printjobs/slip', [
            'job' => $job, 'client' => $this->clientName($job), 'barcode' => (new Barcode_lib())->generate_receipt_barcode($job->job_number),
        ]);
    }

    /**
     * GET /printjobs/printer: connect the printer for the customers' tickets on this computer.
     */
    public function printer(): string
    {
        return view('printjobs/printer');
    }

    /**
     * GET /printjobs/printer/setup: the file that tells a Windows PC which printer that is.
     */
    public function printerSetup(): ?DownloadResponse
    {
        return $this->response->download('BeamLink ticket printer setup.cmd', Printer_config::setupFile('tickets'));
    }

    private function clientName(object $job): string
    {
        $client = $this->client((int) $job->customer_id);

        return $client === null ? '' : trim($client->first_name . ' ' . $client->last_name);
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
            $result = $change();

            return $this->response->setJSON(['success' => true] + (is_array($result) ? $result : []));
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

        $items = array_values(array_unique(array_map(intval(...), array_filter(array_column(array_merge(...array_values($data['grouped'])), 'item_id')))));
        $db    = db_connect();

        $data['places']     = array_column($db->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'ASC')->get()->getResultArray(), 'location_name', 'location_id');
        $data['in_shop']    = $this->leftInShop($items);
        $data['item_names'] = $items === [] ? [] : array_column($db->table('items')->select('item_id, name')->where('deleted', 0)->whereIn('item_id', $items)->get()->getResultArray(), 'name', 'item_id');

        echo view('printjobs/materials', $data);
    }

    /**
     * POST /printjobs/save_material: change a material. New ones come from the shop's stock, see takeStock().
     */
    public function saveMaterial(): ResponseInterface
    {
        $id    = (int) $this->request->getPost('id');
        $input = [
            'name'          => trim((string) $this->request->getPost('name')),
            'category'      => (string) $this->request->getPost('category'),
            'reorder_level' => (float) $this->request->getPost('reorder_level'),
        ];
        // Correcting a count is for the office.
        if (! $this->isPrintOperator && is_numeric($this->request->getPost('current_stock'))) {
            $input['current_stock'] = (float) $this->request->getPost('current_stock');
        }

        if ($this->printMaterial->find($id) === null || $input['name'] === '' || mb_strlen($input['name']) > 100 || ! in_array($input['category'], Printmaterial::CATEGORIES, true) || $input['reorder_level'] < 0) {
            return redirect()->to('/printjobs/materials')->with('error', 'Give the material a name of up to 100 letters and a kind. The warning level cannot be below zero.');
        }
        $this->printMaterial->update($id, $input);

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
        $data['rounds']    = Print_prices::rounds();
        $data['type_labels'] = Printjob::typeOptions();
        $data['machines']  = $this->machine->getAvailable();
        $data['from_server'] = (new Sync_settings(db_connect()))->role() === Sync_settings::BRANCH;
        $data['material_list'] = $this->printMaterial->orderBy('name', 'ASC')->findAll();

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
            'material'         => trim((string) $this->request->getPost('material')),
            'print_method'     => mb_substr(trim((string) $this->request->getPost('print_method')), 0, 60),
            'machine'          => mb_substr(trim((string) $this->request->getPost('machine')), 0, 100),
            'size_description' => $this->request->getPost('size_description'),
            'min_quantity'     => (int) ($this->request->getPost('min_quantity') ?: 1),
            'price_per_unit'   => (float) ($this->request->getPost('price_per_unit') ?: 0),
            'setup_fee'        => (float) ($this->request->getPost('setup_fee') ?: 0),
            'currency'         => $this->request->getPost('currency') ?: 'USD',
            'is_active'        => 1,
            'price_basis'      => $this->request->getPost('price_basis') ?: Print_prices::PIECE,
            'max_width_mm'     => (int) $this->request->getPost('max_width_mm') ?: null,
            'max_height_mm'    => (int) $this->request->getPost('max_height_mm') ?: null,
            'min_charge'       => (float) ($this->request->getPost('min_charge') ?: 0),
        ];
        $problem = match (true) {
            trim((string) $input['name']) === '' || ! in_array($input['job_type'], Printjob::JOB_TYPES, true) || ! isset(Print_prices::BASES[$input['price_basis']]) => 'Give the price a name, a job type and what it is charged by.',
            $input['price_per_unit'] <= 0                                                                                                                       => 'Enter a price above zero.',
            min($input['min_quantity'], $input['setup_fee'], $input['min_charge'], (int) $input['max_width_mm'], (int) $input['max_height_mm']) < 0               => 'Amounts and sizes cannot be below zero.',
            ($input['max_width_mm'] === null) !== ($input['max_height_mm'] === null)                                                                             => 'Enter both the largest width and the largest height, or neither.',
            default                                                                                                                                             => null,
        };
        if ($problem !== null) {
            return redirect()->to('/printjobs/pricing')->with('error', $problem);
        }

        if ($id > 0) {
            $this->printPricing->update($id, $input);
        } else {
            $this->printPricing->insert($input);
        }

        return redirect()->to('/printjobs/pricing')->with('message', lang('Printjobs.pricing_saved'));
    }

    /**
     * POST /printjobs/save_rounding: print job prices in whole dollars, or exact
     */
    public function saveRounding(): RedirectResponse
    {
        $on = $this->request->getPost('round') === '1';
        model(Appconfig::class)->save([Print_prices::ROUND_SETTING => $on ? '1' : '0']);

        return redirect()->to('/printjobs/pricing')->with('message', $on ? 'New print jobs are priced in whole dollars.' : 'New print jobs keep their exact price.');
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
        if (! BeamlinkSync::isConfigured()) {
            return redirect()->to('/printjobs')->with('message', 'No separate ERP is connected. Jobs from the till appear here by themselves.');
        }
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

        $result['suggested_price'] = Print_prices::rounded((float) $result['suggested_price']);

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
