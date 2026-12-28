<?php
/**
 * Taking goods back: from which receipt, and why.
 *
 * @var array{sale_id: int, time: string, paid: string}|null $return_from
 * @var string                                               $return_reason
 * @var string                                               $return_note
 * @var bool                                                 $fiscal_on
 */
use App\Libraries\Returns;

$reasons = ['' => lang('Sales.return_choose')];

foreach (Returns::REASONS as $code) {
    $reasons[$code] = Returns::reasonName($code);
}
?>
<div class="panel panel-warning" id="return_panel">
    <div class="panel-body">
        <strong><?= lang('Sales.return_goods') ?></strong>
        <?php if ($return_from !== null) { ?>
            <p><?= esc(lang('Sales.return_from', ['POS ' . $return_from['sale_id'], $return_from['time']])) ?><br>
                <?= esc(lang('Sales.return_paid', [$return_from['paid']])) ?></p>
            <p class="help-block"><?= lang('Sales.return_remove_kept') ?></p>
        <?php } else { ?>
            <?= form_open('sales/returnFrom', ['class' => 'form-inline', 'style' => 'margin:8px 0;']) ?>
                <label for="return_receipt"><?= lang('Sales.return_receipt_no') ?></label>
                <input type="text" id="return_receipt" name="receipt" class="form-control input-sm" placeholder="POS 123" autocomplete="off" required>
                <button class="btn btn-primary btn-sm"><?= lang('Sales.return_find') ?></button>
            <?= form_close() ?>
            <p class="help-block"><?= lang($fiscal_on ? 'Sales.return_no_receipt_zimra' : 'Sales.return_no_receipt') ?></p>
        <?php } ?>
        <div class="form-inline">
            <label for="return_reason"><?= lang('Sales.return_why') ?></label>
            <?= form_dropdown('return_reason', $reasons, $return_reason, ['id' => 'return_reason', 'class' => 'form-control input-sm']) ?>
            <input type="text" id="return_note" class="form-control input-sm" maxlength="255" value="<?= esc($return_note, 'attr') ?>" placeholder="<?= esc(lang('Sales.return_note'), 'attr') ?>" aria-label="<?= esc(lang('Sales.return_note'), 'attr') ?>">
        </div>
    </div>
</div>
