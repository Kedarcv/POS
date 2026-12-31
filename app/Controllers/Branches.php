<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Background_queue;
use App\Libraries\Sync\Branch_reports;
use App\Libraries\Sync\Branch_sync;
use App\Libraries\Sync\Change_tracker;
use App\Libraries\Sync\Devices;
use App\Libraries\Sync\Join_request;
use App\Libraries\Sync\Mailbox;
use App\Libraries\Sync\Relay;
use App\Libraries\Sync\Shop_stock;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Sync\Transfers;
use App\Libraries\Sync\Unknown_key;
use App\Libraries\Webhooks;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Employee;
use App\Models\Stock_location;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

/**
 * The shops of the business: their details, how they connect, combined
 * sales and stock, and stock moving between them.
 */
class Branches extends Secure_Controller
{
    private BaseConnection $db;
    private Branch $branches;
    private Sync_settings $settings;

    public function __construct()
    {
        parent::__construct('branches');
        $this->db       = db_connect();
        $this->branches = model(Branch::class);
        $this->settings = new Sync_settings($this->db);
        helper(['form', 'locale']);
    }

    public function index(): string
    {
        $today   = date('Y-m-d');
        $reports = new Branch_reports($this->db);
        $door    = new Devices($this->db);
        $devices = $this->settings->role() === Sync_settings::HQ ? $door->waiting() : [];

        return $this->page('index', 'Branches', [
            'devices'    => $devices,
            'places'     => array_combine(array_column($devices, 'id'), array_map($door->placesFor(...), $devices)),
            'free_code'  => $door->freeCode(),
            'open_until' => $door->openUntil(),
            'branches'   => $this->branches->getAllOrdered(),
            'today'      => $reports->salesByBranch($today, $today),
            'value'      => $reports->stockValue(),
            'waiting'    => (new Relay($this->db))->waitingCounts(),
        ]);
    }

    public function form(int $id = 0): RedirectResponse|string
    {
        if ($this->settings->role() === Sync_settings::BRANCH) {
            return $this->to('branches', 'Branch details are changed at head office.', false);
        }
        $branch = $id > 0 ? $this->branches->find($id) : null;
        if ($id > 0 && $branch === null) {
            return $this->to('branches', 'That branch does not exist.', false);
        }

        return $this->page('form', $branch === null ? 'Add a branch' : 'Edit ' . $branch->name, [
            'branch' => $branch,
            'others' => array_values(array_filter($this->branches->getAllOrdered(), static fn (object $b): bool => (int) $b->id !== $id)),
        ]);
    }

    public function save(int $id = 0): RedirectResponse
    {
        if ($this->settings->role() === Sync_settings::BRANCH) {
            return $this->to('branches', 'Branch details are changed at head office.', false);
        }
        $branch = $id > 0 ? $this->branches->find($id) : null;
        if ($id > 0 && $branch === null) {
            return $this->to('branches', 'That branch does not exist.', false);
        }

        $rules = [
            'name'          => 'required|max_length[120]',
            'address'       => 'permit_empty|max_length[255]',
            'city'          => 'permit_empty|max_length[100]',
            'phone'         => 'permit_empty|max_length[40]',
            'email'         => 'permit_empty|valid_email|max_length[150]',
            'manager'       => 'permit_empty|max_length[120]',
            'opening_hours' => 'permit_empty|max_length[150]',
            'notes'         => 'permit_empty|max_length[2000]',
            'status'        => 'required|in_list[active,closed]',
            'shop_code'     => 'permit_empty|alpha_numeric|max_length[12]',
            'print_code'    => 'permit_empty|alpha_numeric|max_length[12]',
        ];
        // The code is part of document numbers, so it never changes afterwards.
        if ($branch === null) {
            $rules['code'] = 'required|regex_match[/^[A-Za-z0-9]{2,8}$/]';
        }
        if (! $this->validate($rules, ['code' => ['regex_match' => 'The code is 2 to 8 letters or digits, for example BYO.']])) {
            return redirect()->to(base_url($id > 0 ? 'branches/edit/' . $id : 'branches/new'))->withInput()->with('error', implode(' ', $this->validator->getErrors()));
        }

        $data    = array_map(static fn (mixed $v): string => trim((string) $v), $this->request->getPost(array_keys($rules)));
        $problem = $this->checkShop($branch, $data);
        if ($problem !== null) {
            return redirect()->to(base_url($id > 0 ? 'branches/edit/' . $id : 'branches/new'))->withInput()->with('error', $problem);
        }
        if ($branch !== null) {
            if ($branch->is_self && $data['status'] === 'closed') {
                return redirect()->to(base_url($id > 0 ? 'branches/edit/' . $id : 'branches/new'))->withInput()->with('error', 'This is the branch you are working in, so it cannot be closed.');
            }
            $this->branches->update($id, $data);

            return $this->to('branches/view/' . $id, 'Branch saved.');
        }

        $data['code'] = strtoupper($data['code']);
        if ($this->branches->findByCode($data['code']) !== null) {
            return redirect()->to(base_url($id > 0 ? 'branches/edit/' . $id : 'branches/new'))->withInput()->with('error', "The code {$data['code']} is already used by another branch.");
        }
        $id = (int) $this->branches->insert($data);

        return $this->to('branches/view/' . $id, 'Branch added. Create its connection key when you are ready to install the POS there.');
    }

