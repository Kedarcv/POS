<?php

declare(strict_types=1);

namespace App\Libraries\Zimra;

use App\Libraries\Tax_lib;
use CodeIgniter\Database\BaseConnection;

/**
 * Turns a saved sale into the receipt ZIMRA expects. Anything ZIMRA would mark
 * as an error is caught here, before the receipt gets a number.
 */
class Receipt_builder
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param array       $config   What ZIMRA returned for this device (GetConfig)
     * @param object      $settings zimra_settings row
     * @param object|null $original zimra_receipts row of the sale being returned
     */
    public function build(int $saleId, float $total, object $settings, array $config, ?object $original, float $alreadyCredited, string $today): array
    {
        $sale = $this->db->table('sales')->where('sale_id', $saleId)->get()->getRow();
        if ($sale === null || (int) $sale->sale_status !== COMPLETED) {
            throw new Zimra_exception('This sale was cancelled.', Zimra_exception::NOT_NEEDED);
        }
        $totalCents = Signer::cents($total);
        $isReturn   = (int) $sale->sale_type === SALE_TYPE_RETURN;
        if ($totalCents === 0) {
            throw new Zimra_exception('Nothing was charged.', Zimra_exception::NOT_NEEDED);
        }
        if ($isReturn !== ($totalCents < 0)) {
            throw new Zimra_exception('A sale must have a positive total and a return a negative one.');
        }

        $lines = $this->lines($saleId, $isReturn, $totalCents, $settings, $config, $today);
        $taxes = $this->taxes($lines);
        // Lines the shop left off do not count.
        $totalCents = array_sum(array_column($taxes, 'cents'));
        $taxes      = array_map(static fn (array $tax): array => array_diff_key($tax, ['cents' => 0]), $taxes);
        if ($totalCents === 0 || $isReturn !== ($totalCents < 0)) {
            throw new Zimra_exception('The fiscal items on this sale do not add up to an amount that was charged. Check which items are marked as fiscal.');
        }

        $receipt = [
            'receiptType'              => $isReturn ? 'CreditNote' : 'FiscalInvoice',
            'receiptCurrency'          => $settings->default_currency,
            'receiptLinesTaxInclusive' => true,
            'receiptLines'             => $lines,
            'receiptTaxes'             => $taxes,
            'receiptPayments'          => $this->payments($saleId, $totalCents),
            'receiptTotal'             => $totalCents / 100,
            'receiptPrintForm'         => (int) $sale->sale_type === SALE_TYPE_INVOICE ? 'InvoiceA4' : 'Receipt48',
        ];
        $buyer = $this->buyer($sale->customer_id === null ? null : (int) $sale->customer_id);
        if ($buyer !== null) {
            $receipt['buyerData'] = $buyer;
        }

        return $isReturn ? $receipt + $this->credit($receipt, $sale, $original, $alreadyCredited) : $receipt;
    }

    private function lines(int $saleId, bool $isReturn, int $totalCents, object $settings, array $config, string $today): array
    {
        $rows = $this->db->table('sales_items')
            ->select('sales_items.*, items.name, items.hsn_code')
            ->join('items', 'items.item_id = sales_items.item_id')
            ->where('sale_id', $saleId)->orderBy('line')->get()->getResult();
        $itemTaxes = [];

        foreach ($this->db->table('sales_items_taxes')->where('sale_id', $saleId)->get()->getResult() as $tax) {
            $itemTaxes[$tax->item_id . ':' . $tax->line][] = $tax;
        }

        $lines   = [];
        $leftOff = 0;

        foreach ($rows as $row) {
            $isFiscal = (bool) $row->fiscal;
            $quantity = (float) $row->quantity_purchased;
            // The same sum Sale_lib::get_item_total() makes for the till.
            $discount = (int) $row->discount_type === PERCENT
                ? $quantity * (float) $row->item_unit_price * (float) $row->discount / 100
                : $quantity * (float) $row->discount;
            $gross = $quantity * (float) $row->item_unit_price - round($discount, totals_decimals());

            $applied = $itemTaxes[$row->item_id . ':' . $row->line] ?? [];
            if ($isFiscal && count($applied) > 1) {
                throw new Zimra_exception("\"{$row->name}\" has more than one tax. ZIMRA allows one tax for each item.");
            }

            foreach ($applied as $added) {
                if ((string) $added->tax_type === Tax_lib::TAX_TYPE_EXCLUDED) {
                    $gross += (float) $added->item_tax_amount;
                }
            }
            $cents = Signer::cents($gross);
            if (! $isFiscal) {
                $leftOff += $cents;

                continue;
            }
            if ($cents === 0) {
                continue;
            }
            if ($isReturn && $cents > 0) {
                throw new Zimra_exception('A return and a new sale cannot be on one fiscal receipt. Ring them up separately.');
            }

            $tax     = $this->taxFor($applied === [] ? null : (float) $applied[0]->percent, $row->name, $settings, $config, $today);
            $lines[] = [
                // Goods taken back within a normal sale go in as a discount.
                'receiptLineType'     => ! $isReturn && $cents < 0 ? 'Discount' : 'Sale',
                'receiptLineNo'       => count($lines) + 1,
                'receiptLineHSCode'   => $this->hsCode($row, $tax, $settings, $config),
                'receiptLineName'     => mb_substr(trim((string) $row->name), 0, 200),
                'receiptLineQuantity' => abs($quantity),
                'cents'               => $cents,
            ] + $tax;
        }
        if ($lines === []) {
            throw new Zimra_exception($leftOff === 0 ? 'Nothing was charged.' : 'Every item was left off fiscal receipts.', Zimra_exception::NOT_NEEDED);
        }

        // Rounding each line can leave the sum a few cents away from the total.
        $difference = $totalCents - $leftOff - array_sum(array_column($lines, 'cents'));
        if (abs($difference) > max(2, count($rows))) {
            throw new Zimra_exception('The items add up to ' . number_format((array_sum(array_column($lines, 'cents')) + $leftOff) / 100, 2)
                . ' but the sale total is ' . number_format($totalCents / 100, 2) . '.');
        }
        $largest = array_keys(array_map('abs', array_column($lines, 'cents')), max(array_map('abs', array_column($lines, 'cents'))), true)[0];
        $lines[$largest]['cents'] += $difference;

        return array_map(static function (array $line): array {
            $line['receiptLineTotal'] = $line['cents'] / 100;
            $price                    = round($line['receiptLineTotal'] / $line['receiptLineQuantity'], 6);
            // Left out in the rare case where six decimals cannot give back the exact total.
            if ($price !== 0 && Signer::cents($price * $line['receiptLineQuantity']) === $line['cents']) {
                $line['receiptLinePrice'] = $price;
            }
            unset($line['cents']);

            return array_filter($line, static fn ($value): bool => $value !== null);
        }, $lines);
    }

    /**
     * @return array{taxID:int,taxPercent:?float}
     */
    private function taxFor(?float $percent, string $item, object $settings, array $config, string $today): array
    {
        $valid = self::validTaxes($config, $today);

        if ($percent !== null && $percent > 0 && empty($config['vatNumber'])) {
            throw new Zimra_exception("\"{$item}\" was sold with VAT, but ZIMRA says this business is not registered for VAT.");
        }

        foreach ($valid as $tax) {
            $matches = $percent === null
                ? (int) $tax['taxID'] === (int) $settings->untaxed_tax_id
                : isset($tax['taxPercent']) && abs((float) $tax['taxPercent'] - $percent) < 0.001;
            if ($matches) {
                return ['taxID' => (int) $tax['taxID'], 'taxPercent' => isset($tax['taxPercent']) ? (float) $tax['taxPercent'] : null];
            }
        }

        throw new Zimra_exception($percent === null
            ? "\"{$item}\" has no tax. Choose how untaxed items are reported on the ZIMRA page."
            : "\"{$item}\" was sold with {$percent}% tax, which is not one of the rates ZIMRA gave this device.");
    }

    /**
     * The taxes ZIMRA lets this device use on a day (YYYY-MM-DD).
     */
    public static function validTaxes(array $config, string $today): array
    {
        return array_values(array_filter($config['applicableTaxes'] ?? [], static function (array $tax) use ($today): bool {
            $from = substr((string) ($tax['taxValidFrom'] ?? $tax['validFrom'] ?? ''), 0, 10);
            $till = substr((string) ($tax['taxValidTill'] ?? $tax['validTill'] ?? ''), 0, 10);

            return $from <= $today && ($till === '' || $till >= $today);
        }));
    }

    private function hsCode(object $row, array $tax, object $settings, array $config): ?string
    {
        $code = preg_replace('/\D/', '', (string) $row->hsn_code) ?: preg_replace('/\D/', '', (string) $settings->default_hs_code);
        if ($code === '' && empty($config['vatNumber'])) {
            return null;
        }
        $lengths = ! empty($config['vatNumber']) && empty($tax['taxPercent']) ? [8] : [4, 8];
        if (! in_array(strlen($code), $lengths, true)) {
            throw new Zimra_exception("\"{$row->name}\" needs an HS code of " . implode(' or ', $lengths) . ' digits. Add it to the item, or set a default on the ZIMRA page.');
        }

        return $code;
    }

    private function taxes(array $lines): array
    {
        $taxes = [];

        foreach ($lines as $line) {
            $id = $line['taxID'];
            $taxes[$id] ??= ['taxID' => $id, 'cents' => 0] + (isset($line['taxPercent']) ? ['taxPercent' => $line['taxPercent']] : []);
            $taxes[$id]['cents'] += Signer::cents($line['receiptLineTotal']);
        }
        ksort($taxes);

        return array_values(array_map(static function (array $tax): array {
            $rate                      = (float) ($tax['taxPercent'] ?? 0);
            $tax['taxAmount']          = round($tax['cents'] * $rate / (100 + $rate)) / 100;
            $tax['salesAmountWithTax'] = $tax['cents'] / 100;

            return $tax;
        }, $taxes));
    }

    /**
     * What was really paid, without the change given. The parts always add up
     * to the total; anything not covered is still owed.
     */
    private function payments(int $saleId, int $totalCents): array
    {
        $sign   = $totalCents < 0 ? -1 : 1;
        $left   = abs($totalCents);
        $paid   = [];
        $isCash = false;

        foreach ($this->db->table('sales_payments')->where('sale_id', $saleId)->orderBy('payment_id')->get()->getResult() as $payment) {
            $type = self::moneyType($payment->payment_type);
            if ($type === 'Cash') {
                $isCash = $isCash || (float) $payment->payment_amount !== 0;

                continue;
            }
            $amount = min($left, max(0, $sign * Signer::cents($payment->payment_amount)));
            if ($amount > 0) {
                $paid[$type] = ($paid[$type] ?? 0) + $amount;
                $left -= $amount;
            }
        }
        if ($left > 0) {
            $rest        = $isCash || $paid !== [] && $sign < 0 ? 'Cash' : 'Credit';
            $paid[$rest] = ($paid[$rest] ?? 0) + $left;
        }

        return array_map(
            static fn (string $type, int $cents): array => ['moneyTypeCode' => $type, 'paymentAmount' => $sign * $cents / 100],
            array_keys($paid),
            $paid,
        );
    }

    /**
     * Payment names are saved in the language of the person who made the sale.
     */
    public static function moneyType(string $paymentType): string
    {
        $name = trim(explode(':', $paymentType)[0]);
        $map  = [
            'cash' => 'Cash', 'cash_adjustment' => 'Cash', 'cash_deposit' => 'Cash', 'ecocash' => 'MobileWallet', 'wallet' => 'MobileWallet',
            'card' => 'Card', 'debit' => 'Card', 'credit' => 'Card', 'credit_deposit' => 'Card', 'bank_transfer' => 'BankTransfer',
            'due'  => 'Credit', 'layby' => 'Credit', 'giftcard' => 'Coupon', 'rewards' => 'Coupon',
        ];

        foreach ($map as $key => $type) {
            if ($name === lang("Sales.{$key}") || $name === lang("Sales.{$key}", [], 'en')) {
                return $type;
            }
        }

        return 'Other';
    }

    /**
     * Only a buyer with a TIN can be named on a fiscal invoice.
     */
    private function buyer(?int $customerId): ?array
    {
        $customer = $customerId === null ? null : $this->db->table('customers')
            ->join('people', 'people.person_id = customers.person_id')
            ->where('customers.person_id', $customerId)->get()->getRow();
        $tin  = preg_replace('/\D/', '', (string) ($customer->tax_id ?? ''));
        $name = trim((string) ($customer->company_name ?? '')) ?: trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));
        if (strlen($tin) !== 10 || $name === '') {
            return null;
        }

        return ['buyerRegisterName' => mb_substr($name, 0, 250), 'buyerTIN' => $tin];
    }

    private function credit(array $receipt, object $sale, ?object $original, float $alreadyCredited): array
    {
        if ($original === null) {
            throw new Zimra_exception('ZIMRA needs to know which sale was returned. Enter the original receipt number.');
        }
        if (! in_array($original->status, ['ISSUED', 'SUBMITTED'], true)) {
            throw $original->status === 'SKIPPED'
                ? new Zimra_exception('The original sale was not fiscalised, so there is nothing to credit.', Zimra_exception::NOT_NEEDED)
                : new Zimra_exception('Waiting for the original sale to be fiscalised first.');
        }
        $first = json_decode((string) $original->request_payload, true);
        if ($first['receiptType'] !== 'FiscalInvoice') {
            throw new Zimra_exception('The original receipt is itself a return. Enter the receipt number of the sale.');
        }
        if (Signer::cents(abs($receipt['receiptTotal']) + $alreadyCredited) > Signer::cents($first['receiptTotal'])) {
            throw new Zimra_exception('More is being returned than was paid on the original receipt.');
        }
        if (array_diff(array_column($receipt['receiptTaxes'], 'taxID'), array_column($first['receiptTaxes'], 'taxID')) !== []) {
            throw new Zimra_exception('The returned items are taxed differently from the original receipt.');
        }
        if ($first['receiptCurrency'] !== $receipt['receiptCurrency']) {
            throw new Zimra_exception('The original receipt was in ' . $first['receiptCurrency'] . '.');
        }

        return [
            'receiptNotes'    => mb_substr(trim((string) $sale->comment), 0, 200) ?: 'Goods returned',
            'creditDebitNote' => [
                'deviceID'        => (int) $original->device_id,
                'receiptGlobalNo' => (int) $original->receipt_global_no,
                'fiscalDayNo'     => (int) $original->fiscal_day_no,
            ],
        ];
    }
}
