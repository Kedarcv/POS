<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Ecocash_lib;
use App\Libraries\Layby_lib;
use App\Libraries\Print_prices;
use App\Libraries\Print_shop;
use App\Libraries\Sync\Job_links;
use App\Libraries\Print_workload;
use App\Libraries\Print_job_files;
use App\Libraries\Print_till;
use App\Libraries\Returns;
use App\Libraries\Till_payments;
use App\Libraries\Customer_tab;
use App\Libraries\Email_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Libraries\Zimra_lib;
use App\Models\Customer;
use App\Models\Externalpayment;
use App\Models\Printjob;
use App\Models\Printjobfile;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\Giftcard;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Config\OSPOS;
use DomainException;
use ReflectionException;
use stdClass;

class Sales extends Secure_Controller
{
    protected $helpers = ['file'];
    private Barcode_lib $barcode_lib;
    private Email_lib $email_lib;
    private Sale_lib $sale_lib;
    private Tax_lib $tax_lib;
    private Token_lib $token_lib;
    private Customer $customer;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Employee $employee;
    private Item $item;
    private Item_kit $item_kit;
    private Sale $sale;
    private Stock_location $stock_location;
    private Zimra_lib $zimra_lib;
    private Till_payments $till_payments;
    private Print_till $print_till;
    private Returns $returns;
    private array $config;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib = new Email_lib();
        $this->sale_lib = new Sale_lib();
        $this->tax_lib = new Tax_lib();
        $this->token_lib = new Token_lib();
        $this->zimra_lib = new Zimra_lib();
        $this->till_payments = new Till_payments();
        $this->returns = new Returns();
        $this->config = config(OSPOS::class)->settings;

        $this->customer = model(Customer::class);
        $this->sale = model(Sale::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->stock_location = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->employee = model(Employee::class);
        $this->print_till = new Print_till();
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->session->set('allow_temp_items', 1);
        return $this->reload();
    }

    /**
     * Load the sale edit modal. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function getManage(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        } else {
            $data['table_headers'] = get_sales_manage_table_headers();

            $data['filters'] = [
                'only_cash'         => lang('Sales.cash_filter'),
                'only_ecocash'      => lang('Sales.ecocash'),
                'only_card'         => lang('Sales.card'),
                'only_bank_transfer'=> lang('Sales.bank_transfer'),
                'only_due'          => lang('Sales.due_filter'),
                'only_invoices'     => lang('Sales.invoice_filter'),
                'selected_customer' => lang('Sales.selected_customer')
            ];

            if ($this->sale_lib->get_customer() != -1) {
                $selectedFilters = ['selected_customer'];
                $data['customer_selected'] = true;
            } else {
                $data['customer_selected'] = false;
                $selectedFilters = [];
            }

            // Restore filters from URL query string
            $filters = restoreTableFilters($this->request);
            if (!empty($filters['selected_filters'])) {
                $selectedFilters = array_merge($selectedFilters, $filters['selected_filters']);
            }
            if (isset($filters['start_date'])) {
                $data['start_date'] = $filters['start_date'];
            }
            if (isset($filters['end_date'])) {
                $data['end_date'] = $filters['end_date'];
            }
            $data['selected_filters'] = $selectedFilters;

            return view('sales/manage', $data);
        }
    }

    /**
     * @param int $row_id
     * @return ResponseInterface
     */
    public function getRow(int $row_id): ResponseInterface
    {
        $sale_info = $this->sale->get_info($row_id)->getRow() ?? throw PageNotFoundException::forPageNotFound();
        $data_row = get_sale_data_row($sale_info);

        return $this->response->setJSON($data_row);
    }

    /**
     * @return void
     */
    public function getSearch(): ResponseInterface
    {
        $search = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort = $this->sanitizeSortColumn(sales_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'sale_id');
        $order = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'          => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_debit'        => false,
            'only_bank_transfer'=> false,
            'only_wallet'       => false,
            'only_invoices'     => $this->config['invoice_enable'] && $this->request->getGet('only_invoices', FILTER_SANITIZE_NUMBER_INT),
            'is_valid_receipt'  => $this->sale->isValidReceipt($search)
        ];

