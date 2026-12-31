<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Commands\ImportStock;
use App\Libraries\Old_till_accounts;
use App\Libraries\Stock_replacement;
use App\Libraries\Sync\Sync_settings;
use App\Models\Branch;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use Throwable;

class Admin_data extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('admin_data', null, 'home');

        if (! $this->employee->isAdmin((int) $this->employee->get_logged_in_employee_info()->person_id)) {
            throw new RedirectException('no_access/admin_data');
        }
    }

    public function getIndex(): string
    {
        return view('admin_data/index');
    }

    /**
     * Reads the old till's files and shows what loading them would do.
     */
    public function postCheckStock(): ResponseInterface|string
    {
        $paths = [];

        foreach (['stock' => 'stock.csv', 'groups' => 'sgroup.csv'] as $field => $name) {
            $file = $this->request->getFile($field);
            if ($file === null || ! $file->isValid() || $file->getSize() > 20_000_000) {
                return redirect()->to(base_url('admin_data'))->with('error', "Choose the old till's {$name}.");
            }
            $paths[] = $file->getTempName();
        }

        try {
            $stock = (new Stock_replacement())->read(...$paths);
        } catch (Throwable $e) {
            return redirect()->to(base_url('admin_data'))->with('error', $e->getMessage() . ' Nothing was changed.');
        }
        file_put_contents($this->checkedStock(), json_encode($stock['items'], JSON_THROW_ON_ERROR), LOCK_EX);

        return view('admin_data/check_stock', $stock + [
            'current' => Database::connect()->table('items')->where(['deleted' => 0, 'item_type' => ITEM])->countAllResults(),
        ]);
    }

    public function postReplaceStock(): ResponseInterface
    {
        $back = redirect()->to(base_url('admin_data'));
        if ($this->request->getPost('confirmation') !== 'REPLACE STOCK') {
            return $back->with('error', 'REPLACE STOCK was not typed, so nothing was changed. Choose the files again.');
        }
        $vat = trim((string) $this->request->getPost('vat'));
        if ($vat !== '' && (! is_numeric($vat) || $vat < 0 || $vat > 100)) {
            return $back->with('error', 'VAT must be a percentage, or empty. Nothing was changed.');
        }
        $path = $this->checkedStock();
        if (! is_file($path) || filemtime($path) < time() - 3600) {
            return $back->with('error', 'Choose the files again. Nothing was changed.');
        }

        try {
            $result = (new Stock_replacement())->replace(
                json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR),
                $vat === '' ? null : (float) $vat,
                $this->request->getPost('retired') !== null,
                (int) $this->employee->get_logged_in_employee_info()->person_id,
            );
        } catch (Throwable $e) {
            log_message('error', '[Stock replacement] ' . $e->getMessage());

            return $back->with('error', 'The stock could not be replaced: ' . $e->getMessage() . ' Nothing was changed.');
        }
        unlink($path);

        return $back->with('success', "The new stock is in: {$result['added']} items added, {$result['updated']} updated and {$result['removed']} old items taken off sale. "
            . "The stock from before was saved in {$result['backup']}.");
    }

    /**
     * Reads the old till's customers and laybys and shows what loading them would do.
     */
    public function postCheckAccounts(): ResponseInterface|string
    {
        $paths = [];

        foreach (['debtors' => 'debtors.csv', 'invoices' => 'invoice.csv', 'lines' => 'invtrans.csv'] as $field => $name) {
            $file = $this->request->getFile($field);
            if ($file === null || ! $file->isValid()) {
                return redirect()->to(base_url('admin_data'))->with('error', "Choose the old till's {$name}." . ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE ? '' : ' ' . $file->getErrorString()));
            }
            $paths[] = $file->getTempName();
        }

        try {
            $data = (new Old_till_accounts())->read(...$paths);
        } catch (Throwable $e) {
            return redirect()->to(base_url('admin_data'))->with('error', $e->getMessage() . ' Nothing was changed.');
        }
        file_put_contents($this->checkedAccounts(), json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
        chmod($this->checkedAccounts(), 0600);

        return view('admin_data/check_accounts', $data);
    }

    public function postLoadAccounts(): ResponseInterface
    {
        $back = redirect()->to(base_url('admin_data'));
        $due  = (string) $this->request->getPost('due');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $due, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $back->with('error', 'Choose the date the balances are due. Nothing was changed.');
        }
        $path = $this->checkedAccounts();
        if (! is_file($path) || filemtime($path) < time() - 3600) {
            return $back->with('error', 'Choose the files again. Nothing was changed.');
        }

        try {
            $result = (new Old_till_accounts())->load(
                json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR),
                $due,
                $this->request->getPost('accounts') !== null,
                (int) $this->employee->get_logged_in_employee_info()->person_id,
            );
        } catch (Throwable $e) {
            log_message('error', '[Old till accounts] ' . $e->getMessage());

            return $back->with('error', 'They could not be loaded: ' . $e->getMessage() . ' Nothing was changed.');
        }
        unlink($path);

        return $back->with('success', "{$result['customers']} customers, {$result['laybys']} laybys and {$result['accounts']} unpaid accounts loaded."
            . ($result['kept'] > 0 ? " {$result['kept']} were left as they are, because they were paid on or cancelled in this POS." : '')
            . ($result['settled'] > 0 ? " {$result['settled']} are finished in the old till and are now marked paid." : ''));
    }

    private function checkedAccounts(): string
    {
        return WRITEPATH . 'cache/accounts-to-load-' . (int) $this->employee->get_logged_in_employee_info()->person_id . '.json';
    }

    private function checkedStock(): string
    {
        return WRITEPATH . 'cache/stock-to-load-' . (int) $this->employee->get_logged_in_employee_info()->person_id . '.json';
    }

    public function postImport(): ResponseInterface
    {
        $file = $this->request->getFile('stock_file');
        if (! $file || ! $file->isValid() || $file->hasMoved()) {
            return redirect()->back()->with('error', 'Please select a valid Excel file.');
        }

        $extension = strtolower($file->getClientExtension());
        if (! in_array($extension, ['xls', 'xlsx'], true)) {
            return redirect()->back()->with('error', 'Only XLS and XLSX files are supported.');
        }

        $path = $file->getTempName();

        try {
            $result = (new ImportStock())->run(['file' => $path]);
        } catch (Throwable $e) {
            log_message('error', '[Stock import] ' . $e->getMessage());

            return redirect()->back()->with('error', 'The import stopped: ' . $e->getMessage() . ' Nothing was changed.');
        }

        return $result === EXIT_ERROR
            ? redirect()->back()->with('error', 'The file could not be read as a stock sheet. Nothing was changed.')
            : redirect()->back()->with('success', 'Excel stock import completed.');
    }

    public function postClearOperational(): ResponseInterface
    {
        if ($this->request->getPost('confirmation') !== 'CLEAR OPERATIONAL DATA') {
            return redirect()->back()->with('error', 'Type CLEAR OPERATIONAL DATA to confirm.');
        }

        $db = Database::connect();
        // Head office keeps every branch's records by their local number. After
        // a clear those numbers start again and would overwrite the old sales.
        if ((new Sync_settings($db))->get('sync_last_batch') !== '' || model(Branch::class)->getSelf() !== null || (new Sync_settings($db))->role() !== Sync_settings::OFF) {
            return redirect()->to(base_url('admin_data'))->with('error', 'This install is part of the branch network, so its data cannot be cleared.');
        }

        // Sale numbers start again after a clear, so a new sale would pick up
        // the fiscal receipt of an old one. Live receipts are tax records.
        $fiscal = $db->table('zimra_receipts');
        if ($fiscal->where('environment', 'production')->whereIn('status', ['ISSUED', 'SUBMITTED'])->countAllResults() > 0) {
            return redirect()->to(base_url('admin_data'))->with('error', 'This shop has issued fiscal receipts to ZIMRA, so its sales cannot be cleared.');
        }
        if ($fiscal->where('status', 'ISSUED')->countAllResults() > 0 || $db->table('zimra_fiscal_days')->where('status !=', 'CLOSED')->countAllResults() > 0) {
            return redirect()->to(base_url('admin_data'))->with('error', 'Close the ZIMRA fiscal day first.');
        }

        $tables = [
            'zimra_receipts',
            'sales_payments', 'sales_items_taxes', 'sales_items', 'sales',
            'sales_suspended_payments', 'sales_suspended_items_taxes',
            'sales_suspended_items', 'sales_suspended',
            'receivings_items', 'receivings', 'expenses',
            'inventory', 'item_quantities', 'items_taxes', 'item_kit_items',
            'items', 'cash_up', 'layby_installments',
        ];

        $db->transStart();
        $db->query('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $table) {
            if ($db->tableExists($table)) {
                $db->table($table)->truncate();
            }
        }
        $db->query('SET FOREIGN_KEY_CHECKS=1');
        $db->transComplete();

        return redirect()->back()->with(
            $db->transStatus() ? 'success' : 'error',
            $db->transStatus() ? 'Operational and stock data cleared.' : 'Data clear failed.',
        );
    }
}
