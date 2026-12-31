<?php
use App\Libraries\Print_till;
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

// Names can have letters that take more than one byte, so everything counts letters.
$pad  = static fn (string $text, int $size): string => $text . str_repeat(' ', max(0, $size - mb_strlen($text)));
$wrap = static function (string $text, int $size = 48): array {
    $lines = [''];

    foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
        $last = array_key_last($lines);
        if ($lines[$last] !== '' && mb_strlen($lines[$last] . ' ' . $word) > $size) {
            $lines[++$last] = '';
        }
        $parts        = mb_str_split($word, $size) ?: [''];
        $lines[$last] = ltrim($lines[$last] . ' ' . array_shift($parts));
        array_push($lines, ...$parts);
    }

    return $lines;
};
$center = static function (string $text) use ($width): string {
    $text = mb_substr($text, 0, $width);

    return str_repeat(' ', intdiv($width - mb_strlen($text), 2)) . $text;
};
// Something on the left and its amount at the right edge.
$pair = static function (string $left, string $right) use ($width, $pad): string {
    return $pad(mb_substr($left, 0, max(0, $width - mb_strlen($right) - 1)), $width - mb_strlen($right)) . $right;
};
$columns = static function (string $left, string $middle, string $right) use ($pad): string {
    return $pad($left, 27) . $pad($middle, 9) . str_repeat(' ', max(0, 12 - mb_strlen($right))) . $right;
};

$contact = array_filter([
    preg_replace('/\s+/', ' ', (string)($config['address'] ?? '')),
    $config['phone'] ?? '',
    $companyEmail,
], static fn ($value) => $value !== '' && $value !== null);

$zimraLib = new Zimra_lib();
$isFiscal = !empty($zimra['success']);
$qrUrl = $isFiscal ? $zimra['qr_url'] : '';
$qrDataUri = $zimraLib->renderQrDataUri($qrUrl);
$qrMatrixRows = $zimraLib->getQrMatrixRows($qrUrl);
$discountPercent = $subtotal > 0 ? round(abs($discount) / $subtotal * 100, 1) : 0;
$onlySaleCheck = false;

foreach ($payments as $payment) {
    $onlySaleCheck |= (($payment['payment_type'] ?? '') == lang('Sales.check'));
}

$changeLabel = $amount_change >= 0
    ? ($onlySaleCheck ? 'BALANCE' : 'CHANGE')
    : 'AMOUNT DUE';

