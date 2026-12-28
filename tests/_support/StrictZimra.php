<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\Zimra\Gateway;
use App\Libraries\Zimra\Signer;
use App\Libraries\Zimra\Zimra_exception;

/**
 * Stands in for ZIMRA. It checks every receipt against the validation rules
 * of the API specification (section 4.7) and keeps its own daily totals.
 */
class StrictZimra extends Gateway
{
    public bool $offline = false;
    public string $dayStatus = 'FiscalDayClosed';
    public int $dayNo = 306;
    public int $globalNo = 927;
    public string $dayOpened = '';
    public array $receipts = [];
    public array $all = [];
    public array $problems = [];
    public array $calls = [];
    public array $config = [
        'taxPayerName' => 'Test Traders', 'taxPayerTIN' => '2000000000', 'vatNumber' => '220000000', 'deviceBranchName' => 'Main shop',
        'deviceBranchAddress' => ['houseNo' => '1', 'street' => 'First Street', 'city' => 'Gweru', 'province' => 'Midlands'],
        'deviceOperatingMode' => 'Online', 'taxPayerDayMaxHrs' => 24, 'qrUrl' => 'https://fdmstest.zimra.co.zw',
        'applicableTaxes' => [
            ['taxID' => 2, 'taxName' => 'Zero rated 0%', 'taxPercent' => 0, 'taxValidFrom' => '2023-01-01T00:00:00'],
            ['taxID' => 3, 'taxName' => 'Exempt', 'taxValidFrom' => '2023-01-01T00:00:00'],
            ['taxID' => 517, 'taxName' => 'Standard rated 15%', 'taxPercent' => 15, 'taxValidFrom' => '2023-01-01T00:00:00', 'taxValidTill' => '2025-12-31T00:00:00'],
            ['taxID' => 515, 'taxName' => 'Standard rated 15.5%', 'taxPercent' => 15.5, 'taxValidFrom' => '2026-01-01T00:00:00'],
        ],
    ];

    public function __construct(private readonly string $publicKey)
    {
        parent::__construct();
    }

    public function register(array $device, string $activationKey, string $csr): array
    {
        throw new Zimra_exception('Not part of these tests.');
    }

    public function device(array $device, string $method, string $operation, ?array $body = null): array
    {
        $this->calls[] = $operation;
        if ($this->offline) {
            throw new Zimra_exception('ZIMRA could not be reached.', Zimra_exception::UNREACHABLE);
        }
        // What arrives is JSON, so test what survives the trip.
        $body = $body === null ? null : json_decode(json_encode($body), true);

        return match ($operation) {
            'GetConfig'     => $this->config,
            'GetStatus'     => ['fiscalDayStatus' => $this->dayStatus, 'lastFiscalDayNo' => $this->dayNo, 'lastReceiptGlobalNo' => $this->globalNo],
            'Ping'          => [],
            'OpenDay'       => $this->open($body),
            'SubmitReceipt' => $this->receive($body['receipt'], $device['device_id']),
            'CloseDay'      => $this->close($body, $device['device_id']),
        };
    }

    private function open(array $body): array
    {
        if ($this->dayStatus !== 'FiscalDayClosed' || $body['fiscalDayNo'] !== $this->dayNo + 1) {
            throw new Zimra_exception('FISC01');
        }
        $this->dayStatus = 'FiscalDayOpened';
        $this->dayNo     = $body['fiscalDayNo'];
        $this->dayOpened = $body['fiscalDayOpened'];
        $this->receipts  = [];

        return ['operationID' => 'X'];
    }

