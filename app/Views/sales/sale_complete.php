<?php
/**
 * What the cashier sees right after a sale: the change to hand over, whether
 * the receipt printed, and the next customer.
 *
 * Card, EcoCash and bank sales print by themselves ($auto_print). After a cash
 * sale the big button prints it.
 *
 * @var int   $sale_id_num
 * @var float $total
 * @var float $amount_change
 * @var array $payments
 * @var array $cart
 * @var bool  $auto_print
 * @var int   $print_job_count
 * @var array|null $zimra
 */
$paid = array_sum(array_map(static fn (array $p): float => empty($p['cash_adjustment']) ? (float) $p['payment_amount'] : 0, $payments));
// Cash goes in or change comes out, so the cash box opens.
$in_cash = array_filter($payments, static fn (array $p): bool => $p['payment_type'] === lang('Sales.cash') && ((float) $p['payment_amount'] !== 0.0 || (float) ($p['cash_refund'] ?? 0) !== 0.0)) !== [];
?>
<link rel="stylesheet" href="<?= base_url('css/till.css') . '?v=' . filemtime(FCPATH . 'css/till.css') ?>">

<div class="sale-done" id="sale_done" role="dialog" aria-modal="true" aria-labelledby="sale_done_title" data-auto-print="<?= $auto_print ? '1' : '0' ?>" data-cash="<?= $in_cash ? '1' : '0' ?>">
    <div class="sale-done-card">
        <h2 id="sale_done_title"><span class="glyphicon glyphicon-ok-sign text-success"></span> <?= lang('Sales.sale_complete') ?></h2>
        <div>
            <?= lang('Sales.total') ?> <strong><?= to_currency($total) ?></strong> ·
            <?= lang('Sales.paid') ?> <strong><?= to_currency($paid) ?></strong>
            (<?= esc(implode(', ', array_unique(array_column(array_filter($payments, static fn (array $p): bool => (float) $p['payment_amount'] !== 0), 'payment_type')))) ?>)
        </div>

        <?php if ($amount_change > 0) { ?>
            <div class="sale-done-change"><?= lang('Sales.change_to_give') ?> <strong><?= to_currency($amount_change) ?></strong></div>
        <?php } ?>

        <?php if (isset($zimra) && ! $zimra['success']) { ?>
            <div class="alert alert-warning"><?= lang('Sales.fiscal_waiting') ?><br><small><?= esc($zimra['message'] ?? '') ?></small></div>
        <?php } ?>

        <div class="till-status" id="print_status" role="status" hidden></div>
        <div class="sale-done-print">
            <button type="button" class="btn btn-primary btn-block" id="print_receipt_button"><span class="glyphicon glyphicon-print"></span> <?= lang('Sales.print_receipt') ?></button>
        </div>
        <button type="button" class="btn btn-success btn-block till-action" id="new_sale_button"><span class="glyphicon glyphicon-shopping-cart"></span> <?= lang('Sales.new_sale') ?></button>

        <div class="sale-done-row">
            <button type="button" class="btn btn-default" data-toggle="modal" data-target="#send_to_printing_modal"><span class="glyphicon glyphicon-send"></span> <?= lang('Sales.send_to_printing') ?><?= $print_job_count > 0 ? " ({$print_job_count})" : '' ?></button>
            <a href="<?= site_url("sales/invoice/{$sale_id_num}") ?>" target="_blank" class="btn btn-default"><?= lang('Sales.print_a4') ?></a>
            <a href="<?= site_url("sales/voucher/{$sale_id_num}") ?>" target="_blank" class="btn btn-default">Receipt voucher</a>
            <button type="button" class="btn btn-default" id="view_receipt_button"><?= lang('Sales.view_receipt') ?></button>
        </div>
    </div>
</div>

<?= view('sales/print_handoff', ['handoff_sale_id' => $sale_id_num]) ?>
<?= view('sales/till_config') ?>
<script>
(function () {
    const screen = document.getElementById('sale_done');
    const status = document.getElementById('print_status');
    const button = document.getElementById('print_receipt_button');
    const next = document.getElementById('new_sale_button');
    const text = <?= json_encode([
        'printing' => lang('Sales.printing_receipt') . '…',
        'printed'  => lang('Sales.receipt_printed'),
        'failed'   => lang('Sales.receipt_not_printed'),
    ], JSON_HEX_TAG) ?>;

    function show(message, state) {
        status.hidden = false;
        status.textContent = message;
        status.className = 'till-status ' + state;
    }

    function print() {
        button.disabled = true;
        show(text.printing, 'is-waiting');
        // Let the message appear first: the browser's own print call blocks the page.
        setTimeout(function () {
            Promise.resolve().then(function () { return printdoc(); }).then(function (result) {
                if (result && result.success === false) {
                    throw new Error(result.error || '');
                }
                show(text.printed, 'is-waiting');
                next.focus();
            }).catch(function (error) {
                show(text.failed + (error && error.message ? ': ' + error.message : ''), 'is-failed');
                button.focus();
            }).finally(function () { button.disabled = false; });
        }, 200);
    }

    button.addEventListener('click', print);
    next.addEventListener('click', function () { window.location.href = window.TILL.urls.sales; });
    document.getElementById('view_receipt_button').addEventListener('click', function () { screen.style.display = 'none'; });

    window.addEventListener('load', function () {
        if (screen.dataset.cash === '1') {
            window.tillPc.openDrawer().catch(function (error) { show('The cash box did not open: ' + error.message, 'is-failed'); });
        }
        if (screen.dataset.autoPrint === '1') {
            print();
        } else {
            button.focus();
        }
    });
})();
</script>
