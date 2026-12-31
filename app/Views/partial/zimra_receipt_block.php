<?php
/**
 * The ZIMRA part of an A4 invoice: who issued it, the fiscal numbers, the VAT
 * table and the QR code. Empty when the sale has no fiscal receipt.
 *
 * @var array|null $zimra see Zimra_lib::forSale()
 */

use App\Libraries\Zimra_lib;

if (! isset($zimra)) {
    return;
}
if (! $zimra['success']) { ?>
    <p><?= lang('Sales.fiscal_waiting') ?></p>
    <?php return;
} ?>
<div class="fiscal-block" style="text-align: left; font-size: 11px; line-height: 1.5;">
    <?php if ($zimra['test']) { ?><strong>TEST - NOT A TAX INVOICE</strong><br><?php } ?>
    <strong><?= esc($zimra['title']) ?></strong><br>
    <?= esc($zimra['taxpayer']) ?><br>
    TIN: <?= esc($zimra['tin']) ?><?= $zimra['vat_number'] !== '' ? ' · VAT No: ' . esc($zimra['vat_number']) : '' ?><br>
    <?= esc(implode(', ', array_filter([$zimra['branch'], $zimra['address']]))) ?><br>
    <?php if ($zimra['buyer'] !== null) { ?>
        Buyer: <?= esc($zimra['buyer']['buyerRegisterName']) ?>, TIN: <?= esc($zimra['buyer']['buyerTIN']) ?><br>
    <?php } ?>
    Invoice No: <?= esc($zimra['invoice_no']) ?> · Fiscal day No: <?= esc($zimra['fiscal_day_no']) ?><br>
    Customer ref: <?= esc($zimra['reference']) ?><br>
    Device Serial No: <?= esc($zimra['device_serial']) ?> · Device ID: <?= esc($zimra['device_id']) ?><br>
    Date: <?= esc($zimra['date']) ?><br>
    <?php if ($zimra['credited'] !== null) { ?>
        Credited invoice: <?= esc($zimra['credited']['invoice_no']) ?>, <?= esc($zimra['credited']['date']) ?> (<?= esc($zimra['credited']['reference']) ?>)<br>
    <?php } ?>
    <?php if ($zimra['note'] !== '') { ?>Note: <?= esc($zimra['note']) ?><br><?php } ?>

    <table style="width: 100%; margin: 6px 0; font-size: 11px;">
        <?php foreach ($zimra['taxes'] as $tax) { ?>
            <tr>
                <td><?= esc($tax['label']) ?></td>
                <td style="text-align: right;">Net <?= number_format($tax['net'], 2) ?></td>
                <td style="text-align: right;">VAT <?= number_format($tax['tax'], 2) ?></td>
                <td style="text-align: right;"><?= number_format($tax['gross'], 2) ?></td>
            </tr>
        <?php } ?>
        <tr>
            <td colspan="3"><strong>Total <?= esc($zimra['currency']) ?></strong></td>
            <td style="text-align: right;"><strong><?= number_format($zimra['total'], 2) ?></strong></td>
        </tr>
    </table>

    <?php if ($zimra['left_off'] !== []) { ?><?= lang('Sales.fiscal_left_off') ?> <?= esc(implode(', ', $zimra['left_off'])) ?><br><?php } ?>

    <div style="text-align: center;">
        <img src="<?= (new Zimra_lib())->renderQrDataUri($zimra['qr_url']) ?>" alt="ZIMRA QR code" style="width: 34mm; height: 34mm;"><br>
        Verification code: <strong><?= esc($zimra['verification_code']) ?></strong><br>
        Check this receipt at <?= esc($zimra['verify_at']) ?>
    </div>
</div>