        // Check if any filter is set in the multiselect dropdown
        $request_filters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);
        $filters = array_merge($filters, $request_filters);

        $sales = $this->sale->search($search, $filters, $limit, $offset, $sort, $order);
        $total_rows = $this->sale->get_found_rows($search, $filters);
        $payments = $this->sale->get_payments_summary($search, $filters);
        $payment_summary = get_sales_manage_payments_summary($payments);

        $data_rows = [];
        foreach ($sales->getResult() as $sale) {
            $data_rows[] = get_sale_data_row($sale);
        }

        if ($total_rows > 0) {
            $data_rows[] = get_sale_data_last_row($sales);
        }

        return $this->response->setJSON(['total' => $total_rows, 'rows' => $data_rows, 'payment_summary' => $payment_summary]);
    }

    /**
     * Gets search suggestions for an item or item kit. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $suggestions = [];
        $receipt = $search = $this->request->getGet('term') != ''
            ? $this->request->getGet('term')
            : null;

        if ($this->sale_lib->get_mode() == 'return' && $this->sale->isValidReceipt($receipt)) {
            // If a valid receipt or invoice was found the search term will be replaced with a receipt number (POS #)
            $suggestions[] = $receipt;
        }
        $suggestions = array_merge($suggestions, $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true));
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    /**
     * @return ResponseInterface
     */
    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getPost('term') != ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): ResponseInterface|string
    {
        $customer_id = (int)$this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customer_id)) {
            $this->sale_lib->set_customer($customer_id);
            $discount = $this->customer->get_info($customer_id)->discount;
            $discount_type = $this->customer->get_info($customer_id)->discount_type;

            // Apply customer default discount to items that have 0 discount
            if ($discount != '') {
                $this->sale_lib->apply_customer_discount($discount, $discount_type);
            }
        }

        return $this->reload();
    }

    /**
     * Changes the sale mode in the register to carry out different types of sales
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postChangeMode(): ResponseInterface|string
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->sale_lib->cross_to((string) $mode);
        $this->sale_lib->set_mode($mode);

        if ($mode == 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode == 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } elseif ($mode == 'sale_work_order') {
            $this->sale_lib->set_sale_type(SALE_TYPE_WORK_ORDER);
        } elseif ($mode == 'sale_invoice') {
            $this->sale_lib->set_sale_type(SALE_TYPE_INVOICE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $released_dinner_table = $this->sale_lib->get_dinner_table();
            $occupied = $this->dinner_table->is_occupied($released_dinner_table);

            if ($occupied && ($occupied_dinner_table != $released_dinner_table)) {
                $this->dinner_table->swap_tables($released_dinner_table, $occupied_dinner_table);
            }

            $this->sale_lib->set_dinner_table($occupied_dinner_table);
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        if (!$stock_location || $stock_location == $this->sale_lib->get_sale_location()) {
            // TODO: The code below was removed in 2017 by @steveireland. We either need to reinstate some of it or remove this entire if block but we can't leave an empty if block
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * @param int $sale_type
     * @return ResponseInterface|string
     */
    public function change_register_mode(int $sale_type): ResponseInterface|string
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE => 'sale_quote',
            SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SALE_TYPE_INVOICE => 'sale_invoice',
            SALE_TYPE_RETURN => 'return',
            default => 'sale' // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);
        return $this->reload();
    }


    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        $this->sale_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): ResponseInterface|string
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @return ResponseInterface
     */
    public function postSetPaymentType(): ResponseInterface|string    // TODO: This function does not appear to be called anywhere in the code.
    {
        $this->sale_lib->set_payment_type($this->request->getPost('selected_payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->reload();
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') != 'false');
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): ResponseInterface
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): ResponseInterface
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add a payment to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface|string
    {
        // Say so before money is taken, not after.
        $refused = $this->sale_lib->check_till_rule();
        if ($refused !== null) {
            return $this->reload(['error' => $refused]);
        }

        $data = [];
        $giftcard = model(Giftcard::class);
        $paymentType = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($paymentType === lang('Sales.giftcard')) {
            $rules    = ['amount_tendered' => 'trim|required|integer']; //For giftcards, amount_tendered becomes the giftcard number which must be an integer
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        } elseif (in_array($paymentType, get_reference_code_payment_types())) {
            $min      = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max      = (int)($this->config['payment_reference_code_max'] ?? 20);
            $rules    = [
                'amount_tendered' => 'trim|required|decimal_locale',
                'reference_code'  => $this->is_gateway_reference() ? 'required' : "required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'amount_tendered' => [
                    'required'   => lang('Sales.must_enter_numeric'),
                ],
                'reference_code'  => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
        } else {
            $rules    = ['amount_tendered' => 'trim|required|decimal_locale'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric')];
        }

        if (!$this->validate($rules, $messages)) {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.must_enter_numeric');
        } elseif (($problem = $this->find_payment_problem($paymentType)) !== null) {
            $data['error'] = $problem;
        } else {
            if ($paymentType === lang('Sales.giftcard')) {
                // For giftcard payments, the register input amount_tendered becomes the giftcard number
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcardNumber = $amountTendered;

                $payments = $this->sale_lib->getPayments();
                $paymentType = $paymentType . ':' . $giftcardNumber;
                $currentPaymentsWithGiftcard = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                $currentGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber);
                $currentGiftcardCustomer = $giftcard->get_giftcard_customer($giftcardNumber);
                $customerId = $this->sale_lib->get_customer();

                if (isset($currentGiftcardCustomer) && $currentGiftcardCustomer != $customerId && $currentGiftcardCustomer != null) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcardNumber]);
                } elseif (($currentGiftcardValue - $currentPaymentsWithGiftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $currentGiftcardValue]);
                } else {
                    $newGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber) - $this->sale_lib->get_amount_due();
                    $newGiftcardValue = max($newGiftcardValue, 0);
                    $this->sale_lib->set_giftcard_remainder($newGiftcardValue);
                    $newGiftcardValue = to_currency($newGiftcardValue);
                    $data['warning'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $newGiftcardValue]);
                    $amountTendered = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcardNumber));

                    $this->sale_lib->addPayment($paymentType, $amountTendered);
                }
            } elseif ($paymentType === lang('Sales.rewards')) {
                $customerId = $this->sale_lib->get_customer();
                $packageId = $this->customer->get_info($customerId)->package_id;
                if (!empty($packageId)) {
                    $points = $this->customer->get_info($customerId)->points;
                    $points = ($points == null ? 0 : $points);

                    $payments = $this->sale_lib->getPayments();
                    $currentPaymentsWithRewards = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                    $curRewardsValue = $points;

                    if (($curRewardsValue - $currentPaymentsWithRewards) <= 0) {
                        $data['error'] = lang('Sales.rewards_remaining_balance') . to_currency($curRewardsValue);
                    } else {
                        $newRewardValue = $points - $this->sale_lib->get_amount_due();
                        $newRewardValue = max($newRewardValue, 0);
                        $this->sale_lib->set_rewards_remainder($newRewardValue);
                        $newRewardValue = str_replace('$', '\$', to_currency($newRewardValue));
                        $data['warning'] = lang('Sales.rewards_remaining_balance') . $newRewardValue;
                        $amountTendered = min($this->sale_lib->get_amount_due(), $points);

                        $this->sale_lib->addPayment($paymentType, $amountTendered);
                    }
                }
            } elseif ($paymentType === lang('Sales.cash')) {
                $amountDue = $this->sale_lib->get_total();
                $salesTotal = $this->sale_lib->get_total(false);
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->addPayment($paymentType, $amountTendered);
                $cashAdjustmentAmount = $amountDue - $salesTotal;
                if ($cashAdjustmentAmount <> 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->addPayment(lang('Sales.cash_adjustment'), $cashAdjustmentAmount, null, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $referenceCode = trim((string) $this->request->getPost('reference_code'));
                $this->sale_lib->addPayment($paymentType, $amountTendered, $referenceCode !== '' ? $referenceCode : null);

                if ($paymentType === lang('Sales.layby')) {
                    $this->session->set('sales_layby', [
                        'installment_count' => (int) $this->request->getPost('layby_installment_count'),
                        'frequency'         => (string) $this->request->getPost('layby_frequency'),
                    ]);
                }
            }
        }

        // "Payment made" (cash received / confirmed mobile payment) submits
        // the payment and completes the sale in one step, so the receipt
        // prints immediately. Only complete when the payment actually covers
        // what is still due — a split/partial payment still returns to the
        // register.
        if (empty($data['error'])
            && $this->request->getPost('complete_after_payment') == 1
            && $this->is_fully_paid()) {
            return $this->postComplete();
        }

        return $this->reload($data);
    }

    private function is_fully_paid(): bool
    {
        $cart = $this->sale_lib->get_cart();

        return (bool) $this->sale_lib->get_totals($this->tax_lib->get_taxes($cart)[0])['payments_cover_total'];
    }

    /**
     * Is the posted reference one that the EcoCash gateway gave us? Those are
     * already known to be real, so the length rules for typed codes do not apply.
     */
    private function is_gateway_reference(): bool
    {
        $reference = trim((string) $this->request->getPost('reference_code'));

        return $reference !== '' && model(Externalpayment::class)->getByReference($reference) !== null;
    }

    /**
     * The reason a payment that passed the format checks still cannot be
     * accepted, or null when it is fine.
     */
    private function find_payment_problem(string $payment_type): ?string
    {
        if (count($this->sale_lib->get_cart()) === 0) {
            return lang('Sales.no_items_in_cart');
        }
        if ($payment_type === lang('Sales.giftcard') || $payment_type === lang('Sales.rewards')) {
            return null; // Their amount comes from the card or the points balance.
        }
        if (! array_key_exists(html_entity_decode($payment_type, ENT_QUOTES), $this->sale->get_payment_options())) {
            return lang('Sales.must_enter_numeric');
        }

        if ($this->sale_lib->get_mode() === 'return' && ($problem = $this->return_problem()) !== null) {
            return $problem;
        }

        $amount    = (string) parse_decimals($this->request->getPost('amount_tendered'));
        $direction = $this->sale_lib->get_mode() === 'return' ? -1 : 1;
        $is_free   = bccomp($this->sale_lib->get_total(), '0', totals_decimals()) === 0;
        if (! is_numeric($amount) || (bccomp($amount, '0', totals_decimals()) !== $direction && ! $is_free)) {
            return lang('Sales.payment_amount_invalid');
        }

        $needs_customer = in_array($payment_type, [lang('Sales.due'), lang('Sales.layby'), lang('Sales.tab')], true);
        if ($needs_customer && $this->sale_lib->get_customer() === NEW_ENTRY) {
            return lang('Sales.payment_needs_customer', [$payment_type]);
        }
        if ($payment_type === lang('Sales.tab')) {
            if ($direction > 0 && bccomp($amount, (string) $this->sale_lib->get_amount_due(), totals_decimals()) > 0) {
                return 'Only what is left to pay can go on the tab.';
            }
            // Money back can only come off a tab that has it on.
            $owed = array_sum(array_map(static fn (array $account): float => $account['tab'] ? $account['balance'] : 0.0, (new Customer_tab())->accounts($this->sale_lib->get_customer())));
            if ($direction < 0 && round($owed + (float) $amount, 2) < 0) {
                return 'Their tab only has ' . to_currency(max(0, $owed)) . ' on it. Give the rest back another way.';
            }
        }
        if ($payment_type === lang('Sales.layby') && (int) $this->request->getPost('layby_installment_count') < 1) {
            return lang('Sales.layby_installments_required');
        }

        $gateway = $this->till_payments->gatewayFor($payment_type);
        if ($gateway !== null) {
            try {
                $this->till_payments->assertUsable(
                    $gateway,
                    trim((string) $this->request->getPost('reference_code')),
                    $amount,
                    array_column($this->sale_lib->getPayments(), 'reference_code'),
                );
            } catch (DomainException $e) {
                return $e->getMessage();
            }
            // Nothing checks a typed code, so somebody has to say they saw the money.
            if ($gateway === 'ecocash' && $direction > 0 && ! $this->is_gateway_reference() && $this->request->getPost('ecocash_seen') !== '1') {
                return lang('Sales.ecocash_not_seen');
            }
        }

        return null;
    }

    /**
     * Multiple Payments. Used in app/Views/sales/register.php
     *
     * @param string $payment_id
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDeletePayment(string $payment_id): ResponseInterface|string
    {
        helper('url');

        $this->sale_lib->delete_payment(base64url_decode($payment_id));

        return $this->reload();
    }

    /**
     * Add an item to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postAdd(): ResponseInterface|string
    {
        $data = [];

        $discount = $this->config['default_sales_discount'];
        $discount_type = $this->config['default_sales_discount_type'];

        // Check if any discount is assigned to the selected customer
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id != NEW_ENTRY) {
            // Load the customer discount if any
            $customer_discount = $this->customer->get_info($customer_id)->discount;
            $customer_discount_type = $this->customer->get_info($customer_id)->discount_type;
            if ($customer_discount != '') {
                $discount = $customer_discount;
                $discount_type = $customer_discount_type;
            }
        }

        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $job = model(Printjob::class)->where('job_number', strtoupper(trim((string) $item_id_or_number_or_item_kit_or_receipt)))->first();
        if ($job !== null && $this->sale_lib->get_mode() !== 'return') {
            return $this->pay_print_job($job);
        }
        if ($job === null && $this->sale_lib->get_mode() !== 'return' && preg_match('/^PRINT-[A-Z0-9-]*\d{4}-\d+$/i', trim((string) $item_id_or_number_or_item_kit_or_receipt)) === 1 && $this->print_till->canAskServer()) {
            return $this->pay_server_job(trim((string) $item_id_or_number_or_item_kit_or_receipt));
        }
        $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
        $mode = $this->sale_lib->get_mode();
        $quantity = ($mode == 'return') ? -$quantity : $quantity;
        $item_location = $this->sale_lib->get_sale_location();

        if ($mode == 'return' && $this->sale->isValidReceipt($item_id_or_number_or_item_kit_or_receipt)) {
            return $this->open_return($item_id_or_number_or_item_kit_or_receipt);
        } elseif ($this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            // Add kit item to order if one is assigned
            $pieces = explode(' ', $item_id_or_number_or_item_kit_or_receipt);

            $item_kit_id = (count($pieces) > 1) ? $pieces[1] : $item_id_or_number_or_item_kit_or_receipt;
            $item_kit_info = $this->item_kit->get_info($item_kit_id);
            $kit_item_id = $item_kit_info->kit_item_id;
            $kit_price_option = $item_kit_info->price_option;
            $kit_print_option = $item_kit_info->print_option; // 0-all, 1-priced, 2-kit-only

            if ($discount_type == $item_kit_info->kit_discount_type) {
                if ($item_kit_info->kit_discount > $discount) {
                    $discount = $item_kit_info->kit_discount;
                }
            } else {
                $discount = $item_kit_info->kit_discount;
                $discount_type = $item_kit_info->kit_discount_type;
            }

            $print_option = PRINT_ALL; // Always include in list of items on invoice // TODO: This variable is never used in the code

            if (!empty($kit_item_id)) {
                if (!$this->sale_lib->add_item($kit_item_id, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, $price)) {
                    $data['error'] = $this->sale_lib->refusal();
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($item_kit_id, $item_location);
                }
            }

            // Add item kit items to order
            $stock_warning = null;
            if (!$this->sale_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning)) {
                $data['error'] = $this->sale_lib->refusal();
            } elseif ($stock_warning != null) {
                $data['warning'] = $stock_warning;
            }
        } else {
            if ($item_id_or_number_or_item_kit_or_receipt == '' || !$this->sale_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, $price)) {
                $data['error'] = $this->sale_lib->refusal();
            } else {
                $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number_or_item_kit_or_receipt, $item_location);
            }
        }

        return $this->reload($data);
    }

    /**
     * Take goods back from a sale: its number, "POS 12" or an invoice number.
     *
     * @noinspection PhpUnused
     */
    public function postReturnFrom(): ResponseInterface|string
    {
        $receipt = trim((string) $this->request->getPost('receipt'));
        if (ctype_digit($receipt)) {
            $receipt = 'POS ' . $receipt;
        }
        if ($this->sale_lib->get_mode() !== 'return' || ! $this->sale->isValidReceipt($receipt)) {
            return $this->reload(['error' => lang('Sales.return_not_found')]);
        }

        return $this->open_return($receipt);
    }

    private function open_return(string $receipt): ResponseInterface|string
    {
        $sale_id = (int) explode(' ', trim($receipt))[1];
        $refused = $this->returns->refuse($sale_id);
        if ($refused !== null) {
            return $this->reload(['error' => $refused]);
        }
        $this->sale_lib->empty_payments();
        $this->sale_lib->clear_return();
        $this->sale_lib->return_entire_sale('POS ' . $sale_id);

        return $this->reload();
    }

    /**
     * Why the goods came back.
     *
     * @noinspection PhpUnused
     */
    public function postSetReturn(): ResponseInterface
    {
        $reason = (string) $this->request->getPost('reason');
        $known  = in_array($reason, Returns::REASONS, true) && $this->sale_lib->get_mode() === 'return';
        if ($known) {
            $this->sale_lib->set_return_reason($reason, mb_substr(trim((string) $this->request->getPost('note')), 0, 255));
        }

        return $this->response->setJSON(['success' => $known]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postSetRestock(int $line): ResponseInterface
    {
        return $this->response->setJSON(['success' => $this->sale_lib->set_restock($line, $this->request->getPost('restock') === '1')]);
    }

    private function return_of(): ?int
    {
        return ((int) $this->session->get('sales_return_of')) ?: null;
    }

    private function return_problem(): ?string
    {
        return $this->returns->check(
            $this->sale_lib->get_cart(),
            $this->return_of(),
            $this->session->get('sales_return_reason'),
            (string) $this->session->get('sales_return_note'),
        );
    }

    /**
     * Whether a line in the cart gets a ZIMRA fiscal receipt.
     *
     * @noinspection PhpUnused
     */
    public function postSetFiscal(int $line): ResponseInterface
    {
        return $this->response->setJSON(['success' => $this->sale_lib->set_fiscal($line, $this->request->getPost('fiscal') === '1')]);
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * @param string $line
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): ResponseInterface|string
    {
        $data = [];

        $rules = [
            'price'    => 'trim|required|decimal_locale|nonNegativeDecimal',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale|nonNegativeDecimal',
        ];

        $messages = [
            'price' => [
                'nonNegativeDecimal' => lang('Sales.negative_price_invalid'),
            ],
            'discount' => [
                'nonNegativeDecimal' => lang('Sales.negative_discount_invalid'),
            ],
        ];

        if ($this->validate($rules, $messages)) {
            $description = (string) $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $serialnumber = (string) $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $price = parse_decimals($this->request->getPost('price'));
            $quantity = parse_decimals($this->request->getPost('quantity'));

            // The price field is only shown to employees who may change prices;
            // a posted price from anyone else is ignored.
            $person_id = $this->employee->get_logged_in_employee_info()->person_id;
            $cart_line = $this->sale_lib->get_cart()[$line] ?? null;
            if ($cart_line !== null && ! ($this->employee->has_grant('items', $person_id) && $this->employee->has_grant('sales_change_price', $person_id))) {
                $price = $cart_line['price'];
            }
            $discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount = $discount_type
                ? parse_quantity($this->request->getPost('discount'))
                : parse_decimals($this->request->getPost('discount'));
            $discount = $discount ?: 0;

            // Return mode legitimately uses negative quantities for refunds
            if ($this->sale_lib->get_mode() != 'return' && $quantity < 0) {
                $data['error'] = lang('Sales.negative_quantity_invalid');
                return $this->reload($data);
            }

            // Business logic: discount bounds depend on discount_type and item values
            if ($discount_type == PERCENT && $discount > 100) {
                $data['error'] = lang('Sales.discount_percent_exceeds_100');
                return $this->reload($data);
            }

            $precision = totals_decimals();
            if ($discount_type == FIXED && bccomp((string)$discount, bcmul((string)abs($quantity), (string)$price, $precision), $precision) > 0) {
                $data['error'] = lang('Sales.discount_exceeds_item_total');
                return $this->reload($data);
            }

            $item_location = (int) $this->request->getPost('location', FILTER_SANITIZE_NUMBER_INT);
            $discounted_total = $this->request->getPost('discounted_total') != ''
                ? parse_decimals($this->request->getPost('discounted_total') ?? '')
                : null;

            $this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total);

            $this->sale_lib->empty_payments();

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.error_editing_item');
        }

        return $this->reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @param int $item_id
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function getDeleteItem(int $item_id): ResponseInterface|string
    {
        $this->sale_lib->delete_item($item_id);

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getRemoveCustomer(): ResponseInterface|string
    {
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        return $this->reload();
    }

    /**
     * Complete and finalize a sale. Used in app/Views/sales/register.php
     *
     * @return string
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): ResponseInterface|string    // TODO: this function is huge.  Probably should be refactored.
    {
        $sale_id = $this->sale_lib->get_sale_id();
        $data = [];
        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $this->sale_lib->get_cart();

        if (count($data['cart']) === 0) {
            // A second click, or the page sent again after a refresh: show the
            // sale that was just made instead of an empty register.
            $last = $this->session->get('last_completed_sale');
            if (is_array($last) && time() - $last['time'] < 120) {
                return redirect()->to(site_url('sales/receipt/' . $last['sale_id']));
            }

            return $this->reload(['error' => lang('Sales.no_items_in_cart')]);
        }

        $refused = $this->sale_lib->check_till_rule() ?? $this->print_till->problem($data['cart']);
        if ($refused !== null) {
            return $this->reload(['error' => $refused]);
        }
        $data['cart'] = $this->sale_lib->get_cart();

        $data['include_hsn'] = (bool)$this->config['include_hsn'];
        $__time = time();
        $data['transaction_time'] = to_datetime($__time);
        $data['transaction_date'] = to_date($__time);
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');
        $data['comments'] = $this->sale_lib->get_comment();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $employee_info = $this->employee->get_info($employee_id);
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }

        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $this->sale_lib->is_invoice_mode();
        $data['cur_giftcard_value'] = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value'] = $this->sale_lib->get_rewards_remainder();
        $data['print_after_sale'] = $this->session->get('sales_print_after_sale');
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $data["invoice_number"] = $invoice_number;
        $work_order_number = $this->sale_lib->get_work_order_number();
        $data["work_order_number"] = $work_order_number;
        $quote_number = $this->sale_lib->get_quote_number();
        $data["quote_number"] = $quote_number;
        $customer_info = $this->_load_customer_data($customer_id, $data);

        if ($customer_info != null) {
            $data["customer_comments"] = $customer_info->comments;
            $data['tax_id'] = $customer_info->tax_id;
        }
        $tax_details = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding'] = $this->session->get('cash_rounding');
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        // Prevent negative total sales (fraud/theft vector) - returns can have negative totals for legitimate refunds
        if ($this->sale_lib->get_mode() != 'return' && bccomp($totals['total'], '0') < 0) {
            $data['error'] = lang('Sales.negative_total_invalid');
            return $this->reload($data);
        }

        // Goods only leave the shop when they are paid for. Quotes and work orders
        // are paid later, and an invoice may be, as long as we know who owes it.
        if (in_array($this->sale_lib->get_mode(), ['sale', 'return'], true) && ! $data['payments_cover_total']) {
            return $this->reload(['error' => lang('Sales.payment_not_cover_total')]);
        }
        $needs_customer = $this->sale_lib->is_invoice_mode()
            || array_intersect([lang('Sales.due'), lang('Sales.layby'), lang('Sales.tab')], array_column($data['payments'], 'payment_type')) !== [];
        if ($needs_customer && $customer_id === NEW_ENTRY) {
            return $this->reload(['error' => lang('Sales.payment_needs_customer', [$this->sale_lib->is_invoice_mode() ? lang('Sales.invoice') : lang('Sales.payment')])]);
        }

        $data['print_job_count'] = count((array) $this->session->get('sales_print_jobs'));
        $data['auto_print'] = $this->sale_lib->is_print_after_sale() || $this->has_electronic_payment($data['payments']);

        if ($data['cash_mode']) {    // TODO: Convert this to ternary notation
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change']
                    ]
                ];

                $data['payments'] += $payment;
            }
        }

        $data['print_price_info'] = true;

        if ($this->sale_lib->is_invoice_mode()) {
            $invoice_format = $this->config['sales_invoice_format'];

            // Generate final invoice number (if using the invoice in sales by receipt mode then the invoice number can be manually entered or altered in some way
            if (!empty($invoice_format) && $invoice_number == null) {
                // The user can retain the default encoded format or can manually override it.  It still passes through the rendering step.
                $invoice_number = $this->token_lib->render($invoice_format);
            }


            if ($sale_id == NEW_ENTRY && $this->sale->check_invoice_number_exists($invoice_number)) {
                $data['error'] = lang('Sales.invoice_number_duplicate', [$invoice_number]);
                return $this->reload($data);
            } else {
                $data['invoice_number'] = $invoice_number;
                $data['sale_status'] = COMPLETED;
                $sale_type = SALE_TYPE_INVOICE;

                $invoice_type = $this->config['invoice_type'];
                if (!Sale_lib::isValidInvoiceType($invoice_type)) {
                    $invoice_type = 'invoice';
                }
                $invoice_view = $invoice_type;

                // Save the data to the sales table
                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                $data['sale_id'] = 'POS ' . $data['sale_id_num'];

                // Resort and filter cart lines for printing
                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                if ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                } else {
                    $this->after_sale($data['sale_id_num'], $data);
                    $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                    $data['zimra'] = $this->fiscalize_sale((int) $data['sale_id_num'], $data['total']);
                    $this->sale_lib->clear_all();
                    return view('sales/' . $invoice_view, $data);
                }
            }
        } elseif ($this->sale_lib->is_work_order_mode()) {

            if (!($data['price_work_orders'] == 1)) {
                $data['print_price_info'] = false;
            }

            $data['sales_work_order'] = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');

            if ($work_order_number == null) {
                // Generate work order number
                $work_order_format = $this->config['work_order_format'];
                $work_order_number = $this->token_lib->render($work_order_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_work_order_number_exists($work_order_number)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');
                return $this->reload($data);
            } else {
                $data['work_order_number'] = $work_order_number;
                $data['sale_status'] = SUSPENDED;
                $sale_type = SALE_TYPE_WORK_ORDER;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                if ($data['sale_id_num'] == NEW_ENTRY) {
                    return $this->reload(['error' => lang('Sales.transaction_failed')]);
                }
                $this->link_print_jobs($data['sale_id_num']);
                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/work_order', $data);
            }
        } elseif ($this->sale_lib->is_quote_mode()) {
            $data['sales_quote'] = lang('Sales.quote');
            $data['quote_number_label'] = lang('Sales.quote_number');

            if ($quote_number == null) {
                // Generate quote number
                $quote_format = $this->config['sales_quote_format'];
                $quote_number = $this->token_lib->render($quote_format);
            }

            if ($sale_id == NEW_ENTRY && $this->sale->check_quote_number_exists($quote_number)) {
                $data['error'] = lang('Sales.quote_number_duplicate');
                return $this->reload($data);
            } else {
                $data['quote_number'] = $quote_number;
                $data['sale_status'] = SUSPENDED;
                $sale_type = SALE_TYPE_QUOTE;

                $data['sale_id_num'] = $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details);
                if ($data['sale_id_num'] == NEW_ENTRY) {
                    return $this->reload(['error' => lang('Sales.transaction_failed')]);
                }
                $this->link_print_jobs($data['sale_id_num']);
                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);
                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/quote', $data);
            }
        } else {
            // Save the data to the sales table
            $data['sale_status'] = COMPLETED;
            if ($this->sale_lib->is_return_mode()) {
                $sale_type = SALE_TYPE_RETURN;
            } else {
                $sale_type = SALE_TYPE_POS;
            }

            $problem             = null;
            $data['sale_id_num'] = $this->returns->oneAtATime($this->return_of(), function () use (&$data, &$problem, &$tax_details, $sale_id, $customer_id, $employee_id, $invoice_number, $work_order_number, $quote_number, $sale_type): int {
                $return = [];
                if ($sale_type === SALE_TYPE_RETURN) {
                    $problem = $this->return_problem();
                    if ($problem !== null) {
                        return NEW_ENTRY;
                    }
                    $return = [
                        'return_of'     => $this->return_of(),
                        'return_reason' => $this->session->get('sales_return_reason'),
                        'return_note'   => $this->session->get('sales_return_note') ?: null,
                    ];
                }

                return $this->sale->save_value($sale_id, $data['sale_status'], $data['cart'], $customer_id, $employee_id, $data['comments'], $invoice_number, $work_order_number, $quote_number, $sale_type, $data['payments'], $data['dinner_table'], $tax_details, $return);
            });
            if ($problem !== null) {
                return $this->reload(['error' => $problem]);
            }
            $data['return'] = $this->returns->onReceipt($data['sale_id_num']);

            $data['sale_id'] = 'POS ' . $data['sale_id_num'];

            $data['cart'] = $this->sale_lib->sort_and_filter_cart($data['cart']);

            if ($data['sale_id_num'] == NEW_ENTRY) {
                $data['error'] = lang('Sales.transaction_failed');
                return $this->reload($data);
            } else {
                $this->after_sale($data['sale_id_num'], $data);
                $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                $data['zimra'] = $this->fiscalize_sale((int) $data['sale_id_num'], $data['total']);

                // Validate receipt template to prevent path traversal
                $receipt_template = $this->config['receipt_template'] ?? '';
                if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
                    $receipt_template = 'receipt_default';
                }
                $data['receipt_template_view'] = $receipt_template;

                // Shows the "Sale complete" screen on top of the receipt: change
                // due, printing progress and what to do next.
                $data['is_new_sale'] = true;

                $this->sale_lib->clear_all();
                return view('sales/receipt', $data);
            }
        }
    }

    /**
     * EcoCash, card, bank and the like: there is no drawer to open and no change
     * to count, so the receipt prints by itself. Cash waits for the cashier.
     */
    private function has_electronic_payment(array $payments): bool
    {
        $manual = [lang('Sales.cash'), lang('Sales.cash_adjustment'), lang('Sales.due'), lang('Sales.check')];

        foreach ($payments as $payment) {
            if (! in_array($payment['payment_type'], $manual, true) && (float) $payment['payment_amount'] != 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything that hangs off a finished sale. The sale itself is already
     * saved, so a problem here is logged and never undoes it.
     */
    private function after_sale(int $sale_id, array $data): void
    {
        $this->session->set('last_completed_sale', ['sale_id' => $sale_id, 'time' => time()]);
        $this->till_payments->settle($sale_id, $data['payments']);
        $this->link_print_jobs($sale_id);
        $this->print_till->settle($data['cart'], $sale_id, (int) $this->session->get('person_id'));

        try {
            (new Customer_tab())->syncSale($sale_id);
        } catch (\Throwable $e) {
            log_message('critical', "[Till] Sale {$sale_id} did not go on the customer's tab: " . $e->getMessage());
        }

        $layby = array_filter($data['payments'], static fn (array $payment): bool => $payment['payment_type'] === lang('Sales.layby'));
        if ($layby !== []) {
            $owed = array_sum(array_column($layby, 'payment_amount'));

            try {
                (new Layby_lib())->savePlan((array) $this->session->get('sales_layby') + [
                    'sale_id'        => $sale_id,
                    'customer_id'    => $this->sale_lib->get_customer(),
                    'employee_id'    => $this->session->get('person_id'),
                    'total_amount'   => $data['total'],
                    'deposit_amount' => $data['total'] - $owed,
                    'notes'          => 'Sale ' . $data['sale_id'],
                ]);
            } catch (\Throwable $e) {
                log_message('error', "[Till] Layby plan for sale {$sale_id} was not created: " . $e->getMessage());
            }
        }
        $this->session->remove('sales_layby');
    }

    /**
     * Put a print job in the sale, so it is paid like anything else.
     */
    private function pay_print_job(object $job, float $price = 0.0): ResponseInterface|string
    {
        try {
            $this->print_till->addToCart($this->sale_lib, $job, (int) $this->session->get('person_id'), $price);
        } catch (DomainException $e) {
            return $this->reload(['error' => $e->getMessage()]);
        }

        return $this->reload();
    }

    /**
     * The job was made at the server, so this computer only knows it by its reference.
     */
    private function pay_server_job(string $reference): ResponseInterface|string
    {
        try {
            $this->print_till->addFromServer($this->sale_lib, $reference);
        } catch (DomainException $e) {
            return $this->reload(['error' => $e->getMessage()]);
        }

        return $this->reload();
    }

    /**
     * POST /sales/print_pay: the customer came to pay with a job's reference.
     */
    public function postPrintPay(): ResponseInterface|string
    {
        try {
            $job = model(Printjob::class)->findByReference((string) $this->request->getPost('reference'));
        } catch (DomainException $e) {
            if ($this->print_till->canAskServer()) {
                return $this->pay_server_job((string) $this->request->getPost('reference'));
            }

            return $this->reload(['error' => $e->getMessage()]);
        }
        $price = trim((string) $this->request->getPost('price'));

        return $this->pay_print_job($job, $price === '' ? 0.0 : max(0.0, (float) parse_decimals($price)));
    }

    /**
     * POST /sales/print_design/(:num): what the customer said about the design work.
     */
    public function postPrintDesign(int $id): ResponseInterface
    {
        $fee = trim((string) $this->request->getPost('fee'));
        $fee = $fee === '' ? 0.0 : parse_decimals($fee);

        try {
            if ($fee === false) {
                throw new DomainException('Enter the design fee as a number.');
            }
            (new Print_shop())->answerDesign($id, $this->request->getPost('answer') === 'approved', (float) $fee, (int) $this->session->get('person_id'));
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }

        return $this->response->setJSON(['success' => true]);
    }

    private function link_print_jobs(int $sale_id): void
    {
        $ids = (array) $this->session->get('sales_print_jobs');
        if ($ids !== []) {
            db_connect()->table('print_jobs')->whereIn('id', $ids)->where('sale_id', null)->update(['sale_id' => $sale_id]);
        }
        $this->session->remove('sales_print_jobs');
    }

    /**
     * Submits a completed sale to ZIMRA's FDMS for fiscalisation, if
     * enabled. Never allowed to block or fail the sale itself — a network
     * or FDMS outage must not stop the till from operating; the receipt
     * is queued and sent later by the background worker.
     *
     * @return array|null What the receipt must show (see Zimra_lib::forSale()), or null if not enabled.
     */
    private function fiscalize_sale(int $sale_id, string|float $total): ?array
    {
        $total = (float) $total;
        if (! $this->zimra_lib->isEnabled()) {
            return null;
        }

        try {
            $original = $this->session->get('sales_return_of');
            $this->session->remove('sales_return_of');

            return $this->zimra_lib->fiscalise($sale_id, $total, $total < 0 && $original !== null ? (int) $original : null);
        } catch (\Throwable $e) {
            log_message('error', '[ZIMRA] Fiscalisation error for sale ' . $sale_id . ': ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Email PDF invoice to customer. Used in app/Views/sales/form.php, invoice.php, quote.php, tax_invoice.php and work_order.php
     *
     * @param int $sale_id
     * @param string $type
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendPdf(int $sale_id, string $type = 'invoice'): ResponseInterface
    {
        if (! in_array($type, ['invoice', 'tax_invoice', 'quote', 'work_order', 'receipt'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }
        $sale_data = $this->_load_sale_data($sale_id);

        $result = false;
        $message = lang('Sales.invoice_no_email');

        if (!empty($sale_data['customer_email'])) {
            $to = $sale_data['customer_email'];
            $number = array_key_exists($type . "_number", $sale_data) ?  $sale_data[$type . "_number"] : "";
            $subject = lang('Sales.' . $type) . ' ' . $number;

            $text = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence($number),
                new Token_invoice_count('POS ' . $sale_data['sale_id']),
                new Token_customer((array)$sale_data)
            ];
            $text = $this->token_lib->render($text, $tokens);
            $sale_data['mimetype'] = $this->email_lib->getLogoMimeType();

            // Build img_tag for email views that need it (receipt_email.php)
            $sale_data['img_tag'] = $this->email_lib->buildLogoImgTag();

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($sale_data)->render("sales/$type" . '_email', $sale_data);

            // Load PDF helper
            helper(['dompdf', 'file']);
            $filename = sys_get_temp_dir() . '/' . lang('Sales.' . $type) . '-' . str_replace('/', '-', $number) . '.pdf';
            if (file_put_contents($filename, create_pdf($html)) !== false) {
                $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
            }

            $message = lang($result ? "Sales." . $type . "_sent" : "Sales." . $type . "_unsent") . ' ' . $to;
        }

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $sale_id]);
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     *
     * @param int $sale_id
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendReceipt(int $sale_id): ResponseInterface
    {
        $sale_data = $this->_load_sale_data($sale_id);

        $result = false;
        $message = lang('Sales.receipt_no_email');

        if (!empty($sale_data['customer_email'])) {
            $sale_data['barcode'] = $this->barcode_lib->generate_receipt_barcode($sale_data['sale_id']);
            $sale_data['img_tag'] = $this->email_lib->buildLogoImgTag();

            $to = $sale_data['customer_email'];
            $subject = lang('Sales.receipt');

            $view = Services::renderer();
            $text = $view->setData($sale_data)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $sale_id]);
    }

    /**
     * @param int $customer_id
     * @param array $data
     * @param bool $stats
     * @return array|stdClass|string|null
     */
    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): array|string|stdClass|null    // TODO: Hungarian notation
    {
        $customer_info = '';

        if ($customer_id != NEW_ENTRY) {
            $customer_info = $this->customer->get_info($customer_id);
            $data['customer_id'] = $customer_id;

            if (!empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name'] = $customer_info->first_name;
            $data['last_name'] = $customer_info->last_name;
            $data['customer_email'] = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (!empty($customer_info->zip) || !empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount'] = $customer_info->discount;
            $data['customer_discount_type'] = $customer_info->discount_type;
            $package_id = $this->customer->get_info($customer_id)->package_id;

            if ($package_id != null) {
                $package_name = $this->customer_rewards->get_name($package_id);
                $points = $this->customer->get_info($customer_id)->points;
                $data['customer_rewards']['package_id'] = $package_id;
                $data['customer_rewards']['points'] = empty($points) ? 0 : $points;
                $data['customer_rewards']['package_name'] = $package_name;
            }

            if ($stats) {
                $cust_stats = $this->customer->get_stats($customer_id);
                $data['customer_total'] = empty($cust_stats) ? 0 : $cust_stats->total;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location']
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ": " . $data['customer_account_number'];
            }

            if ($customer_info->tax_id != '') {
                $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ": " . $customer_info->tax_id;
            }
            $data['tax_id'] = $customer_info->tax_id;
        }

        return $customer_info;
    }

    /**
     * @param $sale_id
     * @return array
     */
    private function _load_sale_data($sale_id): array    // TODO: Hungarian notation
    {
        // Sale_lib can only work out a sale's totals by loading it into the
        // register session. Put the cashier's open sale back afterwards, so that
        // looking at or reprinting a receipt never empties the cart.
        $open_sale = $this->session->get();

        try {
            return $this->read_sale_into_session($sale_id);
        } finally {
            foreach (array_keys($this->session->get()) as $key) {
                if (! array_key_exists($key, $open_sale)) {
                    $this->session->remove($key);
                }
            }
            $this->session->set($open_sale);
        }
    }

    private function read_sale_into_session($sale_id): array
    {
        if (! $this->sale->exists((int) $sale_id)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $this->sale_lib->clear_all();
        $cash_rounding = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        $this->sale_lib->copy_entire_sale($sale_id);
        $data = [];
        $data['cart'] = $this->sale_lib->get_cart();
        $data['payments'] = $this->sale_lib->getPayments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $tax_details = $this->tax_lib->get_taxes($data['cart'], $sale_id);
        $data['taxes'] = $this->sale->get_sales_taxes($sale_id);
        $data['discount'] = $this->sale_lib->get_discount();
        $data['transaction_time'] = to_datetime(strtotime($sale_info['sale_time']));
        $data['transaction_date'] = to_date(strtotime($sale_info['sale_time']));
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');

        $data['include_hsn'] = (bool)$this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal'] = $totals['subtotal'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code.
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $employee_info = $this->employee->get_info($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num'] = $sale_id;
        $data['sale_id'] = 'POS ' . $sale_id;
        $data['return'] = $this->returns->onReceipt((int) $sale_id);
        $data['comments'] = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number'] = $sale_info['quote_number'];
        $data['sale_status'] = $sale_info['sale_status'];

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);    // TODO: Duplicated code.

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }
        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale'] = false;
        $data['price_work_orders'] = false;

        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $invoice_type = $this->config['invoice_type'];
        if (!Sale_lib::isValidInvoiceType($invoice_type)) {
            $invoice_type = 'invoice';
        }
        $data['invoice_view'] = $invoice_type;

        // Validate receipt template to prevent path traversal
        $receipt_template = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
            $receipt_template = 'receipt_default';
        }
        $data['receipt_template_view'] = $receipt_template;

        $data['zimra'] = $this->zimra_lib->forSale((int) $sale_id);

        return $data;
    }

    /**
     * @param array $data
     * @return void
     */
    private function reload(array $data = []): ResponseInterface|string
    {
        $sale_id = $this->session->get('sale_id');    // TODO: This variable is never used

        if ($sale_id == '') {
            $sale_id = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }
        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart'] = $this->sale_lib->get_cart();
        $data['fiscal_on'] = (new Zimra_lib())->isEnabled();
        $data['till_rule'] = $this->sale_lib->till_rule();
        $data['fiscal_locked'] = $this->return_of() !== null || $data['till_rule'] !== '';
        $data['return_from'] = $this->returns->original($this->return_of());
        $data['return_reason'] = (string) $this->session->get('sales_return_reason');
        $data['return_note'] = (string) $this->session->get('sales_return_note');
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);
        $data['customer_accounts'] = $this->sale_lib->get_customer() === NEW_ENTRY ? [] : (new Customer_tab())->accounts($this->sale_lib->get_customer());
        $data['sees_laybys'] = $this->employee->has_grant('laybys', (int) $this->session->get('person_id'));

        $data['modes'] = $this->sale_lib->get_register_mode_options();
        $data['mode'] = $this->sale_lib->get_mode();
        $data['selected_table'] = $this->sale_lib->get_dinner_table();
        $data['empty_tables'] = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations'] = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location'] = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal'] = $this->sale_lib->get_subtotal(true, true);
        $tax_details = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code.
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        $data['item_count'] = $totals['item_count'];
        $data['total_units'] = $totals['total_units'];
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode = $this->session->get('cash_mode');
        $data['cash_mode'] = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];    // TODO: Duplicated code.
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] == lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment'] = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        if ($customer_info && $this->config['customer_reward_enable']) {
            $data['payment_options'] = $this->sale->get_payment_options(true, true);
        } else {
            $data['payment_options'] = $this->sale->get_payment_options();
        }

        $data['reference_code_payment_types'] = get_reference_code_payment_types();
        $data['unclaimed_ecocash'] = model(Externalpayment::class)->getUnclaimed('ecocash');
        $data['ecocash_ready'] = (new Ecocash_lib())->isConfigured();
        $data['print_jobs_on_sale'] = count((array) $this->session->get('sales_print_jobs'));

        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price'] = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format = $this->config['sales_invoice_format'];

        if ($temp_invoice_number == null || $temp_invoice_number == '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        $data['print_after_sale'] = $this->sale_lib->is_print_after_sale();
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] == 'sale' || $data['mode'] == 'return';

        $data['quote_number'] = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();

        // TODO: the if/else set below should be converted to a switch
        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        return view("sales/register", $data);
    }

    /**
     * Load the sales receipt for a sale. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @noinspection PhpUnused
     */
    public function getReceipt(int $sale_id): string
    {
        $data = $this->_load_sale_data($sale_id);

        return view('sales/receipt', $data);
    }

    public function getTestReceipt(): string
    {
        return view('sales/receipt_test', ['config' => $this->config]);
    }

    /**
     * GET /sales/reprint_last — jumps to the receipt for the most recent
     * completed sale rung up by the current employee, for the "Print Last
     * Receipt" button on the register (a jammed/skipped print, or the
     * customer asking for another copy, shouldn't require digging through
     * Sales > Manage to find the sale again).
     */
    public function getReprintLast(): ResponseInterface|string
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;

        $row = db_connect()->table('sales')
            ->where('employee_id', $employeeId)
            ->where('sale_status', COMPLETED)
            ->orderBy('sale_id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        if (! $row) {
            return redirect()->to('/sales')->with('error', 'No recent sale to reprint.');
        }

        // Render the receipt and print it straight away rather than
        // redirecting to the normal receipt page (which only shows a Print
        // button, so in the desktop app the cashier would then have to
        // click it — or worse, end up in the browser's Save-as-PDF dialog).
        $data = $this->_load_sale_data($row['sale_id']);
        $data['print_after_sale'] = true;

        return view('sales/receipt', $data);
    }

    /**
     * Loads the sales invoice for a sale. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @noinspection PhpUnused
     */
    public function getInvoice(int $sale_id): string
    {
        $data = $this->_load_sale_data($sale_id);

        return view('sales/' . $data['invoice_view'], $data);
    }

    /**
     * POST /sales/payAccount: the customer pays towards their tab or a layby.
     */
    public function postPayAccount(): ResponseInterface
    {
        $post = fn (string $field): string => trim((string) $this->request->getPost($field));

        try {
            $payment = (new Customer_tab())->pay((int) $post('customer_id'), (int) $post('account_id'), (float) parse_decimals($post('amount')), $post('method'), $post('reference'), (int) $this->session->get('person_id'));
        } catch (DomainException $e) {
            return redirect()->to('/sales')->with('account_error', $e->getMessage());
        }

        return redirect()->to('/sales')->with('account_voucher', $payment);
    }

    /**
     * GET /sales/accountVoucher/(:num): receipt voucher for a payment on a tab or layby
     */
    public function getAccountVoucher(int $paymentId): ResponseInterface|string
    {
        $voucher = (new Customer_tab())->voucher($paymentId);

        return $voucher === null ? redirect()->to('/sales') : view('partial/receipt_voucher', ['back' => site_url('sales')] + $voucher);
    }

    /**
     * Receipt voucher for the money received with a sale. What stays owed does not count.
     */
    public function getVoucher(int $sale_id): string
    {
        $data     = $this->_load_sale_data($sale_id);
        $unpaid   = [lang('Sales.due'), lang('Sales.layby'), lang('Sales.tab')];
        $received = array_filter($data['payments'], static fn (array $payment): bool => ! in_array($payment['payment_type'], $unpaid, true));
        $amount   = array_sum(array_map(static fn (array $payment): float => (float) $payment['payment_amount'], $received)) - max(0, (float) $data['amount_change']);

        return view('partial/receipt_voucher', [
            'number'  => $data['sale_id'],
            'date'    => $data['transaction_date'],
            'from'    => $data['customer'] ?? 'Cash customer',
            'address' => trim(($data['customer_address'] ?? '') . ' ' . ($data['customer_location'] ?? '')),
            'amount'  => to_currency($amount),
            'paid_by' => implode(', ', array_unique(array_map(static fn (array $payment): string => explode(':', $payment['payment_type'])[0], $received))) ?: '-',
            'details' => lang('Sales.invoice') . ' ' . ($data['invoice_number'] ?: $data['sale_id']),
            'back'    => site_url('sales/receipt/' . $sale_id),
        ]);
    }

    /**
     * Edits an existing sale or work order. Used in app/Views/sales/form.php
     *
     * @param int $sale_id
     * @return string
     * @throws ReflectionException
     */
    public function getEdit(int $sale_id): string
    {
        $data = [];

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        if ($sale_info === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $data['selected_customer_id'] = $sale_info['customer_id'];
        $data['selected_customer_name'] = $sale_info['customer_name'];
        $employee_info = $this->employee->get_info($sale_info['employee_id']);
        $data['selected_employee_id'] = $sale_info['employee_id'];
        $data['selected_employee_name'] = $employee_info->first_name . ' ' . $employee_info->last_name;
        $data['sale_info'] = $sale_info;
        $balance_due = round($sale_info['amount_due'] - $sale_info['amount_tendered'] + $sale_info['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (!$this->sale_lib->reset_cash_rounding() && $balance_due < 0) {
            $balance_due = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->$property = $value;
            }
            $data['payments'][] = $payment;
        }

        $data['payment_type_new'] = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balance_due;

        $data['balance_due'] = $balance_due != 0;

        // Don't allow gift card to be a payment option in a sale transaction edit because it's a complex change
        $payment_options = keep_payment_types($this->sale->get_payment_options(false), array_column($data['payments'], 'payment_type'));

        if ($this->sale_lib->reset_cash_rounding()) {
            $payment_options[lang('Sales.cash_adjustment')] = lang('Sales.cash_adjustment');
        }

        $data['payment_options'] = $payment_options;
        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        // Set up a slightly modified list of payment types for new payment entry
        $payment_options["--"] = lang('Common.none_selected_text');

        $data['new_payment_options'] = $payment_options;

        return view('sales/form', $data);
    }

    /**
     * @param int $sale_id
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postDelete(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            foreach ((array) $sale_ids as $id) {
                if ($this->zimra_lib->isIssued((int) $id)) {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Sales.fiscal_not_deleted', ["POS {$id}"])]);
                }
                // Its goods would be put back into stock twice.
                if ($this->returns->hasReturns((int) $id)) {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Sales.return_blocks_delete', ["POS {$id}"])]);
                }
            }

            if ($this->sale->delete_list($sale_ids, $employee_id, $update_inventory)) {
                $this->print_till->undo(array_map(intval(...), (array) $sale_ids), (int) $employee_id);

                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_deleted') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_deleted')]);
            }
        }
    }

    /**
     * @param int $sale_id
     * @param bool $update_inventory
     * @return ResponseInterface
     */
    public function restore(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            if ($this->sale->restore_list($sale_ids, $employee_id, $update_inventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_restored') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_restored')]);
            }
        }
    }

    /**
     * This saves the sale from the update sale view (sales/form).
     * It only updates the sales table and payments.
     * @param int $sale_id
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postSave(int $sale_id = NEW_ENTRY): ResponseInterface
    {
        $newdate = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $inventory = model(Inventory::class);
        $date_formatter = date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], (string) $newdate);
        if ($date_formatter === false || $sale_id === NEW_ENTRY) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $sale_id]);
        }
        $sale_time = $date_formatter->format('Y-m-d H:i:s');

        $sale_data = [
            'sale_time'      => $sale_time,
            'customer_id'    => $this->request->getPost('customer_id') != '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'employee_id'    => $this->request->getPost('employee_id') != '' ? $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'invoice_number' => $this->request->getPost('invoice_number') != '' ? $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null
        ];

        // Validate reference_code for the new payment if applicable
        $payment_type_new_check = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $payment_amount_new_check = $this->request->getPost('payment_amount_new');
        if ($payment_type_new_check != PAYMENT_TYPE_UNASSIGNED && !empty($payment_amount_new_check)
            && in_array($payment_type_new_check, get_reference_code_payment_types())) {
            $min = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max = (int)($this->config['payment_reference_code_max'] ?? 40);
            $rules = [
                'reference_code_new' => "trim|required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'reference_code_new' => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
            if (!$this->validate($rules, $messages)) {
                $errors = $this->validator->getErrors();
                return $this->response->setJSON(['success' => false, 'message' => reset($errors), 'id' => $sale_id]);
            }
        }

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amount_tendered = 0;
        $number_of_payments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);
        for ($i = 0; $i < $number_of_payments; ++$i) {
            $payment_id = $this->request->getPost("payment_id_$i", FILTER_SANITIZE_NUMBER_INT);
            $payment_type = $this->request->getPost("payment_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $payment_amount = parse_decimals($this->request->getPost("payment_amount_$i"));
            $refund_type = $this->request->getPost("refund_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cash_refund = parse_decimals($this->request->getPost("refund_amount_$i"));
            $reference_code = $this->request->getPost("reference_code_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

            $cash_adjustment = $payment_type == lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE;

            if (!$cash_adjustment) {
                $amount_tendered += $payment_amount - $cash_refund;
            }

            // Non-cash positive refund amounts
            if (empty(strstr($refund_type, lang('Sales.cash'))) && $cash_refund > 0) {    // TODO: This if and the one below can be combined.
                // Change it to be a new negative payment (a "non-cash refund")
                $payment_type = $refund_type;
                $payment_amount = $payment_amount - $cash_refund;
                $cash_refund = 0.00;
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id,
                'reference_code'  => $reference_code,
            ];
        }

        $payment_id = NEW_ENTRY;
        $payment_amount_new = $this->request->getPost('payment_amount_new');
        $payment_type = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $reference_code_new = $this->request->getPost('reference_code_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

        if ($payment_type != PAYMENT_TYPE_UNASSIGNED && !empty($payment_amount_new)) {
            $payment_amount = parse_decimals($payment_amount_new);
            $cash_refund = 0;
            if ($payment_type == lang('Sales.cash_adjustment')) {
                $cash_adjustment = CASH_ADJUSTMENT_TRUE;
            } else {
                $cash_adjustment = CASH_ADJUSTMENT_FALSE;
                $amount_tendered += $payment_amount;
                $sale_info = $this->sale->get_info($sale_id)->getRowArray();

                if ($amount_tendered > $sale_info['amount_due']) {
                    $cash_refund = $amount_tendered - $sale_info['amount_due'];
                }
            }

            $sale_data['payments'][] = [
                'payment_id'      => $payment_id,
                'payment_type'    => $payment_type,
                'payment_amount'  => $payment_amount,
                'cash_refund'     => $cash_refund,
                'cash_adjustment' => $cash_adjustment,
                'employee_id'     => $employee_id,
                'reference_code'  => $reference_code_new,
            ];
        }

        if ($sale_data['customer_id'] === null && in_array(lang('Sales.tab'), array_column($sale_data['payments'] ?? [], 'payment_type'), true)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.payment_needs_customer', [lang('Sales.tab')]), 'id' => $sale_id]);
        }

        $inventory->update('POS ' . $sale_id, ['trans_date' => $sale_time]);    // TODO: Reflection Exception
        if ($this->sale->update($sale_id, $sale_data)) {
            (new Customer_tab())->syncSale($sale_id);

            return $this->response->setJSON(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $sale_id]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $sale_id]);
        }
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface|string
    {
        $sale_id = $this->sale_lib->get_sale_id();
        if ($sale_id != NEW_ENTRY && $sale_id != '') {
            $sale_type = $this->sale_lib->get_sale_type();

            if ($this->config['dinner_table_enable']) {
                $dinner_table = $this->sale_lib->get_dinner_table();
                $this->dinner_table->release($dinner_table);
            }

            if ($sale_type == SALE_TYPE_WORK_ORDER) {
                $this->sale->update_sale_status($sale_id, CANCELED);
            } else {
                $this->sale->delete($sale_id);
                $this->session->set('sale_id', NEW_ENTRY);
            }
        } else {
            $this->sale_lib->remove_temp_items();
        }

        $this->sale_lib->clear_all();
        return $this->reload();
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDiscardSuspendedSale(): ResponseInterface|string
    {
        $suspended_id = $this->sale_lib->get_suspended_id();
        $this->sale_lib->clear_all();
        $this->sale->delete_suspended_sale($suspended_id);
        return $this->reload();
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSuspend(): ResponseInterface|string
    {
        if ($this->sale_lib->get_mode() === 'return') {
            return $this->reload(['error' => lang('Sales.return_not_suspended')]);
        }

        $sale_id = $this->sale_lib->get_sale_id();
        $dinner_table = $this->sale_lib->get_dinner_table();
        $cart = $this->sale_lib->get_cart();
        $payments = $this->sale_lib->getPayments();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number = $this->sale_lib->get_quote_number();
        $sale_type = $this->sale_lib->get_sale_type();

        if ($sale_type == '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data = [];
        $sales_taxes = [[], []];

        if ($this->sale->save_value($sale_id, $sale_status, $cart, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes) == '-1') {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
        }

        $this->sale_lib->clear_all();

        return $this->reload($data);
    }

    /**
     * List suspended sales
     * @return string
     */
    public function getSuspended(): string
    {
        $data = [];
        $customer_id = $this->sale_lib->get_customer();
        $data['suspended_sales'] = $this->sale->get_all_suspended($customer_id);
        return view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): ResponseInterface|string
    {
        $sale_id = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);
        $this->sale_lib->clear_all();

        if ($sale_id > 0) {
            $this->sale_lib->copy_entire_sale($sale_id);
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->get_sale_type());

        return $this->reload();
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): string
    {
        return view('sales/help', [
            'keyboardShortcuts' => $this->sale_lib->getKeyShortcuts()
        ]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): ResponseInterface
    {
        $sale_id = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $exists = !empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $sale_id);
        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * @param array $cart
     * @return array
     */
    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];
        foreach ($cart as $id => $item) {
            if ($item['print_option'] == PRINT_ALL) // Always include
            {
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] == PRINT_PRICED && $item['price'] != 0)  // Include only if the price is not zero
            {
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Update the item number in the register. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): ResponseInterface
    {
        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $item_number = $this->request->getPost('item_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->item->update_item_number($item_id, $item_number);
        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);
        if ($x !== null) {
            $cart[$x]['item_number'] = $item_number;
        }
        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Change a given item name. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): ResponseInterface
    {
        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $name = $this->request->getPost('item_name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $this->item->update_item_name($item_id, $name);

        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);

        if ($x !== null) {
            $cart[$x]['name'] = $name;
        }

        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Update the given item description.  Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): ResponseInterface
    {
        $item_id = $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $description = $this->request->getPost('item_description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $this->item->update_item_description($item_id, $description);

        $cart = $this->sale_lib->get_cart();
        $x = $this->search_cart_for_item_id($item_id, $cart);

        if ($x !== null) {
            $cart[$x]['description'] = $description;
        }

        $this->sale_lib->set_cart($cart);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * POST /sales/initiate_ecocash — send the payment prompt to the customer's phone
     */
    public function postInitiateEcocash(): ResponseInterface
    {
        $ecocash = new Ecocash_lib();
        $phone   = (string) $this->request->getPost('phone');
        $amount  = (float) parse_decimals((string) $this->request->getPost('amount'));
        $due     = (float) $this->sale_lib->get_amount_due();

        $problem = match (true) {
            ! $ecocash->isConfigured()        => 'EcoCash is not set up on this till yet.',
            ! $ecocash->isValidMsisdn($phone) => 'Enter a valid EcoCash number, for example 0771234567.',
            $amount <= 0                      => lang('Sales.payment_amount_invalid'),
            round($amount - $due, 2) > 0      => 'The amount is more than what is still due.',
            default                           => null,
        };
        if ($problem !== null) {
            return $this->response->setJSON(['success' => false, 'message' => $problem]);
        }

        $result    = $ecocash->charge($phone, $amount);
        $reference = $result['clientCorrelator'];
        // No answer from the gateway does not mean the prompt was not sent, so
        // the till keeps asking about it.
        $failed = ! $result['success'] && empty($result['network_error']);

        model(Externalpayment::class)->insert([
            'gateway'         => 'ecocash',
            'reference'       => $reference,
            'amount'          => number_format($amount, 2, '.', ''),
            'currency'        => 'USD',
            'status'          => $failed ? 'failed' : 'pending',
            'gateway_payload' => json_encode(['msisdn' => $result['msisdn'], 'result' => $result['data'] ?? null]),
        ]);

        return $this->response->setJSON([
            'success'   => ! $failed,
            'message'   => $result['message'],
            'reference' => $reference,
        ]);
    }

    /**
     * GET /sales/check_ecocash/(reference) — has the customer approved it yet?
     */
    public function getCheckEcocashStatus(string $reference): ResponseInterface
    {
        return $this->response->setJSON($this->till_payments->refreshEcocash($reference));
    }

    /**
     * POST /sales/send_to_printing — hand a job to the print shop from the till
     */
    public function postSendToPrinting(): ResponseInterface
    {
        $details  = trim((string) $this->request->getPost('details'));
        $deadline = trim((string) $this->request->getPost('deadline'));
        $quantity = (int) $this->request->getPost('quantity');
        $price    = (string) $this->request->getPost('price');
        $time     = $deadline === '' ? null : strtotime($deadline);
        $sale_id  = (int) $this->request->getPost('sale_id');
        $difficulty = (int) $this->request->getPost('difficulty');
        // Otherwise it waits to be paid on its own, with its reference.
        $in_sale  = $this->request->getPost('in_sale') !== null;
        $worker   = (int) $this->request->getPost('assigned_to');
        $pick     = fn (string $field, array $known, string $default): string => in_array($this->request->getPost($field), $known, true) ? (string) $this->request->getPost($field) : $default;
        $size     = fn (string $field): ?int => max(0, (int) $this->request->getPost($field)) ?: null;

        $problem = match (true) {
            $details === ''                                        => lang('Sales.print_details_required'),
            $quantity < 1                                          => lang('Sales.print_quantity_invalid'),
            $time === false                                        => lang('Sales.print_deadline_invalid'),
            $sale_id > 0 && ! $this->sale->exists($sale_id)        => lang('Sales.transaction_failed'),
            $difficulty < 1 || $difficulty > Print_shop::HARDEST   => lang('Sales.print_difficulty_required'),
            trim($price) === '' => (new Print_prices())->missingMethod([
                'job_type' => (string) $this->request->getPost('job_type'), 'material' => (string) $this->request->getPost('material'), 'print_method' => (string) $this->request->getPost('print_method'),
                'width_mm' => $size('width_mm'), 'height_mm' => $size('height_mm'), 'quantity' => $quantity,
            ]),
            default                                                => null,
        };
        if ($problem !== null) {
            return $this->response->setJSON(['success' => false, 'message' => $problem]);
        }

        $customer_id = $this->request->getPost('customer_id') === null ? $this->sale_lib->get_customer() : (int) $this->request->getPost('customer_id');
        if ($customer_id > 0 && ! $this->customer->exists($customer_id)) {
            return $this->response->setJSON(['success' => false, 'message' => 'Choose the client from the list.']);
        }
        if ($sale_id > 0) {
            $customer_id = (int) ($this->sale->get_info($sale_id)->getRow()->customer_id ?? NEW_ENTRY);
        }

        try {
            $job = (new Print_shop())->create([
                'sale_id'      => $in_sale && $sale_id > 0 ? $sale_id : null,
                'width_mm'     => $size('width_mm'),
                'height_mm'    => $size('height_mm'),
                'material'     => mb_substr(trim((string) $this->request->getPost('material')), 0, 100) ?: null,
                'customer_id'  => $customer_id > 0 ? $customer_id : null,
                'client_phone' => mb_substr(trim((string) $this->request->getPost('phone')), 0, 40) ?: null,
                'print_method' => mb_substr(trim((string) $this->request->getPost('print_method')), 0, 60) ?: null,
                'job_type'     => (string) $this->request->getPost('job_type'),
                'priority'     => (string) $this->request->getPost('priority'),
                'quantity'     => $quantity,
                'difficulty'   => $difficulty,
                'finish'       => $pick('finish', Printjob::FINISHES, 'none'),
                'colors'       => $pick('colors', Printjob::COLOR_MODES, 'full_color'),
                'machine'      => mb_substr(trim((string) $this->request->getPost('machine')), 0, 100) ?: null,
                // Staff here cannot be given a job that another computer prints.
                'assigned_to'  => $worker > 0 && (new Job_links(db_connect()))->printer() === null ? $worker : null,
                'total_cost'   => $price === '' ? 0 : max(0, (float) parse_decimals($price)),
                'notes'        => $details,
                'deadline'     => $time === null ? null : date('Y-m-d H:i:s', $time),
            ], (int) $this->session->get('person_id'), true);
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }

        if ($in_sale && $sale_id > 0) {
            (new Print_shop())->paidWithSale($sale_id, (int) $this->session->get('person_id'));
        } elseif ($in_sale && $this->sale_lib->get_cart() !== []) {
            $this->session->set('sales_print_jobs', array_merge((array) $this->session->get('sales_print_jobs'), [(int) $job->id]));
        }

        $problems = [];

        foreach (['raw_files' => Printjobfile::RAW, 'ready_files' => Printjobfile::READY] as $field => $kind) {
            $problems = [...$problems, ...(new Print_job_files())->store((int) $job->id, $this->request->getFileMultiple($field) ?? [], $kind, (int) $this->session->get('person_id'))['problems']];
        }

        return $this->response->setJSON([
            'success'    => true,
            'problems'   => implode(' ', $problems),
            'message'    => lang('Sales.print_job_sent', [$job->job_number]) . ($in_sale || ! Printjob::hasPrice($job) ? '' : ' ' . lang('Sales.print_to_pay', [to_currency($job->total_cost)])),
            'job_number' => $job->job_number,
        ]);
    }

    /**
     * GET /sales/print_people: every print operator, who is free and who is busy, for a new job. None when another computer does the printing.
     */
    public function getPrintPeople(): ResponseInterface
    {
        $people   = (new Job_links(db_connect()))->printer() === null ? (new Print_workload())->people() : [];
        $printers = array_filter($people, static fn (array $person): bool => $person['is_printer']);

        return $this->response->setJSON(['people' => array_map(static fn (array $person): array => [
            'id' => $person['id'], 'name' => $person['name'], 'state' => $person['state'], 'about' => Print_workload::describe($person), 'suggested' => $person['suggested'],
        ], array_values($printers === [] ? $people : $printers))]);
    }

    /**
     * GET /sales/print_quote: the price list's answer while the cashier fills in a print job
     */
    public function getPrintQuote(): ResponseInterface
    {
        $get            = fn (string $field): string => is_string($this->request->getGet($field)) ? (string) $this->request->getGet($field) : '';
        $quote          = (new Print_prices())->quote($get('job_type'), $get('material'), (float) $get('width_mm'), (float) $get('height_mm'), (int) $get('quantity'), $get('print_method'));
        $quote['price'] = $quote['total'] > 0 ? to_currency($quote['total']) : '';

        return $this->response->setJSON($quote);
    }

    /**
     * GET /sales/print_queue — where every open print job is, for the till
     */
    public function getPrintQueue(): ResponseInterface
    {
        $jobs = array_map(static fn (object $job): array => [
            'id'       => (int) $job->id,
            'number'   => $job->job_number,
            'title'    => (new Print_shop())->describe($job),
            'customer' => trim((string) $job->customer_name),
            'status'   => $job->status,
            'label'    => $job->undelivered ? lang('Sales.print_not_delivered') : ($job->accepted_at === null && $job->status === 'pending' ? lang('Sales.print_waiting') : Print_shop::LABELS[$job->status] ?? $job->status),
            'stage'    => $job->status === 'ready' ? 'ready' : ($job->accepted_at === null && $job->status === 'pending' ? 'sent' : 'working'),
            'urgent'   => $job->priority === 'urgent',
            'late'     => $job->deadline !== null && $job->deadline < date('Y-m-d H:i:s') && $job->status !== 'ready',
            'deadline' => $job->deadline === null ? '' : to_datetime(strtotime($job->deadline)),
            'by'       => trim((string) $job->accepted_by_name),
            'here'     => (int) $job->taken_here === 1,
            'score'    => $job->difficulty === null ? null : (int) $job->difficulty,
            'priced'   => Printjob::hasPrice($job),
            'owed'     => Printjob::owed($job) > 0 ? to_currency(Printjob::owed($job)) : '',
            'design'   => (int) $job->design_waiting === 1 ? (string) $job->design_note : null,
        ], model(Printjob::class)->getTillQueue());

        return $this->response->setJSON(['jobs' => $jobs, 'counts' => array_count_values(array_column($jobs, 'stage')) + ['design' => count(array_filter(array_column($jobs, 'design'), is_string(...))), 'sent' => 0, 'working' => 0, 'ready' => 0]]);
    }

    /**
     * POST /sales/print_difficulty/(:num) — how hard a job is, 1 to 10. Print operators never see it.
     */
    public function postPrintDifficulty(int $id): ResponseInterface
    {
        $person_id = (int) $this->session->get('person_id');

        try {
            (new Print_shop())->setDifficulty($id, (int) $this->request->getPost('difficulty'), $person_id, $this->employee->has_grant('reports_employees', $person_id));
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * POST /sales/print_collected/(:num) — the customer took the finished job
     */
    public function postPrintCollected(int $id): ResponseInterface
    {
        try {
            (new Print_shop())->changeStatus($id, 'collected', (int) $this->session->get('person_id'), 'Handed over at the till', 'ready');
        } catch (DomainException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }

        return $this->response->setJSON(['success' => true]);
    }
}
