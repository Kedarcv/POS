<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Zimra\Gateway;
use App\Libraries\Zimra\Receipt_builder;
use App\Libraries\Zimra\Signer;
use App\Libraries\Zimra\Zimra_exception;
use App\Models\Zimra_fiscal_day;
use App\Models\Zimra_receipt;
use App\Models\Zimra_settings;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use CodeIgniter\Database\BaseConnection;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Fiscal receipts for ZIMRA (Fiscal Device Gateway API v7.2, online mode).
 *
 * A sale is numbered and signed here, so its QR code can be printed at once,
 * even with no internet. Receipts are then sent strictly in number order, by
 * the background worker or straight away when no worker is running. Nothing
 * that goes wrong here ever stops a sale.
 */
class Zimra_lib
{
    private const DATE = 'Y-m-d\TH:i:s';

    private BaseConnection $db;
    private Zimra_settings $settings;
    private Zimra_fiscal_day $days;
    private Zimra_receipt $receipts;
    private Gateway $gateway;

    public function __construct(?Gateway $gateway = null)
    {
        $this->db       = db_connect();
        $this->settings = model(Zimra_settings::class);
        $this->days     = model(Zimra_fiscal_day::class);
        $this->receipts = model(Zimra_receipt::class);
        $this->gateway  = $gateway ?? new Gateway();
    }

    public function getSettings(): object
    {
        return $this->settings->getSingleton();
    }

    public function isRegistered(): bool
    {
        $settings = $this->getSettings();

        return ! empty($settings->device_id) && ! empty($settings->certificate) && ! empty($settings->private_key);
    }

    public function isEnabled(): bool
    {
        return (bool) $this->getSettings()->enabled && $this->isRegistered();
    }

    /**
     * What ZIMRA has on record for this device: taxpayer, taxes and QR address.
     */
    public function config(): array
    {
        return json_decode((string) $this->getSettings()->config_json, true) ?: [];
    }

    // ------------------------------------------------------------------
    // Setting up the device
    // ------------------------------------------------------------------

    /**
     * Exchange the activation key ZIMRA gave the shop for a certificate.
     */
    public function register(string $environment, int $deviceId, string $serialNo, string $model, string $version, string $activationKey): void
    {
        $this->assertCanChangeDevice();
        $new    = Signer::newKey($serialNo, $deviceId);
        $device = ['device_id' => $deviceId, 'environment' => $environment, 'model' => $model, 'version' => $version];
        $answer = $this->gateway->register($device, $activationKey, $new['csr']);

        $this->saveDevice($device, $serialNo, (string) ($answer['certificate'] ?? ''), $new['key']);
    }

    /**
     * Use a certificate and key the shop already has for a device.
     */
    public function useExistingCertificate(string $environment, string $model, string $version, string $certificate, string $privateKey): void
    {
        $this->assertCanChangeDevice();
        $name = (string) ((openssl_x509_parse($certificate) ?: [])['subject']['CN'] ?? '');
        if (preg_match('/^ZIMRA-(.+)-(\d{10})$/', $name, $match) !== 1) {
            throw new Zimra_exception('That is not a ZIMRA device certificate.');
        }
        $device = ['device_id' => (int) $match[2], 'environment' => $environment, 'model' => $model, 'version' => $version];

        $this->saveDevice($device, $match[1], $certificate, $privateKey);
    }

    /**
     * Fetch the shop's details and taxes from ZIMRA.
     */
    public function refreshConfig(): array
    {
        $config = $this->gateway->device($this->device(), 'GET', 'GetConfig');
        if (($config['deviceOperatingMode'] ?? 'Online') !== 'Online') {
            throw new Zimra_exception('ZIMRA has this device set to offline mode. Ask ZIMRA to change it to online mode.');
        }
        unset($config['operationID']);
        $changes = ['config_json' => json_encode($config, JSON_THROW_ON_ERROR), 'tin' => $config['taxPayerTIN'] ?? null];

        // Untaxed goods are exempt unless the shop says otherwise.
        if ($this->getSettings()->untaxed_tax_id === null) {
            foreach (Receipt_builder::validTaxes($config, $this->now()->format('Y-m-d')) as $tax) {
                if (! isset($tax['taxPercent'])) {
                    $changes['untaxed_tax_id'] = (int) $tax['taxID'];
                    break;
                }
            }
        }
        $this->settings->updateSettings($changes);

        return $config;
    }

