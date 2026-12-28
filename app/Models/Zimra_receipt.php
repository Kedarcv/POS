<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * One row for each sale that must be reported to ZIMRA.
 *
 * WAITING    not numbered yet; error_message says what it is waiting for
 * ISSUED     numbered, signed and printable; still to be sent
 * SUBMITTED  received by ZIMRA
 * SKIPPED    needs no fiscal receipt (nothing charged, or the original was never fiscalised)
 */
class Zimra_receipt extends Model
{
    protected $table            = 'zimra_receipts';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'object';
    protected $allowedFields    = [
        'sale_id', 'device_id', 'device_serial', 'environment', 'sale_total', 'credit_of_sale_id', 'fiscal_day_no', 'receipt_counter', 'receipt_global_no',
        'receipt_type', 'currency', 'invoice_no', 'receipt_date', 'receipt_hash', 'status', 'device_signature',
        'server_signature', 'zimra_receipt_id', 'validation_errors', 'qr_url', 'verification_code',
        'request_payload', 'response_payload', 'error_message', 'attempts', 'submitted_at',
    ];
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public function findBySaleId(int $saleId): ?object
    {
        return $this->where('sale_id', $saleId)->first();
    }

    public function withStatus(string $status): array
    {
        return $this->where('status', $status)->orderBy('id')->findAll();
    }

    /**
     * Numbered receipts ZIMRA does not have yet, in the order it must get them.
     */
    public function unsent(): array
    {
        return $this->where('status', 'ISSUED')->orderBy('receipt_global_no')->findAll();
    }

    /**
     * How much has already been credited against a sale.
     */
    public function creditedAgainst(int $saleId): float
    {
        return abs((float) $this->builder()->selectSum('sale_total', 'total')
            ->where('credit_of_sale_id', $saleId)->whereIn('status', ['ISSUED', 'SUBMITTED'])->get()->getRow()->total);
    }

    public function getRecent(int $limit = 30): array
    {
        return $this->orderBy('id', 'DESC')->findAll($limit);
    }

    /**
     * The day's totals ZIMRA checks when the fiscal day is closed.
     */
    public function countersForDay(int $deviceId, int $fiscalDayNo): array
    {
        $cents = [];
        $rows  = $this->where(['device_id' => $deviceId, 'fiscal_day_no' => $fiscalDayNo])->whereIn('status', ['ISSUED', 'SUBMITTED'])->findAll();

        foreach ($rows as $row) {
            $receipt = json_decode($row->request_payload, true);
            $prefix  = $receipt['receiptType'] === 'CreditNote' ? 'CreditNote' : 'Sale';
            $add     = static function (string $type, array $detail, float $amount) use (&$cents, $receipt): void {
                $counter     = ['fiscalCounterType' => $type, 'fiscalCounterCurrency' => $receipt['receiptCurrency']] + $detail;
                $key         = json_encode($counter);
                $cents[$key] = ($cents[$key] ?? 0) + (int) round($amount * 100);
            };

            foreach ($receipt['receiptTaxes'] as $tax) {
                $detail = ['fiscalCounterTaxID' => $tax['taxID']] + (isset($tax['taxPercent']) ? ['fiscalCounterTaxPercent' => $tax['taxPercent']] : []);
                $add($prefix . 'ByTax', $detail, $tax['salesAmountWithTax']);
                $add($prefix . 'TaxByTax', $detail, $tax['taxAmount']);
            }

            foreach ($receipt['receiptPayments'] as $payment) {
                $add('BalanceByMoneyType', ['fiscalCounterMoneyType' => $payment['moneyTypeCode']], $payment['paymentAmount']);
            }
        }

        $counters = [];

        foreach ($cents as $key => $value) {
            $counters[] = json_decode($key, true) + ['fiscalCounterValue' => $value / 100];
        }

        return $counters;
    }
}
