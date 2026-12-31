<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Customer_tab;
use App\Libraries\Layby_lib;
use App\Libraries\Layby_reminder;
use App\Libraries\Layby_sale;
use App\Models\Customer;
use App\Models\Laybyinstallment;
use App\Models\Laybypayment;
use App\Models\Laybyplan;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;

/**
 * Layby / Installment Payment Plan module.
 *
 * Create layby plans, track installments, record payments,
 * manage overdue accounts.
 */
class Laybys extends Secure_Controller
{
    protected Laybyplan $laybyPlan;
    protected Laybyinstallment $installment;
    protected Customer $customer;

    public function __construct()
    {
        parent::__construct('laybys');
        $this->laybyPlan   = model(Laybyplan::class);
        $this->installment = model(Laybyinstallment::class);
        $this->customer    = model(Customer::class);
    }

    /**
     * GET /laybys — Dashboard with summary + list
     */
    public function index()
    {
        $data['title']         = lang('Laybys.title');
        $data['status_counts'] = $this->laybyPlan->getStatusCounts();
        $data['summary']       = $this->laybyPlan->getSummary();
        $data['laybys']        = $this->laybyPlan->select("layby_plans.*, TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS customer_name, p.phone_number")
            ->join('people AS p', 'p.person_id = layby_plans.customer_id', 'left')->orderBy('layby_plans.start_date', 'DESC')->orderBy('layby_plans.id', 'DESC')->findAll();
        $data['overdue']       = $this->installment->getOverdue();
        $data['upcoming']      = $this->installment->getUpcoming(14);

        $data['remind'] = $this->mayRemind() ? count((new Layby_reminder())->late()) : 0;

        echo view('laybys/index', $data);
    }

    /**
     * GET /laybys/view/(:num) — Layby detail + installment schedule
     */
    public function view(int $id = 0)
    {
        $data['layby'] = $this->laybyPlan->find($id);
        if (! $data['layby']) {
            return redirect()->to('/laybys');
        }

        $data['title']           = lang('Laybys.detail') . ' ' . $data['layby']->layby_number;
        $data['installments']    = $this->installment->getByLayby($id);
        $data['customer']        = $this->customer->get_info((int) $data['layby']->customer_id);
        $data['payment_methods'] = ['cash', 'ecocash', 'card', 'bank_transfer', 'pesepay'];
        $data['payments']        = model(Laybypayment::class)->forLayby($id);
        $data['goods']           = Customer_tab::is($data['layby']) ? [] : (new Layby_sale())->goods((int) $data['layby']->sale_id);
        $data['salesperson']     = $data['layby']->employee_id ? $this->employee->get_info((int) $data['layby']->employee_id) : null;

        $data['may_remind']    = $this->mayRemind();
        $data['last_reminder'] = (new Layby_reminder())->last($id);

        echo view('laybys/view', $data);
    }

    /**
     * Reminders go to customers in the shop's name, so only an administrator sends them.
     */
    private function mayRemind(): bool
    {
        return $this->employee->isAdmin((int) $this->session->get('person_id'));
    }

