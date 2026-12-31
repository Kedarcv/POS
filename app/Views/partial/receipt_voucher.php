<?php
/**
 * Receipt voucher for money received: one copy for the customer and one to keep, cut along the line.
 *
 * @var string $number
 * @var string $date
 * @var string $from
 * @var string $address
 * @var string $amount
 * @var string $paid_by
 * @var string $details
 * @var string $back    where the Back button goes
 * @var array  $config
 */
$row = static function (string $label, string $value): void { ?><tr><td><?= $label ?></td><th><?= esc($value) ?></th></tr><?php };
?>
<?= view('partial/header') ?>
<?= view('partial/document_style') ?>
<style>
    .voucher-body { border: 1px solid #bbb; border-top: 0; padding: 18px 16px 22px; }
    .voucher-body td { width: 120px; padding: 3px 0; vertical-align: top; }
    .voucher-body th { padding: 3px 0; text-align: left; }
    .voucher-body .gap td { height: 26px; }
    .voucher-sign { display: flex; gap: 40px; margin-top: 26px; }
    .voucher-sign span:last-child { flex: 0 1 460px; border-bottom: 1px solid #111; }
    .voucher-cut { margin: 34px 0; border-top: 1px dashed #888; height: 0; }
    .voucher-cut span { position: relative; top: -13px; background: #fff; padding-right: 6px; font-size: 18px; }
</style>
<div class="print_hide" style="max-width:820px;margin:15px auto 5px;text-align:right;">
    <a class="btn btn-default btn-sm pull-left" href="<?= esc($back, 'attr') ?>"><span class="glyphicon glyphicon-arrow-left"></span> Back</a>
    <button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</div>
<div class="doc">
    <?php foreach ([1, 2] as $copy) { ?>
        <?php if ($copy === 2) { ?><div class="voucher-cut"><span>&#9986;</span></div><?php } ?>
        <?= view('partial/document_head', ['title' => 'Receipt Voucher', 'facts' => ['Number' => $number, 'Date' => $date]]) ?>
        <div class="doc-bar">Receipt Voucher</div>
        <div class="voucher-body">
            <table>
                <?php $row('Received From', $from) ?>
                <?php $row('Address', $address) ?>
                <tr class="gap"><td colspan="2"></td></tr>
                <?php $row('Amount', $amount) ?>
                <?php $row('Paid By', $paid_by) ?>
                <?php $row('Details', $details) ?>
            </table>
            <div class="voucher-sign"><span>Received By</span><span></span></div>
        </div>
    <?php } ?>
</div>
<?= view('partial/footer') ?>