    /**
     * A shop has one main computer; the others point at it.
     *
     * @param array<string, string> $data
     */
    private function checkShop(?object $branch, array $data): ?string
    {
        $code = $branch->code ?? strtoupper($data['code'] ?? '');

        foreach (['shop_code', 'print_code'] as $field) {
            if ($data[$field] !== '' && ($data[$field] === $code || $this->branches->findByCode($data[$field]) === null)) {
                return 'Choose another computer from the list.';
            }
        }
        if ($data['shop_code'] === '') {
            return null;
        }
        if ($this->branches->findByCode($data['shop_code'])->shop_code !== '') {
            return 'Choose the main computer of that shop.';
        }

        return $this->branches->where('shop_code', $code)->countAllResults() > 0 ? 'Other computers share the stock of this one, so it has to stay the main computer.' : null;
    }

    public function show(int $id): RedirectResponse|string
    {
        $branch = $this->branches->find($id);
        if ($branch === null) {
            return $this->to('branches', 'That branch does not exist.', false);
        }
        $reports = new Branch_reports($this->db);
        $log     = $this->db->table('sync_log')->orderBy('id', 'DESC')->limit(15);
        $branch->is_self ? $log->where('branch_id', null) : $log->where('branch_id', $id);

        return $this->page('view', $branch->name, [
            'branch' => $branch,
            'today'  => $reports->salesByBranch(date('Y-m-d'), date('Y-m-d'))[$id] ?? null,
            'month'  => $reports->salesByBranch(date('Y-m-01'), date('Y-m-d'))[$id] ?? null,
            'value'  => $reports->stockValue()[$id] ?? 0,
            'sales'  => $reports->recentSales($id),
            'log'    => $log->get()->getResult(),
            'key'    => session()->getFlashdata('branch_key'),
        ]);
    }

    /**
     * Make a new connection key. It is shown once; only its hash is kept.
     */
    public function key(int $id): RedirectResponse
    {
        $branch = $this->branches->find($id);
        if ($this->settings->role() !== Sync_settings::HQ || $branch === null || $branch->is_self || $branch->status !== 'active') {
            return $this->to('branches', 'Keys are made at head office, for an open branch.', false);
        }

        $key    = 'BR-' . $branch->code . '-' . bin2hex(random_bytes(24));
        $change = ['api_key_hash' => hash('sha256', $key), 'api_key_issued_at' => date('Y-m-d H:i:s')];
        // Once a computer has sent sales its numbers are taken: a second, empty
        // install would start again at sale 1 and overwrite them.
        if (! $this->hasRecords($id)) {
            $change += ['install_id' => null, 'last_batch' => 0];
        }
        $this->branches->update($id, $change);

        return redirect()->to(base_url('branches/view/' . $id))->with('branch_key', $key);
    }

    public function setup(): string
    {
        $queue = new Background_queue($this->db);

        return $this->page('setup', 'Connection', [
            'self'      => $this->branches->getSelf(),
            'address'   => $this->settings->get('sync_hq_url'),
            'catalogue' => $this->settings->get('sync_catalogue', '1') === '1',
            'timezone'  => date_default_timezone_get(),
            'waiting'   => $queue->pendingCount(),
            'failed'    => $queue->failedCount(),
            'last_beat' => $queue->lastBeat(),
            'shop'      => (new Shop_stock($this->db))->status(),
            'names'     => $this->names(),
            'trouble'   => (new Mailbox($this->db))->failedCount(),
            'log'       => $this->db->table('sync_log')->where('branch_id', null)->orderBy('id', 'DESC')->limit(20)->get()->getResult(),
        ]);
    }

