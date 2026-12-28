<?php
use App\Libraries\Zimra_lib;

$fontSize = min(!empty($config['receipt_font_size']) ? (int)$config['receipt_font_size'] : 10, 10);
$companyName = !empty($config['receipt_show_company_name']) && !empty($config['company'])
    ? $config['company']
    : 'BEAMLINK TECH';
$companyEmail = !empty($config['email']) ? $config['email'] : '';
$cart = $cart ?? [];
$taxes = $taxes ?? [];
$payments = $payments ?? [];
$discount = (float)($discount ?? 0);
$subtotal = (float)($subtotal ?? 0);
$total = (float)($total ?? 0);
$amount_change = (float)($amount_change ?? 0);
$saleId = $sale_id ?? '';
$transactionTime = $transaction_time ?? '';
$employeeName = $employee ?? '';
$customerName = $customer ?? '';
$width = 48;
$rule = str_repeat('-', $width);
$doubleRule = str_repeat('=', $width);

$center = static function (string $text) use ($width): string {
    return str_pad(substr($text, 0, $width), $width, ' ', STR_PAD_BOTH);
};

$pair = static function (string $left, string $right) use ($width): string {
    return substr(str_pad($left, 34) . str_pad($right, 14, ' ', STR_PAD_LEFT), 0, $width);
};

$meta = static function (string $left, string $right): string {
    return substr(str_pad($left, 26) . $right, 0, 48);
};

$columns = static function (string $left, string $middle, string $right): string {
    return substr(str_pad($left, 27) . str_pad($middle, 11) . str_pad($right, 10), 0, 48);
};

$contact = implode(' | ', array_filter([
    preg_replace('/\s+/', ' ', (string)($config['address'] ?? '')),
    $config['phone'] ?? '',
    $companyEmail,
], static fn ($value) => $value !== '' && $value !== null));

$zimraLib = new Zimra_lib();
$isFiscal = !empty($zimra['success']);
$qrUrl = $isFiscal ? $zimra['qr_url'] : '';
$qrDataUri = $zimraLib->renderQrDataUri($qrUrl);
$qrMatrixRows = $zimraLib->getQrMatrixRows($qrUrl);
$wrap = static fn (string $text): array => explode("\n", wordwrap($text, $width, "\n", true));
$discountPercent = $subtotal > 0 ? round(abs($discount) / $subtotal * 100, 1) : 0;
$onlySaleCheck = false;

foreach ($payments as $payment) {
    $onlySaleCheck |= (($payment['payment_type'] ?? '') == lang('Sales.check'));
}

$changeLabel = $amount_change >= 0
    ? ($onlySaleCheck ? 'BALANCE' : 'CHANGE')
    : 'AMOUNT DUE';

$lines = [];
$lines[] = $doubleRule;
$lines[] = $center($companyName);
if ($contact !== '') {
    $lines[] = $center($contact);
}
if ($isFiscal) {
    // What ZIMRA requires on a fiscal receipt (API specification, section 10).
    foreach (array_filter([
        $zimra['test'] ? '*** TEST - NOT A TAX INVOICE ***' : '',
        $zimra['taxpayer'],
        'TIN: ' . $zimra['tin'],
        $zimra['vat_number'] !== '' ? 'VAT No: ' . $zimra['vat_number'] : '',
        $zimra['branch'],
        $zimra['address'],
    ]) as $text) {
        foreach ($wrap((string) $text) as $part) {
            $lines[] = $center($part);
        }
    }
    $lines[] = $rule;
    $lines[] = $center($zimra['title']);
    $lines[] = $rule;
    if ($zimra['buyer'] !== null) {
        array_push($lines, 'Buyer', ...$wrap($zimra['buyer']['buyerRegisterName']));
        $lines[] = 'TIN: ' . $zimra['buyer']['buyerTIN'];
        $lines[] = $rule;
    }
    $lines[] = $meta('Invoice No: ' . $zimra['invoice_no'], 'Fiscal day No: ' . $zimra['fiscal_day_no']);
    $lines[] = 'Customer ref: ' . $zimra['reference'];
    $lines[] = 'Device Serial No: ' . $zimra['device_serial'];
    $lines[] = $meta('Device ID: ' . $zimra['device_id'], $zimra['date']);
    if ($zimra['credited'] !== null) {
        $lines[] = 'Credited invoice: ' . $zimra['credited']['invoice_no'] . '  ' . $zimra['credited']['date'];
        $lines[] = 'Customer ref: ' . $zimra['credited']['reference'];
    }
}
$lines[] = $rule;
$lines[] = $meta('RECEIPT #  ' . $saleId, $transactionTime);
$lines[] = $meta('Cashier: ' . $employeeName, $customerName !== '' ? 'Customer: ' . $customerName : '');
if (!empty($return)) {
    $lines[] = strtoupper(lang('Sales.return')) . ($return['of'] === null ? '' : ' - POS ' . $return['of']);
    if ($return['reason'] !== '') {
        $lines[] = $return['reason'];
    }
}
$lines[] = $rule;
$lines[] = $columns('ITEM', 'QTY', 'AMOUNT');
$lines[] = $rule;

