<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Background_queue;
use App\Libraries\Fiscal_choice;
use App\Libraries\Zimra\Receipt_builder;
use App\Libraries\Zimra\Zimra_exception;
use App\Libraries\Zimra_lib;
use App\Models\Sale;
use App\Models\Zimra_fiscal_day;
use App\Models\Zimra_receipt;
use App\Models\Zimra_settings;
use CodeIgniter\HTTP\RedirectResponse;
use Throwable;

/**
 * Setting up the fiscal device, and watching what goes to ZIMRA.
 */
class Zimra extends Secure_Controller
{
    private Zimra_lib $zimra_lib;
    private Zimra_settings $zimra_settings;
    private Zimra_receipt $zimra_receipt;

    public function __construct()
    {
        parent::__construct('zimra');

        $this->zimra_lib      = new Zimra_lib();
        $this->zimra_settings = model(Zimra_settings::class);
        $this->zimra_receipt  = model(Zimra_receipt::class);
    }

    public function getIndex(): string
    {
        $settings = $this->zimra_lib->getSettings();
        $config   = $this->zimra_lib->config();

        return view('zimra/settings', [
            'settings'        => $settings,
            'zimra'           => $config,
            'taxes'           => Receipt_builder::validTaxes($config, date('Y-m-d')),
            'registered'      => $this->zimra_lib->isRegistered(),
            'can_set_up'      => $this->canSetUp(),
            'day'             => $this->zimra_lib->currentDay(),
            'recent_days'     => model(Zimra_fiscal_day::class)->getRecent(10),
            'recent_receipts' => $this->zimra_receipt->getRecent(30),
            'waiting'         => $this->zimra_receipt->withStatus('WAITING'),
            'unsent'          => count($this->zimra_receipt->unsent()),
            'problems'        => $this->zimra_receipt->where('validation_errors !=', null)->orderBy('id', 'DESC')->findAll(20),
            'left_off'        => (new Fiscal_choice())->leftOff(),
            'worker_running'  => (new Background_queue())->isWorkerRunning(),
        ]);
    }

