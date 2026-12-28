<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Layby_lib;
use App\Models\Customer;
use App\Models\Laybyinstallment;
use App\Models\Laybyplan;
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
        $data['laybys']        = $this->laybyPlan->orderBy('created_at', 'DESC')->findAll();
        $data['overdue']       = $this->installment->getOverdue();
        $data['upcoming']      = $this->installment->getUpcoming(14);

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
        $data['payment_methods'] = ['cash', 'debit_card', 'credit_card', 'bank_transfer', 'ecocash', 'pesepay'];

        echo view('laybys/view', $data);
    }

    /**
     * GET /laybys/new — Create new layby
     */
    public function new()
    {
        $data['title']     = lang('Laybys.new_layby');
        $data['layby']     = null;
        $data['customers'] = $this->customer->get_all()->getResult();
        $data['employees'] = $this->employee->get_all()->getResult();

        echo view('laybys/form', $data);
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
            $laybyId = (new Layby_lib())->savePlan($this->request->getPost([
                'customer_id', 'employee_id', 'total_amount', 'deposit_amount', 'interest_rate',
                'installment_count', 'frequency', 'start_date', 'document_signed', 'notes',
            ]), $id);
        } catch (DomainException $e) {
            return redirect()->to($id > 0 ? '/laybys/edit/' . $id : '/laybys/new')->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to('/laybys/view/' . $laybyId)->with('message', lang('Laybys.saved'));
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
            );
        } catch (DomainException $e) {
            return redirect()->to($back)->with('error', $e->getMessage());
        }

        return redirect()->to($back)->with('message', lang('Laybys.payment_recorded'));
    }

    /**
     * POST /laybys/cancel/(:num)
     */
    public function cancel(int $id = 0)
    {
        $this->laybyPlan->update($id, ['status' => 'cancelled']);

        return redirect()->to('/laybys')->with('message', lang('Laybys.cancelled'));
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