foreach ($cart as $item) {
    if (($item['print_option'] ?? PRINT_YES) != PRINT_YES) {
        continue;
    }

    $itemTotal = $item[($config['receipt_show_total_discount'] ?? false) ? 'total' : 'discounted_total'] ?? 0;
    $name = ($item['name'] ?? '') . (!empty($item['attribute_values']) ? ' ' . $item['attribute_values'] : '');
    $lines[] = $columns(
        strtoupper($name),
        to_quantity_decimals((float)($item['quantity'] ?? 0)),
        to_currency((float)$itemTotal),
    );

    if ((float)($item['quantity'] ?? 0) > 1) {
        $lines[] = '  @ ' . to_currency((float)($item['price'] ?? 0));
    }

    if (!empty($item['description']) && !empty($config['receipt_show_description'])) {
        $lines[] = '  ' . $item['description'];
    }

    if (!empty($item['serialnumber']) && !empty($config['receipt_show_serialnumber'])) {
        $lines[] = '  ' . lang('Sales.serial') . ': ' . $item['serialnumber'];
    }

    if ((float)($item['discount'] ?? 0) > 0) {
        $lines[] = '  ' . (($item['discount_type'] ?? '') == FIXED
            ? to_currency((float)$item['discount']) . ' ' . lang('Sales.discount')
            : to_decimals((float)$item['discount']) . '% ' . lang('Sales.discount'));
    }
}

$lines[] = $rule;
$lines[] = $pair(lang('Sales.sub_total'), to_currency($subtotal));

if ($discount > 0) {
    $lines[] = $pair(lang('Sales.customer_discount') . ' (' . $discountPercent . '%)', '- ' . to_currency(abs($discount)));
}

if (!empty($config['receipt_show_taxes'])) {
    foreach ($taxes as $tax) {
        $lines[] = $pair('Tax ' . (float)$tax['tax_rate'] . '%', to_currency_tax((float)$tax['sale_tax_amount']));
    }
}

$lines[] = $pair('TOTAL', to_currency($total));
$lines[] = $rule;

foreach ($payments as $payment) {
    $splitpayment = explode(':', $payment['payment_type'] ?? '');
    $lines[] = $pair(strtoupper($splitpayment[0]) . ' PAID', to_currency(abs((float)($payment['payment_amount'] ?? 0))));
}

$lines[] = $pair($changeLabel, to_currency(abs($amount_change)));
if ($isFiscal) {
    $lines[] = $rule;
    $lines[] = $pair(($zimra['left_off'] === [] ? 'Total ' : 'Fiscal total ') . $zimra['currency'], number_format($zimra['total'], 2));
    $lines[] = $pair('Number of items', (string) (float) $zimra['item_count']);
    foreach ($zimra['taxes'] as $tax) {
        $lines[] = $rule;
        $lines[] = $pair('Net amount', number_format($tax['net'], 2));
        $lines[] = $pair($tax['label'], number_format($tax['tax'], 2));
        $lines[] = $pair('Gross amount', number_format($tax['gross'], 2));
    }
    if ($zimra['left_off'] !== []) {
        array_push($lines, $rule, ...$wrap(lang('Sales.fiscal_left_off') . ' ' . implode(', ', $zimra['left_off'])));
    }
    if ($zimra['note'] !== '') {
        array_push($lines, $rule, ...$wrap($zimra['note']));
    }
    array_push($lines, $rule, $center('Verification code'), $center($zimra['verification_code']), $center('Check this receipt at'), $center($zimra['verify_at']));
} elseif (isset($zimra)) {
    array_push($lines, $rule, ...$wrap(lang('Sales.fiscal_waiting')));
}

$footerLines = [
    $rule,
    'Terms: Check goods & change before leaving.',
    '3-mo appliance warranty. Exchange within 48h',
    'with receipt + packaging. No cash refunds.',
    $rule,
    $center('Thank you for shopping with us'),
    $doubleRule,
];
?>
<style>
    @page { size: 80mm auto; margin: 0; }
    @media print {
        body { margin: 0 !important; padding: 0 !important; background: #fff !important; }
        #receipt_wrapper { width: 80mm !important; max-width: 80mm !important; margin: 0 !important; padding: 0 !important; }
        /* The desktop app sends the code to the printer itself. */
        .prints-raw-qr #receipt_qr { display: none !important; }
    }
</style>
<script>
    if (/Electron/.test(navigator.userAgent)) {
        document.documentElement.classList.add('prints-raw-qr');
    }
    window.receiptQrMatrix = <?= json_encode($qrMatrixRows) ?>;
</script>

<div id="receipt_wrapper" style="font-family: 'Courier New', Courier, monospace; color: #000; width: 80mm; max-width: 80mm; box-sizing: border-box; overflow: hidden; margin: 0 auto; text-align: center;">
    <pre style="font-family: 'Courier New', Courier, monospace; font-size: <?= $fontSize ?>px; line-height: 1.05; margin: 0; white-space: pre; text-align: left;"><?= esc(implode("\n", $lines)) ?></pre>
    <pre style="font-family: 'Courier New', Courier, monospace; font-size: <?= $fontSize ?>px; line-height: 1.05; margin: 0; white-space: pre; text-align: left;"><?= esc(implode("\n", $footerLines)) ?></pre>
    <?php if ($qrDataUri !== '') { ?>
        <div id="receipt_qr" style="margin: 2px auto; text-align: center;">
            <img src="<?= $qrDataUri ?>" alt="ZIMRA QR code" style="width: 34mm; height: 34mm; display: block; margin: 0 auto;">
        </div>
    <?php } ?>
</div>
