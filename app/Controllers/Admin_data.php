<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Commands\ImportStock;
use App\Libraries\Sync\Sync_settings;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use Throwable;

class Admin_data extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('admin_data', null, 'home');

        if (! $this->employee->isAdmin((int) $this->employee->get_logged_in_employee_info()->person_id)) {
            throw new \CodeIgniter\HTTP\Exceptions\RedirectException('no_access/admin_data');
        }
    }

    public function getIndex(): string
    {
        return view('admin_data/index');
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
        if ((new Sync_settings($db))->get('sync_install_id') !== '' || (new Sync_settings($db))->role() !== Sync_settings::OFF) {
            return redirect()->to(base_url('admin_data'))->with('error', 'This install is part of the branch network, so its data cannot be cleared.');
        }

        $tables = [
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