    private function receive(array $r, int $deviceId): array
    {
        if ($this->dayStatus !== 'FiscalDayOpened') {
            throw new Zimra_exception('RCPT01');
        }
        $previous = end($this->receipts) ?: null;
        $sign     = $r['receiptType'] === 'CreditNote' ? -1 : 1;
        $cents    = Signer::cents(...);
        $total    = $cents($r['receiptTotal']);
        $text     = Signer::receiptString($deviceId, $r, $previous['receiptDeviceSignature']['hash'] ?? null);
        $byTax    = [];
        $check    = function (string $code, bool $ok) use ($r): void {
            if (! $ok) {
                $this->problems[] = "{$code} on {$r['invoiceNo']}";
            }
        };

        $check('RCPT011', $r['receiptCounter'] === count($this->receipts) + 1);
        $check('RCPT012', $r['receiptGlobalNo'] === $this->globalNo + 1);
        $check('RCPT013', ! in_array($r['invoiceNo'], array_column($this->all, 'invoiceNo'), true) && strlen($r['invoiceNo']) <= 50);
        $check('RCPT014', $r['receiptDate'] > $this->dayOpened);
        $check('RCPT030', $previous === null || $r['receiptDate'] > $previous['receiptDate']);
        $check('RCPT020', $r['receiptDeviceSignature']['hash'] === Signer::hash($text)
            && openssl_verify($text, base64_decode($r['receiptDeviceSignature']['signature'], true), $this->publicKey, OPENSSL_ALGO_SHA256) === 1);
        $check('RCPT016', $r['receiptLines'] !== []);
        $check('RCPT019', array_sum(array_map(static fn (array $l): int => $cents($l['receiptLineTotal']), $r['receiptLines'])) === $total);
        $check('RCPT038', array_sum(array_map(static fn (array $t): int => $cents($t['salesAmountWithTax']), $r['receiptTaxes'])) === $total);
        $check('RCPT039', $r['receiptPayments'] !== [] && array_sum(array_map(static fn (array $p): int => $cents($p['paymentAmount']), $r['receiptPayments'])) === $total);
        $check('RCPT040', $sign * $total >= 0);
        foreach ($r['receiptPayments'] as $payment) {
            $check('RCPT028', $sign * $payment['paymentAmount'] >= 0);
        }
        foreach ($r['receiptLines'] as $line) {
            $discount = $line['receiptLineType'] === 'Discount';
            $rate     = $line['taxPercent'] ?? null;
            $check('RCPT022', ! isset($line['receiptLinePrice']) || $sign * ($discount ? -1 : 1) * $line['receiptLinePrice'] > 0);
            $check('RCPT023', $line['receiptLineQuantity'] > 0);
            $check('RCPT024', ! isset($line['receiptLinePrice']) || $cents($line['receiptLinePrice'] * $line['receiptLineQuantity']) === $cents($line['receiptLineTotal']));
            $check('RCPT025', in_array([$line['taxID'], $rate === null ? null : (float) $rate], [[2, 0.0], [3, null], [515, 15.5]], true));
            $check('RCPT047', isset($line['receiptLineHSCode']));
            $check('RCPT048', in_array(strlen($line['receiptLineHSCode'] ?? ''), $rate > 0 ? [4, 8] : [8], true));
            $byTax[$line['taxID']] = ($byTax[$line['taxID']] ?? 0) + $cents($line['receiptLineTotal']);
        }
        foreach ($r['receiptTaxes'] as $tax) {
            $rate = $tax['taxPercent'] ?? 0;
            $check('RCPT026', $cents($tax['taxAmount']) === (int) round($byTax[$tax['taxID']] * $rate / (100 + $rate)));
            $check('RCPT027', $cents($tax['salesAmountWithTax']) === $byTax[$tax['taxID']]);
        }
        if ($sign < 0) {
            $original = array_values(array_filter($this->all, static fn (array $o): bool => $o['receiptGlobalNo'] === ($r['creditDebitNote']['receiptGlobalNo'] ?? 0)))[0] ?? null;
            $check('RCPT032', $original !== null && $original['day'] === $r['creditDebitNote']['fiscalDayNo']);
            $check('RCPT034', ($r['receiptNotes'] ?? '') !== '');
        } else {
            $check('RCPT029', ! isset($r['creditDebitNote']));
        }
        if (isset($r['buyerData'])) {
            $check('RCPT043', $r['buyerData']['buyerRegisterName'] !== '' && strlen($r['buyerData']['buyerTIN']) === 10);
        }

        $this->globalNo   = $r['receiptGlobalNo'];
        $this->receipts[] = $r;
        $this->all[]      = $r + ['day' => $this->dayNo];

        return ['receiptID' => count($this->all), 'receiptServerSignature' => ['hash' => 'h'], 'validationErrors' => []];
    }

    private function close(array $body, int $deviceId): array
    {
        $counters = [];
        foreach ($this->receipts as $r) {
            $kind = $r['receiptType'] === 'CreditNote' ? 'CreditNote' : 'Sale';
            $rows = [];
            foreach ($r['receiptTaxes'] as $t) {
                $rows[] = ["{$kind}ByTax", $t['taxID'], $t['salesAmountWithTax']];
                $rows[] = ["{$kind}TaxByTax", $t['taxID'], $t['taxAmount']];
            }
            foreach ($r['receiptPayments'] as $p) {
                $rows[] = ['BalanceByMoneyType', $p['moneyTypeCode'], $p['paymentAmount']];
            }
            foreach ($rows as [$type, $detail, $amount]) {
                $counters["{$type}/{$detail}"] = ($counters["{$type}/{$detail}"] ?? 0) + Signer::cents($amount);
            }
        }
        $counters = array_filter($counters);
        $sent     = [];
        foreach ($body['fiscalDayCounters'] as $c) {
            $sent[$c['fiscalCounterType'] . '/' . ($c['fiscalCounterTaxID'] ?? $c['fiscalCounterMoneyType'])] = Signer::cents($c['fiscalCounterValue']);
        }
        ksort($counters);
        ksort($sent);
        $text = Signer::dayString($deviceId, $this->dayNo, substr($this->dayOpened, 0, 10), $body['fiscalDayCounters']);
        if ($sent !== $counters) {
            $this->problems[] = 'CountersMismatch ' . json_encode([$sent, $counters]);
        }
        if ($body['receiptCounter'] !== count($this->receipts) || $body['fiscalDayNo'] !== $this->dayNo
            || openssl_verify($text, base64_decode($body['fiscalDayDeviceSignature']['signature'], true), $this->publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            $this->problems[] = 'BadClose';
        }
        $this->dayStatus = 'FiscalDayClosed';

        return ['operationID' => 'X'];
    }
}