    public function saveSetup(): RedirectResponse
    {
        $role    = (string) $this->request->getPost('role');
        $current = $this->settings->role();

        try {
            if ($current !== Sync_settings::OFF && $role !== $current && ! in_array($role, [Sync_settings::OFF, 'cancel'], true)) {
                throw new DomainException('Disconnect first, then choose the other role.');
            }

            $message = match ($role) {
                Sync_settings::HQ     => $this->becomeHeadOffice(),
                Sync_settings::BRANCH => $this->joinHeadOffice(),
                'cancel'              => $this->stopJoining(),
                default               => $this->disconnect(),
            };
        } catch (Throwable $e) {
            if (! $e instanceof DomainException) {
                log_message('error', '[Branch setup] ' . $e->getMessage());
            }

            return redirect()->to(base_url('branches/setup'))->withInput()->with('error', $e->getMessage());
        }

        return $this->to('branches/setup', $message);
    }

    public function syncNow(): RedirectResponse
    {
        try {
            $result = (new Branch_sync($this->db))->run(5);
        } catch (Throwable $e) {
            return $this->to('branches/setup', $e->getMessage() . ' Nothing is lost: it is sent as soon as the connection is back.', false);
        }

        return $this->to('branches/setup', $result['pending'] > 0 ? "{$result['records']} records sent, {$result['pending']} still waiting." : 'Everything is up to date.');
    }