    public function postSaveSettings(): RedirectResponse
    {
        return $this->act(function (): string {
            $this->requireSetUp();
            $hsCode = trim((string) $this->request->getPost('default_hs_code'));
            if (preg_match('/^(\d{4}|\d{8})?$/', $hsCode) !== 1) {
                throw new Zimra_exception('An HS code has 4 or 8 digits.');
            }
            $closing = (string) $this->request->getPost('day_close_time');
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $closing) !== 1) {
                throw new Zimra_exception('Enter the closing time as hours and minutes, for example 20:30.');
            }
            $enabled = $this->request->getPost('enabled') !== null;
            if ($enabled && ! $this->zimra_lib->isRegistered()) {
                throw new Zimra_exception('Set up the device before switching fiscal receipts on.');
            }
            if (! $enabled && $this->zimra_lib->currentDay() !== null) {
                throw new Zimra_exception('Close the fiscal day before switching fiscal receipts off.');
            }

            $untaxed = $this->request->getPost('untaxed_tax_id', FILTER_SANITIZE_NUMBER_INT);
            $this->zimra_settings->updateSettings([
                'enabled'          => $enabled ? 1 : 0,
                'default_currency' => $this->request->getPost('default_currency') === 'ZWG' ? 'ZWG' : 'USD',
                'default_hs_code'  => $hsCode,
                'day_close_time'   => $closing,
                'untaxed_tax_id'   => $untaxed === '' || $untaxed === null ? null : (int) $untaxed,
            ]);
            $this->zimra_lib->work(true);

            return $enabled ? 'Saved. Every sale and return now gets a ZIMRA fiscal receipt.' : 'Saved. Fiscal receipts are switched off.';
        });
    }

    public function postRegisterDevice(): RedirectResponse
    {
        return $this->act(function (): string {
            [$environment, $model, $version] = $this->deviceFields();
            $deviceId                        = (int) $this->request->getPost('device_id');
            $serialNo                        = trim((string) $this->request->getPost('device_serial_no'));
            $key                             = trim((string) $this->request->getPost('activation_key'));
            if ($deviceId < 1 || preg_match('/^[\x20-\x7E]{1,20}$/', $serialNo) !== 1 || preg_match('/^[A-Za-z0-9]{8}$/', $key) !== 1) {
                throw new Zimra_exception('Enter the device ID, the serial number (up to 20 characters) and the 8-character activation key from ZIMRA.');
            }
            $this->zimra_lib->register($environment, $deviceId, $serialNo, $model, $version, $key);

            return "Device {$deviceId} is registered. Check the settings, then switch fiscal receipts on.";
        });
    }

    public function postUseCertificate(): RedirectResponse
    {
        return $this->act(function (): string {
            [$environment, $model, $version] = $this->deviceFields();
            $read                            = function (string $field): string {
                $file = $this->request->getFile($field);
                if ($file === null || ! $file->isValid() || $file->getSize() > 20000) {
                    throw new Zimra_exception('Choose both files: the certificate and the private key, in PEM format.');
                }

                return (string) file_get_contents($file->getTempName());
            };
            $this->zimra_lib->useExistingCertificate($environment, $model, $version, $read('certificate'), $read('private_key'));

            return 'The certificate works. Check the settings, then switch fiscal receipts on.';
        });
    }

    public function postRefresh(): RedirectResponse
    {
        return $this->act(function (): string {
            $this->requireSetUp();
            $this->zimra_lib->refreshConfig();
            $status = $this->zimra_lib->status();

            return 'ZIMRA answered. Fiscal day ' . ($status['lastFiscalDayNo'] ?? 0) . ' is '
                . (($status['fiscalDayStatus'] ?? '') === 'FiscalDayClosed' ? 'closed' : 'open')
                . ', last receipt number ' . ($status['lastReceiptGlobalNo'] ?? 0) . '.';
        });
    }

    public function postOpenDay(): RedirectResponse
    {
        return $this->act(function (): string {
            if (! $this->zimra_lib->isEnabled()) {
                throw new Zimra_exception('Fiscal receipts are switched off.');
            }

            return 'Fiscal day ' . $this->zimra_lib->openDay()->fiscal_day_no . ' is open.';
        });
    }

    public function postCloseDay(): RedirectResponse
    {
        return $this->act(function (): string {
            $this->zimra_lib->closeDay();

            return $this->zimra_lib->currentDay() === null
                ? 'The fiscal day is closed. The next sale opens a new one.'
                : 'ZIMRA is still checking the totals. The day closes by itself when it is done.';
        });
    }

    public function postRetryPending(): RedirectResponse
    {
        return $this->act(function (): string {
            $this->zimra_lib->work(true);
            $left = count($this->zimra_receipt->unsent()) + count($this->zimra_receipt->withStatus('WAITING'));
            if ($left > 0) {
                throw new Zimra_exception("{$left} still waiting. " . $this->zimra_lib->getSettings()->last_error);
            }

            return 'Everything has been sent to ZIMRA.';
        });
    }

    /**
     * Say which sale a return belongs to, when it was rung up without the receipt.
     */
    public function postOriginalSale(): RedirectResponse
    {
        return $this->act(function (): string {
            $returnId = (int) $this->request->getPost('sale_id');
            $original = (int) preg_replace('/\D/', '', (string) $this->request->getPost('original_sale_id'));
            $receipt  = $this->zimra_receipt->findBySaleId($returnId);
            if ($receipt === null || $receipt->status !== 'WAITING' || (float) $receipt->sale_total >= 0) {
                throw new Zimra_exception('That return is not waiting for a receipt number.');
            }
            if ($original === $returnId || ! model(Sale::class)->exists($original)) {
                throw new Zimra_exception('There is no sale with that receipt number.');
            }
            $this->zimra_receipt->update($receipt->id, ['credit_of_sale_id' => $original]);
            $this->zimra_lib->work(true);
            $receipt = $this->zimra_receipt->find($receipt->id);
            if ($receipt->status === 'WAITING') {
                throw new Zimra_exception((string) $receipt->error_message);
            }

            return $receipt->status === 'SKIPPED' ? (string) $receipt->error_message : 'The credit note is ready to print.';
        });
    }

    /**
     * @return array{string,string,string}
     */
    private function deviceFields(): array
    {
        $this->requireSetUp();
        $environment = $this->request->getPost('environment') === 'production' ? 'production' : 'test';
        // On the live system every receipt is a real tax record.
        if ($environment === 'production' && $this->request->getPost('confirm_live') !== 'LIVE') {
            throw new Zimra_exception('To use the live ZIMRA system, type LIVE to confirm. Every receipt becomes a real tax record.');
        }

        return [
            $environment,
            trim((string) $this->request->getPost('device_model_name')) ?: 'Server',
            trim((string) $this->request->getPost('device_model_version')) ?: 'v1',
        ];
    }

    private function canSetUp(): bool
    {
        return $this->employee->has_grant('config', (int) $this->employee->get_logged_in_employee_info()->person_id);
    }

    private function requireSetUp(): void
    {
        if (! $this->canSetUp()) {
            throw new Zimra_exception('Only someone with access to Settings can change this.');
        }
    }

    private function act(callable $work): RedirectResponse
    {
        try {
            return redirect()->to('zimra')->with('success', $work());
        } catch (Zimra_exception $e) {
            return redirect()->to('zimra')->with('error', $e->getMessage());
        } catch (Throwable $e) {
            log_message('error', '[ZIMRA] ' . $e->getMessage());

            return redirect()->to('zimra')->with('error', 'Something went wrong. The details are in the log.');
        }
    }
}