    /**
     * POST /laybys/remind/(:num): ask one customer on WhatsApp to come and pay.
     */
    public function remind(int $id = 0): ResponseInterface
    {
        $back = redirect()->to('/laybys/view/' . $id);
        if (! $this->mayRemind()) {
            return $back->with('error', 'Only an administrator can send reminders.');
        }

        try {
            (new Layby_reminder())->send($id, (int) $this->session->get('person_id'));
        } catch (DomainException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('message', 'The WhatsApp reminder is on its way.');
    }

    /**
     * POST /laybys/remind_late: everyone whose payment is late.
     */
    public function remindLate(): ResponseInterface
    {
        $back = redirect()->to('/laybys');
        if (! $this->mayRemind()) {
            return $back->with('error', 'Only an administrator can send reminders.');
        }
        $reminder = new Layby_reminder();
        $sent     = 0;

        foreach ($reminder->late() as $id) {
            try {
                $reminder->send($id, (int) $this->session->get('person_id'));
                $sent++;
            } catch (DomainException $e) {
                return $back->with('error', $e->getMessage());
            }
        }

        return $back->with('message', $sent === 0 ? 'Nobody is left to remind today.' : "{$sent} WhatsApp reminders are on their way.");
    }

    /**
     * GET /laybys/history/(:num): everything one customer put on layby and paid.
     */
    public function history(int $customerId = 0)
    {
        if ($customerId < 1 || ! $this->customer->exists($customerId)) {
            return redirect()->to('/laybys');
        }
        $laybys = $this->laybyPlan->where('customer_id', $customerId)->orderBy('start_date', 'ASC')->orderBy('id', 'ASC')->findAll();

        foreach ($laybys as $layby) {
            $layby->items = $this->itemsOf($layby);
        }

        return view('laybys/history', ['customer' => $this->customer->get_info($customerId), 'laybys' => $laybys, 'payments' => model(Laybypayment::class)->forCustomer($customerId)]);
    }

    /**
     * GET /laybys/voucher/(:num): receipt voucher for one payment
     */
    public function voucher(int $paymentId = 0)
    {
        $voucher = (new Customer_tab())->voucher($paymentId);

        return $voucher === null ? redirect()->to('/laybys') : view('partial/receipt_voucher', $voucher);
    }

    /**
     * What was put away, one text per item.
     *
     * @return list<string>
     */
    private function itemsOf(object $layby): array
    {
        if (Customer_tab::is($layby)) {
            $lines = array_filter($this->installment->getByLayby((int) $layby->id), static fn (object $line): bool => (float) $line->amount_due !== 0.0);

            return array_values(array_map(fn (object $line): string => trim($line->notes . ': ' . implode(', ', $this->soldIn((int) $line->sale_id)), ': ') . ' (' . to_currency($line->amount_due) . ')', $lines));
        }
        $db   = db_connect();
        $sale = (int) $layby->sale_id;
        // Laybys of the old till are linked to their sale by its old number.
        if ($sale === 0 && preg_match('/^OLD-(\d+)$/', $layby->layby_number, $m) === 1) {
            $sale = (int) ($db->table('sales')->select('sale_id')->where('customer_id', $layby->customer_id)->where('comment', 'Old till sale ' . $m[1])->get()->getRow()->sale_id ?? 0);
        }
        $items = $this->soldIn($sale);

        return $items !== [] ? $items : array_values(array_filter([trim((string) $layby->notes)]));
    }

    /**
     * @return list<string>
     */
    private function soldIn(int $sale): array
    {
        $rows = $sale === 0 ? [] : db_connect()->table('sales_items AS l')->select('i.name, l.description, l.quantity_purchased')->join('items AS i', 'i.item_id = l.item_id')->where('l.sale_id', $sale)->orderBy('l.line', 'ASC')->get()->getResult();

        return array_map(static fn (object $row): string => (float) $row->quantity_purchased . ' x ' . $row->name . ((string) $row->description === '' || $row->description === $row->name ? '' : ", {$row->description}"), $rows);
    }

    /**
     * GET /laybys/new — Create new layby
     */
    public function new()
    {
        $goods = new Layby_sale();

        $data['title']        = lang('Laybys.new_layby');
        $data['layby']        = null;
        $data['customers']    = $this->customer->get_all()->getResult();
        $data['employees']    = $this->employee->get_all()->getResult();
        $data['places']       = $goods->places();
        $data['change_price'] = $goods->mayChangePrice((int) $this->session->get('person_id'));
        $data['person_id']    = (int) $this->session->get('person_id');

        echo view('laybys/form', $data);
    }

    /**
     * GET /laybys/items?term= — goods to put on a layby
     */
    public function items(): ResponseInterface
    {
        $term = $this->request->getGet('term');

        return $this->response->setJSON((new Layby_sale())->search(is_string($term) ? trim($term) : ''));
    }

    /**
     * GET /laybys/edit/(:num)
     */
    public function edit(int $id = 0)
    {
        $data['layby'] = $this->laybyPlan->find($id);
        if (! $data['layby']) {
            return redirect()->to('/laybys');
        }
        if (Customer_tab::is($data['layby'])) {
            return redirect()->to('/laybys/view/' . $id);
        }

        $data['title']     = lang('Laybys.edit_layby') . ' #' . $data['layby']->layby_number;
        $data['customers'] = $this->customer->get_all()->getResult();
        $data['employees'] = $this->employee->get_all()->getResult();

        echo view('laybys/form', $data);
    }

    /**
     * POST /laybys/save — Save layby plan + generate installments
     */
    public function save()
    {
        $id = (int) $this->request->getPost('id');

        try {
            $input = $this->request->getPost([
                'customer_id', 'employee_id', 'total_amount', 'deposit_amount', 'interest_rate',
                'installment_count', 'frequency', 'start_date', 'document_signed', 'notes',
                'location_id', 'deposit_method', 'deposit_reference',
            ]);
            if ($id > 0) {
                $laybyId = (new Layby_lib())->savePlan($this->fixedBySale($id) + $input, $id);
            } else {
                $lines   = $this->request->getPost('items');
                $laybyId = (new Layby_sale())->open($input, is_array($lines) ? array_values($lines) : [], (int) $this->session->get('person_id'));
            }
        } catch (DomainException $e) {
            return redirect()->to($id > 0 ? '/laybys/edit/' . $id : '/laybys/new')->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to('/laybys/view/' . $laybyId)->with('message', lang('Laybys.saved'));
    }

    /**
     * What the goods on a layby cost and what was paid at the till can't be typed over.
     *
     * @return array<string, mixed>
     */
    private function fixedBySale(int $id): array
    {
        $layby = $this->laybyPlan->find($id);

        return $layby === null || (int) $layby->sale_id < 1 ? [] : ['customer_id' => $layby->customer_id, 'total_amount' => $layby->total_amount, 'deposit_amount' => $layby->deposit_amount];
    }

    /**
     * POST /laybys/pay/(:num) — Record a payment on an installment
     */
    public function pay(int $installmentId = 0)
    {
        $layby = $this->installment->find($installmentId);
        $back  = $layby === null ? '/laybys' : '/laybys/view/' . $layby->layby_id;

        try {
            (new Layby_lib())->pay(
                $installmentId,
                (float) $this->request->getPost('amount'),
                (string) ($this->request->getPost('payment_method') ?: 'cash'),
                $this->request->getPost('reference_number'),
                (int) $this->session->get('person_id'),
            );
        } catch (DomainException $e) {
            return redirect()->to($back)->with('error', $e->getMessage());
        }

        return redirect()->to($back)->with('message', lang('Laybys.payment_recorded'))->with('voucher', model(Laybypayment::class)->selectMax('id')->where('layby_id', $layby->layby_id)->first()->id);
    }

    /**
     * POST /laybys/cancel/(:num)
     */
    public function cancel(int $id = 0)
    {
        $layby = $this->laybyPlan->find($id);
        if ($layby === null || Customer_tab::is($layby)) {
            return redirect()->to($layby === null ? '/laybys' : '/laybys/view/' . $id)->with('error', 'A tab cannot be cancelled. Delete the sale instead, and it comes off the tab.');
        }
        if (! in_array($layby->status, ['active', 'overdue'], true)) {
            return redirect()->to('/laybys/view/' . $id)->with('error', 'Only an open layby can be cancelled.');
        }
        if ((int) $layby->sale_id > 0) {
            try {
                (new Layby_sale())->cancel((int) $layby->sale_id, (int) $this->session->get('person_id'));
            } catch (DomainException $e) {
                return redirect()->to('/laybys/view/' . $id)->with('error', $e->getMessage());
            }
        }
        $this->laybyPlan->update($id, ['status' => 'cancelled']);

        return redirect()->to('/laybys/view/' . $id)->with('message', lang('Laybys.cancelled') . ((int) $layby->sale_id > 0 ? ' The goods are back in stock.' : ''));
    }

    /**
     * POST /laybys/mark_signed/(:num) — Mark document as signed
     */
    public function markSigned(int $id = 0)
    {
        $this->laybyPlan->update($id, ['document_signed' => 1]);

        return redirect()->to('/laybys/view/' . $id)->with('message', lang('Laybys.document_signed'));
    }
}