    /**
     * Give jobs that ran out of attempts another chance.
     */
    public function retryFailed(): RedirectResponse
    {
        $this->db->table('background_jobs')->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'available_at' => date('Y-m-d H:i:s')]);

        (new Mailbox($this->db))->retryFailed();

        return $this->to('branches/setup', 'The failed messages were tried again.');
    }

    /**
     * The "Test" button beside the server address.
     */
    public function testServer(): ResponseInterface
    {
        try {
            return $this->response->setJSON(['success' => true, 'message' => Branch_sync::look((string) $this->request->getPost('address'))]);
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Let new computers in without asking, for a while.
     */
    public function door(): RedirectResponse
    {
        if ($this->settings->role() !== Sync_settings::HQ) {
            return $this->to('branches', 'New computers are let in at the server.', false);
        }
        $door = new Devices($this->db);
        $door->openDoor((int) $this->request->getPost('hours'));

        return $this->to('branches', $door->openUntil() > 0 ? 'New computers join by themselves until ' . date('H:i', $door->openUntil()) . '.' : 'New computers have to be approved again.');
    }

    public function answerDevice(int $id): RedirectResponse
    {
        if ($this->settings->role() !== Sync_settings::HQ) {
            return $this->to('branches', 'New computers are let in at the server.', false);
        }
        $devices = new Devices($this->db);
        if ($this->request->getPost('answer') !== 'approve') {
            $devices->refuse($id);

            return $this->to('branches', 'That computer was refused.');
        }

        try {
            $place = (int) $this->request->getPost('branch_id');
            $data  = [];
            if ($place === 0) {
                if (! $this->validate(['name' => 'required|max_length[120]', 'code' => 'required|regex_match[/^[A-Za-z0-9]{2,8}$/]', 'shop_code' => 'permit_empty|alpha_numeric|max_length[12]', 'print_code' => 'permit_empty|alpha_numeric|max_length[12]'], ['code' => ['regex_match' => 'The code is 2 to 8 letters or digits, for example BYO.']])) {
                    throw new DomainException(implode(' ', $this->validator->getErrors()));
                }
                $data         = array_map(static fn (mixed $v): string => trim((string) $v), $this->request->getPost(['name', 'code', 'shop_code', 'print_code']));
                $data['code'] = strtoupper($data['code']);
                if ($this->branches->findByCode($data['code']) !== null) {
                    throw new DomainException("The code {$data['code']} is already used by another branch.");
                }
                $problem = $this->checkShop(null, $data);
                if ($problem !== null) {
                    throw new DomainException($problem);
                }
            }
            $branch = $devices->approve($id, $data, $place);
        } catch (DomainException $e) {
            return $this->to('branches', $e->getMessage(), false);
        }

        return $this->to('branches', "{$branch->name} is approved. It connects by itself within a few seconds.");
    }

    public function copyStock(): RedirectResponse
    {
        try {
            (new Shop_stock($this->db))->copyAgain();
        } catch (DomainException $e) {
            return $this->to('branches/setup', $e->getMessage(), false);
        }

        return $this->to('branches/setup', 'Asked the main computer for its stock. The quantities here change as soon as it answers.');
    }

    public function webhooks(): string
    {
        return $this->page('webhooks', 'Webhooks', ['hooks' => (new Webhooks($this->db))->all(), 'secret' => session()->getFlashdata('webhook_secret')]);
    }

    public function addWebhook(): RedirectResponse
    {
        try {
            $this->assertServer();
            $secret = (new Webhooks($this->db))->add((string) $this->request->getPost('name'), (string) $this->request->getPost('url'), array_filter((array) $this->request->getPost('events'), is_string(...)));
        } catch (DomainException $e) {
            return redirect()->to(base_url('branches/webhooks'))->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(base_url('branches/webhooks'))->with('webhook_secret', $secret);
    }

    public function testWebhook(int $id): RedirectResponse
    {
        try {
            $this->assertServer();

            return $this->to('branches/webhooks', (new Webhooks($this->db))->test($id));
        } catch (DomainException $e) {
            return $this->to('branches/webhooks', $e->getMessage(), false);
        }
    }

    public function deleteWebhook(int $id): RedirectResponse
    {
        (new Webhooks($this->db))->remove($id);

        return $this->to('branches/webhooks', 'Webhook removed.');
    }

    private function assertServer(): void
    {
        if ($this->settings->role() !== Sync_settings::HQ) {
            throw new DomainException('Webhooks are set up at the head office server.');
        }
    }

    public function reports(): RedirectResponse|string
    {
        if (! $this->employee->has_grant(Role::MANAGEMENT, (int) $this->session->get('person_id'))) {
            return redirect()->to(base_url('no_access/branches/' . Role::MANAGEMENT));
        }
        [$from, $to] = $this->period();
        $branchId    = (int) $this->request->getGet('branch') ?: null;
        $reports     = new Branch_reports($this->db);

        return $this->page('reports', 'Sales by branch', [
            'from'      => $from,
            'to'        => $to,
            'branch_id' => $branchId,
            'branches'  => $this->branches->getAllOrdered(),
            'totals'    => $reports->salesByBranch($from, $to),
            'days'      => $reports->salesByDay($from, $to, $branchId),
            'payments'  => $reports->payments($from, $to, $branchId),
            'items'     => $reports->topItems($from, $to, $branchId),
        ]);
    }

    public function stock(): string
    {
        $term = trim((string) $this->request->getGet('q'));
        $low  = $this->request->getGet('low') === '1';

        return $this->page('stock', 'Stock by branch', [
            'term'     => $term,
            'low'      => $low,
            'branches' => array_values(array_filter($this->branches->getAllOrdered(), static fn (object $b): bool => $b->shop_code === '')),
            'products' => (new Branch_reports($this->db))->stock($term, $low),
        ]);
    }

    public function records(): string
    {
        [$from, $to] = $this->period();
        $entity      = (string) $this->request->getGet('type');
        $entity      = isset(Branch_reports::DOCUMENTS[$entity]) ? $entity : 'expense';
        $branchId    = (int) $this->request->getGet('branch') ?: null;
        $term        = trim((string) $this->request->getGet('q'));

        return $this->page('records', 'Records from all branches', [
            'from'      => $from,
            'to'        => $to,
            'entity'    => $entity,
            'branch_id' => $branchId,
            'term'      => $term,
            'branches'  => $this->branches->getAllOrdered(),
            'records'   => (new Branch_reports($this->db))->documents($entity, $from, $to, $branchId, $term),
        ]);
    }

    public function transfers(): string
    {
        return $this->page('transfers', 'Stock transfers', ['transfers' => (new Transfers($this->db))->all(), 'self' => $this->branches->getSelf(), 'names' => $this->names()]);
    }

    public function newTransfer(): RedirectResponse|string
    {
        $self = $this->branches->getSelf();
        if ($self === null || $this->settings->role() === Sync_settings::OFF) {
            return $this->to('branches/setup', 'Connect this install first, so the other branch hears about the stock.', false);
        }

        return $this->page('transfer_form', 'Send stock to a branch', [
            'targets'   => array_filter($this->branches->getAllOrdered(), static fn (object $b): bool => $b->status === 'active' && $b->shop_code === '' && $b->code !== Relay::shopOf($self)),
            'locations' => model(Stock_location::class)->get_allowed_locations('items'),
        ]);
    }

    /**
     * Items for the transfer form, with what is on the shelf.
     */
    public function transferItems()
    {
        $term     = trim((string) $this->request->getGet('q'));
        $location = (int) $this->request->getGet('location');
        if ($term === '' || ! $this->mayUse($location)) {
            return $this->response->setJSON([]);
        }
        $rows = $this->db->table('items AS i')->select('i.item_id, i.name, i.item_number, q.quantity')
            ->join('item_quantities AS q', 'q.item_id = i.item_id')
            ->where(['q.location_id' => $location, 'i.deleted' => 0, 'i.stock_type' => HAS_STOCK, 'q.quantity >' => 0])
            ->groupStart()->like('i.name', $term)->orLike('i.item_number', $term)->groupEnd()
            ->orderBy('i.name', 'ASC')->limit(20)->get()->getResult();

        return $this->response->setJSON(array_map(static fn (object $r): array => [
            'id' => (int) $r->item_id, 'name' => $r->name, 'number' => (string) $r->item_number, 'quantity' => (float) $r->quantity,
        ], $rows));
    }

    public function sendTransfer(): RedirectResponse
    {
        $location = (int) $this->request->getPost('location');

        try {
            if (! $this->mayUse($location)) {
                throw new DomainException('Choose a stock location you may use.');
            }
            $quantities  = $this->quantities('quantity');
            [$id, $name] = $this->person();
            $uuid        = (new Transfers($this->db))->send((string) $this->request->getPost('to'), $location, $quantities, trim((string) $this->request->getPost('note')), $id, $name);
        } catch (DomainException $e) {
            return redirect()->to(base_url('branches/transfers/new'))->withInput()->with('error', $e->getMessage());
        }

        return $this->to('branches/transfers/' . $uuid, 'Stock taken off the shelf and sent. The other branch can now receive it.');
    }

    public function transfer(string $uuid): RedirectResponse|string
    {
        $transfer = (new Transfers($this->db))->find($uuid);
        if ($transfer === null) {
            return $this->to('branches/transfers', 'That transfer does not exist.', false);
        }

        return $this->page('transfer', $transfer->reference, [
            'transfer'  => $transfer,
            'items'     => json_decode($transfer->items, true) ?: [],
            'names'     => $this->names(),
            'is_ours'   => $transfer->to_code === $this->branches->getSelf()?->code && $transfer->status === 'sent',
            'locations' => model(Stock_location::class)->get_allowed_locations('items'),
        ]);
    }

    public function receiveTransfer(string $uuid): RedirectResponse
    {
        $location = (int) $this->request->getPost('location');

        try {
            [$id, $name] = $this->person();
            if ($this->request->getPost('answer') === 'decline') {
                (new Transfers($this->db))->decline($uuid, $name);

                return $this->to('branches/transfers/' . $uuid, 'Declined. The stock goes back to the branch that sent it.');
            }
            if (! $this->mayUse($location)) {
                throw new DomainException('Choose a stock location you may use.');
            }
            (new Transfers($this->db))->receive($uuid, $location, $this->quantities('received'), $id, $name);
        } catch (DomainException $e) {
            return redirect()->to(base_url('branches/transfers/' . $uuid))->withInput()->with('error', $e->getMessage());
        }

        return $this->to('branches/transfers/' . $uuid, 'Received. The stock is now on your shelf.');
    }

    private function becomeHeadOffice(): string
    {
        $self = $this->branches->getSelf();
        if ($self === null) {
            $code = strtoupper(trim((string) $this->request->getPost('code')));
            $name = trim((string) $this->request->getPost('name'));
            if (preg_match('/^[A-Z0-9]{2,8}$/', $code) !== 1 || $name === '' || mb_strlen($name) > 120) {
                throw new DomainException('Give head office a name and a code of 2 to 8 letters or digits, for example HQ.');
            }
            $existing = $this->branches->findByCode($code);
            if ($existing !== null) {
                throw new DomainException("The code {$code} is already used by {$existing->name}.");
            }
            $this->branches->insert(['code' => $code, 'name' => $name, 'is_self' => 1, 'is_hq' => 1]);
        } else {
            $this->branches->update($self->id, ['is_hq' => 1]);
        }
        $already = $this->settings->role() === Sync_settings::HQ;
        (new Join_request($this->db))->cancel();
        $this->settings->set(['sync_role' => Sync_settings::HQ]);
        if (! $already) {
            $tracker = new Change_tracker($this->db);
            $tracker->repair();
            $tracker->queueEverything();
        }

        return 'This install is now head office. Add your branches and create a key for each.';
    }

    private function joinHeadOffice(): string
    {
        $address = (string) $this->request->getPost('address');
        $key     = trim((string) $this->request->getPost('key'));
        $this->settings->set(['sync_catalogue' => $this->request->getPost('catalogue') === '1' ? '1' : '0']);
        if ($this->db->table('branches')->where('is_hq', 1)->where('is_self', 1)->countAllResults() > 0) {
            throw new DomainException('This install was set up as head office and has branches of its own, so it cannot join another one.');
        }
        $this->settings->set(['sync_auto' => 1]);
        $join = new Join_request($this->db);
        if ($key === '' && $this->settings->role() === Sync_settings::BRANCH) {
            try {
                (new Branch_sync($this->db))->connect($address, $this->settings->key());
                $join->cancel();

                return 'Saved. The server at the new address knows this computer.';
            } catch (Unknown_key) {
                // A new server: ask it to let this computer in. Until then the old one stays in use.
            }
        }
        if ($key === '') {
            Branch_sync::look($address);
            $join->begin($address);
            $join->work();

            return $this->settings->role() === Sync_settings::BRANCH && $join->status() === null
                ? "Connected as {$this->branches->getSelf()->name}. Sales, stock and the rest are now being sent."
                : 'This computer made its key and showed it to the server.';
        }
        $self = (new Branch_sync($this->db))->connect($address, $key);
        $join->cancel();

        return "Connected as {$self->name}. Sales, stock and the rest are now being sent.";
    }

    private function disconnect(): string
    {
        // Disconnected on purpose, so the desktop app does not join again by itself.
        $this->settings->set(['sync_role' => Sync_settings::OFF, 'sync_auto' => 0]);
        (new Join_request($this->db))->cancel();

        return 'Disconnected. Changes are kept and will be sent when you connect again.';
    }

    private function stopJoining(): string
    {
        (new Join_request($this->db))->cancel();
        $this->settings->set(['sync_auto' => 0]);

        return 'This computer stopped asking the server.';
    }

    /**
     * @return array<int, float>
     */
    private function quantities(string $field): array
    {
        $quantities = [];

        foreach ((array) $this->request->getPost($field) as $key => $value) {
            $parsed = is_string($value) && trim($value) !== '' ? parse_quantity(trim($value)) : 0;
            if (! is_numeric($parsed) || $parsed < 0) {
                throw new DomainException('Enter the quantities as numbers.');
            }
            $quantities[(int) $key] = round((float) $parsed, 3);
        }

        return $quantities;
    }

    private function mayUse(int $location): bool
    {
        return array_key_exists($location, model(Stock_location::class)->get_allowed_locations('items'));
    }

    private function hasRecords(int $branchId): bool
    {
        return $this->db->table('branch_sales')->where('branch_id', $branchId)->countAllResults() > 0
            || $this->db->table('branch_documents')->where('branch_id', $branchId)->countAllResults() > 0;
    }

    /**
     * @return array{int, string}
     */
    private function person(): array
    {
        $person = model(Employee::class)->get_logged_in_employee_info();

        return [(int) $person->person_id, trim($person->first_name . ' ' . $person->last_name)];
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return array_column($this->branches->getAllOrdered(), 'name', 'code');
    }

    /**
     * @return array{string, string}
     */
    private function period(): array
    {
        $read = fn (string $key, string $default): string => ($time = strtotime((string) $this->request->getGet($key))) !== false ? date('Y-m-d', $time) : $default;
        $from = $read('from', date('Y-m-01'));
        $to   = $read('to', date('Y-m-d'));

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    private function to(string $path, string $message, bool $ok = true): RedirectResponse
    {
        return redirect()->to(base_url($path))->with($ok ? 'message' : 'error', $message);
    }

    private function page(string $view, string $title, array $data): string
    {
        $queue = new Background_queue($this->db);

        return view('branches/' . $view, $data + [
            'title'  => $title,
            'tab'    => $view,
            'role'   => $this->settings->role(),
            'join'   => (new Join_request($this->db))->status(),
            'health' => [
                'worker'  => $queue->isWorkerRunning(),
                'pending' => (new Branch_sync($this->db))->pending(),
                'last_ok' => (int) $this->settings->get('sync_last_ok', '0'),
                'error'   => $this->settings->get('sync_last_error'),
            ],
        ]);
    }
}