$lines = [];
foreach ($contact as $text) {
    array_push($lines, ...array_map($center, $wrap((string) $text)));
}
$lines[] = '';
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
    array_push($lines, 'Invoice No: ' . $zimra['invoice_no'], 'Fiscal day No: ' . $zimra['fiscal_day_no']);
    $lines[] = 'Customer ref: ' . $zimra['reference'];
    $lines[] = 'Device Serial No: ' . $zimra['device_serial'];
    $lines[] = $pair('Device ID: ' . $zimra['device_id'], $zimra['date']);
    if ($zimra['credited'] !== null) {
        $lines[] = 'Credited invoice: ' . $zimra['credited']['invoice_no'] . '  ' . $zimra['credited']['date'];
        $lines[] = 'Customer ref: ' . $zimra['credited']['reference'];
    }
}
$lines[] = $rule;
$lines[] = $pair('Receipt: ' . $saleId, $transactionTime);
array_push($lines, ...$wrap('Cashier: ' . $employeeName));
if ($customerName !== '') {
    array_push($lines, ...$wrap('Customer: ' . $customerName));
}
if (!empty($return)) {
    $lines[] = strtoupper(lang('Sales.return')) . ($return['of'] === null ? '' : ' - POS ' . $return['of']);
    if ($return['reason'] !== '') {
        array_push($lines, ...$wrap($return['reason']));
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
    // A long name goes on over the next lines instead of being cut off.
    $nameLines = $wrap(mb_strtoupper($name), 26);
    $lines[]   = $columns(
        array_shift($nameLines),
        to_quantity_decimals((float)($item['quantity'] ?? 0)),
        to_currency((float)$itemTotal),
    );
    array_push($lines, ...$nameLines);

    if (! in_array((float)($item['quantity'] ?? 0), [0.0, 1.0], true)) {
        $lines[] = '  @ ' . to_currency((float)($item['price'] ?? 0));
    }

    if (!empty($item['description']) && !empty($config['receipt_show_description'])) {
        array_push($lines, ...array_map(static fn (string $part): string => '  ' . $part, $wrap((string) $item['description'], 44)));
    }

    if (!empty($item['serialnumber']) && !empty($config['receipt_show_serialnumber'])) {
        $lines[] = '  ' . (($item['item_number'] ?? '') === Print_till::ITEM_NUMBER ? 'Reference' : lang('Sales.serial')) . ': ' . $item['serialnumber'];
    }

    if ((float)($item['discount'] ?? 0) > 0) {
        $lines[] = '  ' . (($item['discount_type'] ?? '') == FIXED
            ? to_currency((float)$item['discount']) . ' ' . lang('Sales.discount')
            : to_decimals((float)$item['discount']) . '% ' . lang('Sales.discount'));
    }
    $lines[] = '';
}

$showTaxes = !empty($config['receipt_show_taxes']);
// The subtotal leaves out the tax inside the prices. Without the tax lines it would not add up to the total.
if ($showTaxes || $discount > 0) {
    $lines[] = $rule;
    $lines[] = $pair(lang('Sales.sub_total'), to_currency($showTaxes ? $subtotal : $total + abs($discount)));
}

if ($discount > 0) {
    $lines[] = $pair(lang('Sales.customer_discount') . ' (' . $discountPercent . '%)', '- ' . to_currency(abs($discount)));
}

if ($showTaxes) {
    foreach ($taxes as $tax) {
        $lines[] = $pair('Tax ' . (float)$tax['tax_rate'] . '%', to_currency_tax((float)$tax['sale_tax_amount']));
    }
}

$lines[] = $doubleRule;
$lines[] = $pair('TOTAL', to_currency($total));
$lines[] = $doubleRule;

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

array_push(
    $lines,
    '',
    $rule,
    '',
    $center('Check goods and change before leaving.'),
    $center('3-month appliance warranty.'),
    $center('Exchange within 48 hours with the receipt'),
    $center('and packaging. No cash refunds.'),
    '',
    $center('Thank you for shopping with us'),
);
array_unshift($lines, ...array_map($center, $wrap(mb_strtoupper($companyName))));

/*
 * Windows often drives these printers as "Generic / Text Only": it sends letters and line ends, nothing else.
 * Sizes, positions and gaps are lost, and so are empty lines, unless they hold a non-breaking space.
 * Between two pages the line end is lost too, so every line is as wide as the paper: the next one then starts on a new row anyway.
 * Letters outside plain ASCII come out as other signs.
 */
$printable = static function (array $lines): string {
    $text = strtr(implode("\n", $lines), ['×' => 'x', '–' => '-', '—' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '…' => '...']);
    $text = (string) preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_D));

    return implode("\n", array_map(static fn (string $line): string => $line . str_repeat("\u{00A0}", max(0, 48 - mb_strlen($line))), explode("\n", $text)));
};
// The paper is torn about 25mm above the line being printed, so that much has to follow the text.
// The last line is held back until the next receipt, and other printers drop blank paper unless something is printed below it.
$feedLines = max(0, min(30, (int) ($config['receipt_feed_lines'] ?? 10)));
$feed      = $feedLines < 2 ? array_fill(0, $feedLines, '') : [...array_fill(0, $feedLines - 2, ''), '.', ''];
$preStyle  = "font-family: 'Courier New', Courier, monospace; font-size: {$fontSize}px; line-height: 1.3; margin: 0; white-space: pre; text-align: left;";
?>
<style>
    @page { margin: 0; }
    @media print {
        body { margin: 0 !important; padding: 0 !important; background: #fff !important; }
        .container, .container .row { width: auto !important; margin: 0 !important; padding: 0 !important; }
        /* 80mm paper has 72mm that can be printed on: 48 letters of 9px take 69mm. */
        #receipt_wrapper { width: 72mm !important; max-width: 72mm !important; margin: 0 !important; padding: 0 0 0 1mm !important; }
        #receipt_wrapper pre { font-size: 9px !important; font-weight: bold; color: #000 !important; background: none !important; border: 0 !important; padding: 0 !important; margin: 0 !important; overflow: visible !important; }
        #receipt_feed { display: block !important; }
        /* The desktop app sends the code to the printer itself, and cuts the paper. */
        .prints-raw-qr #receipt_qr, .prints-raw-qr #receipt_feed { display: none !important; }
    }
    #receipt_feed { display: none; }
</style>
<script>
    if (/Electron/.test(navigator.userAgent)) {
        document.documentElement.classList.add('prints-raw-qr');
    }
    window.receiptQrMatrix = <?= json_encode($qrMatrixRows) ?>;
</script>

<div id="receipt_wrapper" style="font-family: 'Courier New', Courier, monospace; color: #000; width: 80mm; max-width: 80mm; box-sizing: border-box; overflow: hidden; margin: 0 auto; text-align: center;">
    <pre id="receipt_text" style="<?= $preStyle ?>"><?= esc($printable($lines)) ?></pre>
    <?php if ($qrDataUri !== '') { ?>
        <div id="receipt_qr" style="margin: 2px auto; text-align: center;">
            <img src="<?= $qrDataUri ?>" alt="ZIMRA QR code" style="width: 34mm; height: 34mm; display: block; margin: 0 auto;">
        </div>
    <?php } ?>
    <pre id="receipt_feed" aria-hidden="true" style="<?= $preStyle ?>"><?= $printable($feed) ?></pre>
</div>