    /**
     * @return array<string,mixed>
     */
    public function status(): array
    {
        return $this->gateway->device($this->device(), 'GET', 'GetStatus');
    }

    // ------------------------------------------------------------------
    // Fiscalising sales
    // ------------------------------------------------------------------

    /**
     * Called when a sale or return is completed. Gives back what to print.
     */
    public function fiscalise(int $saleId, float $total, ?int $creditOf = null): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }
        if ($this->receipts->findBySaleId($saleId) === null) {
            $this->receipts->insert([
                'sale_id'       => $saleId, 'sale_total' => $total, 'credit_of_sale_id' => $creditOf, 'status' => 'WAITING',
                'fiscal_day_no' => 0, 'receipt_counter' => 0, 'currency' => $this->getSettings()->default_currency,
                'receipt_type'  => $total < 0 ? 'CreditNote' : 'FiscalInvoice',
            ]);
        }

        try {
            $this->issue($this->receipts->findBySaleId($saleId));
            // The worker sends it within seconds. Without one, do it now, but
            // don't hold up every sale while ZIMRA can't be reached.
            if (! (new Background_queue($this->db))->isWorkerRunning()) {
                $this->send(false);
            }
        } catch (Throwable $e) {
            $this->note($e);
        }

        return $this->forSale($saleId);
    }

    /**
     * One round of background work: close a finished day, number receipts that
     * were waiting, and send everything that is due.
     *
     * @param bool $now Try again at once instead of waiting between attempts
     */
    public function work(bool $now = false): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            $day = $this->currentDay();
            if ($day !== null && ($day->status === 'CLOSING' && ($now || $this->longAgo($day->close_tried_at, 20)) || $this->isDue($day) && ($now || $this->longAgo($day->close_tried_at, 600)))) {
                $this->closeDay();
            }

            foreach ($this->receipts->withStatus('WAITING') as $receipt) {
                if ($now || $this->longAgo($receipt->updated_at, 60)) {
                    $this->issue($receipt);
                }
            }
            $this->send($now);
            $this->ping();
        } catch (Throwable $e) {
            $this->note($e);
        }
    }

    /**
     * Number and sign one receipt. Problems are written on the receipt.
     */
    private function issue(object $receipt): void
    {
        try {
            $this->locked('number', 20, function () use ($receipt): void {
                $receipt = $this->receipts->find($receipt->id);
                if ($receipt->status !== 'WAITING') {
                    return;
                }
                $day      = $this->dayForSelling();
                $settings = $this->getSettings();
                $config   = $this->config();
                $now      = $this->now();
                $original = empty($receipt->credit_of_sale_id) ? null : $this->original((int) $receipt->credit_of_sale_id);
                $payload  = (new Receipt_builder($this->db))->build(
                    (int) $receipt->sale_id,
                    (float) $receipt->sale_total,
                    $settings,
                    $config,
                    $original,
                    $original === null ? 0.0 : $this->receipts->creditedAgainst((int) $original->sale_id),
                    $now->format('Y-m-d'),
                );

                $globalNo = (int) $settings->last_receipt_global_no + 1;
                $counter  = (int) $day->last_receipt_counter + 1;
                $payload  = [
                    'receiptCounter'  => $counter,
                    'receiptGlobalNo' => $globalNo,
                    // Must be unique over every branch of the taxpayer.
                    'invoiceNo'   => "POS{$receipt->sale_id}-{$settings->device_id}-{$globalNo}",
                    'receiptDate' => $this->nextReceiptDate($day, $now)->format(self::DATE),
                ] + $payload;

                $text                              = Signer::receiptString((int) $settings->device_id, $payload, $counter === 1 ? null : $day->last_hash);
                $hash                              = Signer::hash($text);
                $signature                         = Signer::sign($text, $this->device()['key']);
                $payload['receiptDeviceSignature'] = ['hash' => $hash, 'signature' => $signature];

                $this->db->transStart();
                $this->receipts->update($receipt->id, [
                    'status'            => 'ISSUED',
                    'device_id'         => $settings->device_id,
                    'device_serial'     => $settings->device_serial_no,
                    'environment'       => $settings->environment,
                    'fiscal_day_no'     => $day->fiscal_day_no,
                    'receipt_counter'   => $counter,
                    'receipt_global_no' => $globalNo,
                    // Without the lines that were left off.
                    'sale_total'        => $payload['receiptTotal'],
                    'receipt_type'      => $payload['receiptType'],
                    'currency'          => $payload['receiptCurrency'],
                    'invoice_no'        => $payload['invoiceNo'],
                    'receipt_date'      => str_replace('T', ' ', $payload['receiptDate']),
                    'receipt_hash'      => $hash,
                    'device_signature'  => $signature,
                    'qr_url'            => Signer::qrUrl($config['qrUrl'], (int) $settings->device_id, $payload['receiptDate'], $globalNo, $signature),
                    'verification_code' => Signer::verificationCode($signature),
                    'request_payload'   => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                    'error_message'     => null,
                ]);
                $this->days->update($day->id, ['last_receipt_counter' => $counter, 'last_hash' => $hash]);
                $this->settings->updateSettings(['last_receipt_global_no' => $globalNo]);
                $this->db->transComplete();
                if (! $this->db->transStatus()) {
                    throw new Zimra_exception('The fiscal receipt could not be saved.');
                }
            });
        } catch (Throwable $e) {
            $this->receipts->update($receipt->id, [
                'status'        => $e instanceof Zimra_exception && $e->getCode() === Zimra_exception::NOT_NEEDED ? 'SKIPPED' : 'WAITING',
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);
            if (! $e instanceof Zimra_exception) {
                log_message('error', "[ZIMRA] Sale {$receipt->sale_id}: " . $e->getMessage());
            }
        }
    }

    /**
     * Send numbered receipts one by one. ZIMRA wants them in order with none
     * missing, so the first one that fails holds back the rest.
     */
    private function send(bool $now = true): void
    {
        $this->locked('send', 0, function () use ($now): void {
            foreach ($this->receipts->unsent() as $receipt) {
                if (! $now && (int) $receipt->attempts > 0 && ! $this->longAgo($receipt->updated_at, min(300, 5 * 2 ** min(6, (int) $receipt->attempts)))) {
                    return;
                }

                try {
                    $this->sendOpening((int) $receipt->fiscal_day_no);
                    $answer = $this->gateway->device($this->device(), 'POST', 'SubmitReceipt', ['receipt' => json_decode($receipt->request_payload, true)]);
                } catch (Zimra_exception $e) {
                    $this->receipts->update($receipt->id, ['attempts' => (int) $receipt->attempts + 1, 'error_message' => mb_substr($e->getMessage(), 0, 500)]);

                    throw $e;
                }

                $errors = $answer['validationErrors'] ?? [];
                $this->receipts->update($receipt->id, [
                    'status'            => 'SUBMITTED',
                    'zimra_receipt_id'  => $answer['receiptID'] ?? null,
                    'server_signature'  => json_encode($answer['receiptServerSignature'] ?? null),
                    'response_payload'  => json_encode($answer),
                    'validation_errors' => $errors === [] ? null : json_encode($errors),
                    'error_message'     => $errors === [] ? null : mb_substr('ZIMRA found a problem: ' . implode('; ', array_map(
                        static fn (array $e): string => ($e['validationErrorColor'] ?? '') . ' ' . ($e['validationErrorCode'] ?? '') . ' ' . ($e['validationErrorDescription'] ?? ''),
                        $errors,
                    )), 0, 500),
                    'submitted_at' => date('Y-m-d H:i:s'),
                ]);
                $this->contacted();
            }
        });
    }

    // ------------------------------------------------------------------
    // Fiscal days
    // ------------------------------------------------------------------

    public function currentDay(): ?object
    {
        return $this->days->current((int) $this->getSettings()->device_id);
    }

    /**
     * Open a fiscal day by hand. The first sale of the day does it by itself.
     */
    public function openDay(): object
    {
        return $this->locked('number', 20, fn (): object => $this->dayForSelling());
    }

    private function dayForSelling(): object
    {
        $day = $this->currentDay();
        if ($day !== null && $day->status !== 'CLOSING' && $this->now() >= $this->lastMoment($day)) {
            $this->closeDay();
            $day = $this->currentDay();
        } elseif ($day !== null && $day->status === 'CLOSING') {
            $this->checkClosing($day);
            $day = $this->currentDay();
        }
        if ($day === null) {
            return $this->startDay();
        }
        if ($day->status === 'CLOSING' || $this->now() >= $this->lastMoment($day)) {
            throw new Zimra_exception("Waiting for ZIMRA to close fiscal day {$day->fiscal_day_no}.");
        }

        return $day;
    }

    /**
     * Start the next fiscal day. With no internet the day starts here and
     * ZIMRA is told as soon as the line is back, before any receipt is sent.
     */
    private function startDay(): object
    {
        $settings = $this->getSettings();
        $dayNo    = (int) $settings->last_fiscal_day_no + 1;

        try {
            $status = $this->status();
            if (! in_array($status['fiscalDayStatus'] ?? '', ['FiscalDayClosed', ''], true)) {
                throw new Zimra_exception('ZIMRA says fiscal day ' . ($status['lastFiscalDayNo'] ?? '?') . ' is already open on this device, but this POS did not open it. '
                    . 'Another till or tablet is using the same device. Close the day there and give each till its own device.');
            }
            $this->refreshConfig();
            $dayNo = (int) ($status['lastFiscalDayNo'] ?? 0) + 1;
            // Trust ZIMRA's count unless some of our own receipts are still on their way.
            if ($this->receipts->unsent() === []) {
                $this->settings->updateSettings(['last_receipt_global_no' => (int) ($status['lastReceiptGlobalNo'] ?? 0)]);
            }
            $this->renewCertificateIfNeeded();
        } catch (Zimra_exception $e) {
            if ($e->getCode() !== Zimra_exception::UNREACHABLE || empty($settings->config_json) || empty($settings->last_contact_at)) {
                throw $e;
            }
        }

        $now = $this->now();
        $id  = $this->days->insert([
            'device_id' => $settings->device_id, 'fiscal_day_no' => $dayNo, 'fiscal_date' => $now->format('Y-m-d'),
            'status'    => 'OPEN', 'sent' => 0, 'last_receipt_counter' => 0, 'opened_at' => $now->format('Y-m-d H:i:s'),
        ], true);
        $this->settings->updateSettings(['last_fiscal_day_no' => $dayNo]);

        try {
            $this->sendOpening($dayNo);
        } catch (Zimra_exception $e) {
            if ($e->getCode() !== Zimra_exception::UNREACHABLE) {
                $this->days->delete($id);
                $this->settings->updateSettings(['last_fiscal_day_no' => $dayNo - 1]);

                throw $e;
            }
        }

        return $this->days->find($id);
    }

    private function sendOpening(int $dayNo): void
    {
        $day = $this->days->where(['device_id' => $this->getSettings()->device_id, 'fiscal_day_no' => $dayNo])->first();
        if ($day === null || (int) $day->sent === 1) {
            return;
        }

        // The last attempt may have reached ZIMRA without the answer reaching us.
        $status = $this->status();
        if (($status['fiscalDayStatus'] ?? '') === 'FiscalDayClosed') {
            $answer = $this->gateway->device($this->device(), 'POST', 'OpenDay', [
                'fiscalDayNo'     => $dayNo,
                'fiscalDayOpened' => (new DateTimeImmutable($day->opened_at))->format(self::DATE),
            ]);
        } elseif ((int) ($status['lastFiscalDayNo'] ?? 0) !== $dayNo) {
            throw new Zimra_exception('ZIMRA has a different fiscal day open on this device. Another till or tablet is using the same device.');
        }
        $this->days->update($day->id, ['sent' => 1, 'operation_id' => $answer['operationID'] ?? null]);
        $this->contacted();
    }

    /**
     * Send what is left, then hand ZIMRA the signed totals of the day.
     */
    public function closeDay(): void
    {
        $this->locked('number', 20, function (): void {
            $day = $this->currentDay();
            if ($day === null) {
                throw new Zimra_exception('No fiscal day is open.');
            }
            $this->days->update($day->id, ['close_tried_at' => date('Y-m-d H:i:s')]);
            if ($day->status !== 'CLOSING') {
                $this->send();
                if ($this->receipts->unsent() !== []) {
                    throw new Zimra_exception('Some receipts have not reached ZIMRA yet, so the day cannot be closed.');
                }
                $this->sendOpening((int) $day->fiscal_day_no);

                $counters = Signer::sortCounters($this->receipts->countersForDay((int) $day->device_id, (int) $day->fiscal_day_no));
                $text     = Signer::dayString((int) $day->device_id, (int) $day->fiscal_day_no, $day->fiscal_date, $counters);
                $this->days->update($day->id, ['status' => 'CLOSING', 'counters_json' => json_encode($counters)]);

                try {
                    $this->gateway->device($this->device(), 'POST', 'CloseDay', [
                        'fiscalDayNo'              => (int) $day->fiscal_day_no,
                        'fiscalDayCounters'        => $counters,
                        'fiscalDayDeviceSignature' => ['hash' => Signer::hash($text), 'signature' => Signer::sign($text, $this->device()['key'])],
                        'receiptCounter'           => (int) $day->last_receipt_counter,
                    ]);
                } catch (Zimra_exception $e) {
                    if ($e->getCode() !== Zimra_exception::UNREACHABLE) {
                        $this->days->update($day->id, ['status' => 'CLOSE_FAILED']);
                    }

                    throw $e;
                }
            }

            // ZIMRA checks the totals in the background.
            for ($i = 0; $i < 5; $i++) {
                if ($this->checkClosing($this->days->find($day->id))) {
                    return;
                }
                sleep(1);
            }
        });
    }

    private function checkClosing(object $day): bool
    {
        $status = $this->status();
        $state  = $status['fiscalDayStatus'] ?? '';
        if ($state === 'FiscalDayCloseInitiated') {
            return false;
        }
        if ($state === 'FiscalDayClosed') {
            $this->days->update($day->id, ['status' => 'CLOSED', 'closed_at' => date('Y-m-d H:i:s')]);
            $this->contacted();

            return true;
        }

        $this->days->update($day->id, ['status' => 'CLOSE_FAILED']);

        throw new Zimra_exception("ZIMRA did not close fiscal day {$day->fiscal_day_no}: " . match ($status['fiscalDayClosingErrorCode'] ?? '') {
            'BadCertificateSignature'      => 'the signature was not accepted.',
            'MissingReceipts'              => 'it is missing receipts.',
            'ReceiptsWithValidationErrors' => 'a receipt has an error. See the receipts marked with a problem, and ask ZIMRA to close the day.',
            'CountersMismatch'             => 'the totals do not match its own.',
            default                        => 'it gave no reason. It will be tried again.',
        });
    }

    /**
     * After this moment ZIMRA allows no more receipts in the day.
     */
    private function lastMoment(object $day): DateTimeImmutable
    {
        $hours = (int) ($this->config()['taxPayerDayMaxHrs'] ?? 24) ?: 24;

        return $this->local($day->opened_at)->modify("+{$hours} hours")->modify('-1 minute');
    }

    /**
     * Whether the shop's closing time has passed since the day was opened.
     */
    private function isDue(object $day): bool
    {
        $opened  = $this->local($day->opened_at);
        $closing = new DateTimeImmutable($opened->format('Y-m-d ') . ($this->getSettings()->day_close_time ?: '23:30'), $opened->getTimezone());
        if ($closing <= $opened) {
            $closing = $closing->modify('+1 day');
        }

        return $this->now() >= min($closing, $this->lastMoment($day));
    }

    // ------------------------------------------------------------------
    // Printing
    // ------------------------------------------------------------------

    /**
     * Everything a fiscal receipt must show, or null when the sale has none.
     */
    public function forSale(int $saleId): ?array
    {
        $receipt = $this->receipts->findBySaleId($saleId);
        if ($receipt === null || $receipt->status === 'SKIPPED') {
            return null;
        }
        if ($receipt->status === 'WAITING') {
            return ['success' => false, 'message' => $receipt->error_message];
        }

        $config   = $this->config();
        $payload  = json_decode($receipt->request_payload, true);
        $original = $payload['receiptType'] === 'CreditNote' ? $this->original((int) $receipt->credit_of_sale_id) : null;
        $address  = $config['deviceBranchAddress'] ?? [];

        return [
            'success'       => true,
            'test'          => $receipt->environment !== 'production',
            'title'         => $payload['receiptType'] === 'CreditNote' ? 'CREDIT NOTE' : (empty($config['vatNumber']) ? 'FISCAL INVOICE' : 'FISCAL TAX INVOICE'),
            'taxpayer'      => $config['taxPayerName'] ?? '',
            'tin'           => $config['taxPayerTIN'] ?? '',
            'vat_number'    => $config['vatNumber'] ?? '',
            'branch'        => $config['deviceBranchName'] ?? '',
            'address'       => implode(', ', array_filter([trim(($address['houseNo'] ?? '') . ' ' . ($address['street'] ?? '')), $address['city'] ?? '', $address['province'] ?? ''])),
            'buyer'         => $payload['buyerData'] ?? null,
            'invoice_no'    => $receipt->receipt_counter . '/' . $receipt->receipt_global_no,
            'reference'     => $receipt->invoice_no,
            'fiscal_day_no' => $receipt->fiscal_day_no,
            'device_serial' => $receipt->device_serial,
            'device_id'     => $receipt->device_id,
            'date'          => (new DateTimeImmutable($receipt->receipt_date))->format('d/m/Y H:i'),
            'currency'      => $payload['receiptCurrency'],
            'total'         => $payload['receiptTotal'],
            'item_count'    => array_sum(array_column($payload['receiptLines'], 'receiptLineQuantity')),
            'left_off'      => array_column($this->db->table('sales_items')->select('items.name')->join('items', 'items.item_id = sales_items.item_id')
                ->where(['sale_id' => $saleId, 'sales_items.fiscal' => 0])->orderBy('line')->get()->getResultArray(), 'name'),
            'taxes' => empty($config['vatNumber']) ? [] : array_map(static fn (array $tax): array => [
                'label' => isset($tax['taxPercent']) ? 'VAT ' . (float) $tax['taxPercent'] . '%' : 'VAT Exempt',
                'net'   => $tax['salesAmountWithTax'] - $tax['taxAmount'],
                'tax'   => $tax['taxAmount'],
                'gross' => $tax['salesAmountWithTax'],
            ], $payload['receiptTaxes']),
            'note'     => $payload['receiptNotes'] ?? '',
            'credited' => $original === null ? null : [
                'invoice_no' => $original->receipt_global_no,
                'reference'  => $original->invoice_no,
                'date'       => (new DateTimeImmutable($original->receipt_date))->format('d/m/Y H:i'),
            ],
            'verification_code' => implode('-', str_split($receipt->verification_code, 4)),
            'qr_url'            => $receipt->qr_url,
            'verify_at'         => substr($receipt->qr_url, 0, -44),
        ];
    }

    /**
     * A fiscal receipt is a tax record. It can be returned, but not deleted.
     */
    public function isIssued(int $saleId): bool
    {
        return in_array($this->receipts->findBySaleId($saleId)?->status, ['ISSUED', 'SUBMITTED'], true);
    }

    public function renderQrDataUri(string $text): string
    {
        return $text === '' ? '' : (new QRCode(new QROptions(['outputBase64' => true, 'scale' => 4])))->render($text);
    }

    /**
     * The QR code as rows of 0 and 1, which the desktop app sends to receipt
     * printers that only take text and bitmaps.
     *
     * @return list<string>
     */
    public function getQrMatrixRows(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $matrix = (new QRCode(new QROptions()))->addByteSegment($text)->getQRMatrix();
        $size   = $matrix->getSize();
        $rows   = [];

        for ($y = 0; $y < $size; $y++) {
            $row = '';

            for ($x = 0; $x < $size; $x++) {
                $row .= $matrix->check($x, $y) ? '1' : '0';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function assertCanChangeDevice(): void
    {
        if ($this->receipts->unsent() !== [] || $this->isRegistered() && $this->currentDay() !== null) {
            throw new Zimra_exception('Close the fiscal day first. Receipts of the current device must reach ZIMRA before it is replaced.');
        }
    }

    private function saveDevice(array $device, string $serialNo, string $certificate, string $key): void
    {
        if ($certificate === '' || ! openssl_x509_check_private_key($certificate, $key)) {
            throw new Zimra_exception('The certificate and the private key do not belong together.');
        }
        $before = $this->getSettings();
        $same   = (int) $before->device_id === $device['device_id'] && $before->environment === $device['environment'];

        $this->settings->updateSettings([
            'enabled'              => 0,
            'environment'          => $device['environment'],
            'device_id'            => $device['device_id'],
            'device_serial_no'     => $serialNo,
            'device_model_name'    => $device['model'],
            'device_model_version' => $device['version'],
            'certificate'          => $this->encrypt($certificate),
            'private_key'          => $this->encrypt($key),
            'registered_at'        => date('Y-m-d H:i:s'),
            'config_json'          => null,
            'last_error'           => null,
            'last_contact_at'      => null,
        ] + ($same ? [] : ['last_fiscal_day_no' => 0, 'last_receipt_global_no' => 0, 'untaxed_tax_id' => null]));
        $this->refreshConfig();
    }

    /**
     * ZIMRA certificates run out. Replace this one a month before that.
     */
    private function renewCertificateIfNeeded(): void
    {
        $device = $this->device();
        $until  = (openssl_x509_parse($device['certificate']) ?: [])['validTo_time_t'] ?? PHP_INT_MAX;
        if ($until - time() > 30 * DAY) {
            return;
        }

        try {
            $new    = Signer::newKey((string) $this->getSettings()->device_serial_no, $device['device_id']);
            $answer = $this->gateway->device($device, 'POST', 'IssueCertificate', ['certificateRequest' => $new['csr']]);
            if (openssl_x509_check_private_key((string) ($answer['certificate'] ?? ''), $new['key'])) {
                $this->settings->updateSettings(['certificate' => $this->encrypt($answer['certificate']), 'private_key' => $this->encrypt($new['key'])]);
            }
        } catch (Throwable $e) {
            $this->note($e);
        }
    }

    /**
     * ZIMRA wants to hear that a device is switched on.
     */
    private function ping(): void
    {
        $settings = $this->getSettings();
        if ($this->currentDay() !== null && $this->longAgo($settings->last_contact_at, 300) && $this->longAgo($settings->updated_at, 60)) {
            $this->gateway->device($this->device(), 'POST', 'Ping');
            $this->contacted();
        }
    }

    private function original(int $saleId): ?object
    {
        $row    = $this->receipts->findBySaleId($saleId);
        $usable = $row !== null && ($row->status === 'WAITING' || $row->environment === $this->getSettings()->environment);
        if ($usable) {
            return $row;
        }

        // Sold before fiscalisation was switched on, or only on the test system.
        return $this->db->table('sales')->where('sale_id', $saleId)->countAllResults() > 0
            ? (object) ['status' => 'SKIPPED', 'sale_id' => $saleId]
            : null;
    }

    /**
     * @return array{device_id:int,environment:string,model:string,version:string,certificate:string,key:string}
     */
    private function device(): array
    {
        $settings = $this->getSettings();
        if (! $this->isRegistered()) {
            throw new Zimra_exception('This POS is not registered with ZIMRA yet.');
        }

        return [
            'device_id'   => (int) $settings->device_id,
            'environment' => $settings->environment,
            'model'       => (string) $settings->device_model_name,
            'version'     => (string) $settings->device_model_version,
            'certificate' => $this->decrypt($settings->certificate),
            'key'         => $this->decrypt($settings->private_key),
        ];
    }

    private function encrypt(string $text): string
    {
        try {
            return base64_encode(Services::encrypter()->encrypt($text));
        } catch (Throwable) {
            throw new Zimra_exception('This install has no encryption key, so the ZIMRA key cannot be stored safely. Set encryption.key first.');
        }
    }

    private function decrypt(string $text): string
    {
        try {
            return Services::encrypter()->decrypt(base64_decode($text, true));
        } catch (Throwable) {
            throw new Zimra_exception('The stored ZIMRA key cannot be read because the encryption key of this install has changed. Set the device up again.');
        }
    }

    /**
     * Tills share one sequence of numbers, so only one may use it at a time.
     */
    private function locked(string $name, int $wait, callable $work): mixed
    {
        $lock = "CONCAT(DATABASE(), '_zimra_{$name}')";
        if ((int) $this->db->query("SELECT GET_LOCK({$lock}, {$wait}) AS ok")->getRow()->ok !== 1) {
            if ($wait === 0) {
                return null;
            }

            throw new Zimra_exception('Another till is busy with ZIMRA.');
        }

        try {
            return $work();
        } finally {
            $this->db->query("SELECT RELEASE_LOCK({$lock})");
        }
    }

    /**
     * ZIMRA works in Zimbabwean time, whatever the computer is set to.
     */
    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Africa/Harare'));
    }

    private function local(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('Africa/Harare'));
    }

    /**
     * Each receipt must be later than the one before it and than the opening
     * of the day, even when two are made in the same second.
     */
    private function nextReceiptDate(object $day, DateTimeImmutable $now): DateTimeImmutable
    {
        $last = $this->receipts->where(['device_id' => $day->device_id, 'receipt_date !=' => null])->orderBy('receipt_global_no', 'DESC')->first();

        return max($now, $this->local($day->opened_at)->modify('+1 second'), $last === null ? $now : $this->local($last->receipt_date)->modify('+1 second'));
    }

    private function longAgo(?string $time, int $seconds): bool
    {
        return empty($time) || time() - strtotime($time) >= $seconds;
    }

    private function contacted(): void
    {
        $this->settings->updateSettings(['last_contact_at' => date('Y-m-d H:i:s'), 'last_error' => null]);
    }

    private function note(Throwable $e): void
    {
        $this->settings->updateSettings(['last_error' => mb_substr($e->getMessage(), 0, 500)]);
        log_message($e instanceof Zimra_exception ? 'warning' : 'error', '[ZIMRA] ' . $e->getMessage());
    }
}
