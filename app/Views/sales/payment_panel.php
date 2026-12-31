<?php
/**
 * Taking the money: amount due, how the customer pays, change.
 * The behaviour is in public/js/till.js.
 *
 * @var string      $controller_name
 * @var array       $payment_options
 * @var string|null $selected_payment_type
 * @var array       $payments
 * @var float       $total
 * @var float       $payments_total
 * @var float       $amount_due
 * @var float       $amount_change
 * @var bool        $payments_cover_total
 * @var bool        $pos_mode
 * @var string      $mode
 * @var string      $mode_label
 * @var array       $unclaimed_ecocash
 * @var bool        $ecocash_ready
 */
$icons = [
    lang('Sales.cash')          => 'usd',
    lang('Sales.ecocash')       => 'phone',
    lang('Sales.card')          => 'credit-card',
    lang('Sales.credit')        => 'credit-card',
    lang('Sales.debit')         => 'credit-card',
    lang('Sales.bank_transfer') => 'transfer',
    lang('Sales.pesepay')       => 'globe',
    lang('Sales.layby')         => 'calendar',
    lang('Sales.tab')           => 'list-alt',
    lang('Sales.due')           => 'time',
    lang('Sales.giftcard')      => 'gift',
    lang('Sales.rewards')       => 'star',
    lang('Sales.wallet')        => 'folder-close',
];
$first         = [lang('Sales.cash'), lang('Sales.ecocash'), lang('Sales.card'), lang('Sales.bank_transfer'), lang('Sales.tab')];
$options       = array_values(array_unique(array_merge(array_intersect($first, $payment_options), $payment_options)));
$selected      = in_array($selected_payment_type, $options, true) ? $selected_payment_type : ($options[0] ?? '');
$owes_customer = $mode === 'return';
?>

<div class="till-due <?= $payments_cover_total ? 'is-paid' : '' ?>">
    <div class="till-due-label">
        <?php if ($payments_cover_total && $amount_change > 0) { ?>
            <?= lang('Sales.change_to_give') ?>
        <?php } else { ?>
            <?= $owes_customer ? lang('Sales.return') : lang('Sales.amount_due') ?>
        <?php } ?>
    </div>
    <div class="till-due-amount" id="sale_amount_due"><?= to_currency($payments_cover_total ? max(0, $amount_change) : $amount_due) ?></div>
    <div class="till-due-detail">
        <?= lang('Sales.total') ?> <span id="sale_total"><?= to_currency($total) ?></span>
        <?php if ((float) $payments_total !== 0) { ?>
            · <?= lang('Sales.paid') ?> <?= to_currency($payments_total) ?>
        <?php } ?>
    </div>
</div>

<?php if (count($payments) > 0) { ?>
    <ul class="till-payments" id="payment_contents">
        <?php foreach ($payments as $payment_id => $payment) { ?>
            <li>
                <span>
                    <?= esc($payment['payment_type']) ?>
                    <?php if (! empty($payment['reference_code'])) { ?><small><?= esc($payment['reference_code']) ?></small><?php } ?>
                </span>
                <strong><?= to_currency($payment['payment_amount']) ?></strong>
                <button type="button" class="btn btn-link btn-xs delete_payment_button" data-payment-id="<?= esc(base64url_encode((string) $payment_id), 'attr') ?>" aria-label="<?= lang('Common.delete') . ' ' . esc($payment['payment_type'], 'attr') ?>">
                    <span class="glyphicon glyphicon-trash"></span>
                </button>
            </li>
        <?php } ?>
    </ul>
<?php } ?>

<?php if ($payments_cover_total) { ?>
    <?php if ($pos_mode) { ?>
        <button type="button" class="btn btn-success btn-block till-action" id="finish_sale_button">
            <span class="glyphicon glyphicon-ok"></span> <?= lang('Sales.complete_sale') ?>
        </button>
    <?php } ?>
<?php } else { ?>
    <?= form_open("{$controller_name}/addPayment", ['id' => 'add_payment_form', 'autocomplete' => 'off']) ?>
        <input type="hidden" name="complete_after_payment" value="0">
        <input type="hidden" name="payment_type" id="payment_types" value="<?= esc($selected, 'attr') ?>">

        <div class="till-methods is-collapsed" role="radiogroup" aria-label="<?= lang('Sales.payment_type') ?>">
            <?php foreach ($options as $i => $option) { ?>
                <button type="button" role="radio" aria-checked="<?= $option === $selected ? 'true' : 'false' ?>"
                    class="till-method <?= $option === lang('Sales.tab') ? 'till-method-tab' : ($i >= 5 ? 'till-method-small' : '') ?>" data-type="<?= esc($option, 'attr') ?>">
                    <span class="glyphicon glyphicon-<?= $icons[$option] ?? 'tag' ?>"></span>
                    <span><?= esc($option === lang('Sales.tab') && ! $owes_customer ? lang('Sales.add_to_tab') : $option) ?></span>
                </button>
            <?php } ?>
        </div>
        <?php if (count($options) > 5) { ?>
            <button type="button" class="btn btn-link btn-xs till-more" id="more_methods"><?= lang('Sales.more_payment_types') ?> <span class="caret"></span></button>
        <?php } ?>

        <div class="till-field" id="amount_field">
            <label for="amount_tendered" id="amount_tendered_label"><?= lang($owes_customer ? 'Sales.return_amount' : 'Sales.amount_received') ?></label>
            <div class="till-amount">
                <input type="text" inputmode="decimal" name="amount_tendered" id="amount_tendered" class="form-control" value="<?= to_currency_no_money($amount_due) ?>">
                <button type="button" class="btn btn-default" id="keypad_toggle" aria-expanded="false" aria-controls="keypad" title="Keypad"><span class="glyphicon glyphicon-th"></span></button>
            </div>
        </div>

        <div class="till-notes" id="quick_tender"></div>

        <div class="till-keypad" id="keypad" hidden>
            <?php foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '.', '0', 'back'] as $key) { ?>
                <button type="button" class="btn btn-default" data-key="<?= $key ?>" <?= $key === 'back' ? 'aria-label="' . lang('Common.delete') . '"' : '' ?>><?= $key === 'back' ? '&#9003;' : $key ?></button>
            <?php } ?>
        </div>

        <div class="till-change" id="change_row" aria-live="polite" hidden>
            <span id="change_due_label"></span>
            <strong id="change_due_amount"></strong>
        </div>

        <div class="till-field" id="reference_field" hidden>
            <label for="reference_code"><?= lang('Sales.approval_code') ?> <span id="reference_optional" hidden>(<?= lang('Sales.optional') ?>)</span></label>
            <input type="text" name="reference_code" id="reference_code" class="form-control" maxlength="40" disabled>
            <p class="help-block"><?= lang('Sales.approval_code_hint') ?></p>
        </div>

        <div id="layby_field" hidden>
            <div class="till-field till-field-pair">
                <div>
                    <label for="layby_installment_count"><?= lang('Sales.layby_installments') ?></label>
                    <input type="number" min="1" max="120" name="layby_installment_count" id="layby_installment_count" class="form-control" value="3" disabled>
                </div>
                <div>
                    <label for="layby_frequency"><?= lang('Sales.layby_frequency') ?></label>
                    <select name="layby_frequency" id="layby_frequency" class="form-control" disabled>
                        <option value="weekly"><?= lang('Sales.layby_weekly') ?></option>
                        <option value="biweekly"><?= lang('Sales.layby_biweekly') ?></option>
                        <option value="monthly" selected><?= lang('Sales.layby_monthly') ?></option>
                    </select>
                </div>
            </div>
            <p class="help-block" id="layby_summary"></p>
        </div>

        <div id="ecocash_field" hidden>
            <?php if (count($unclaimed_ecocash) > 0) { ?>
                <div class="till-unclaimed">
                    <strong><?= lang('Sales.ecocash_unclaimed') ?></strong>
                    <?php foreach ($unclaimed_ecocash as $paid) {
                        $msisdn = json_decode((string) $paid->gateway_payload, true)['msisdn'] ?? ''; ?>
                        <div>
                            <span><?= to_currency($paid->amount) ?> · <?= esc($msisdn) ?> · <?= to_datetime(strtotime($paid->created_at)) ?></span>
                            <button type="button" class="btn btn-default btn-xs use-ecocash" data-reference="<?= esc($paid->reference, 'attr') ?>" data-amount="<?= to_currency_no_money($paid->amount) ?>"><?= lang('Sales.ecocash_use') ?></button>
                        </div>
                    <?php } ?>
                </div>
            <?php } ?>
            <?php if (! $ecocash_ready) { ?>
                <div class="alert alert-warning" id="ecocash_off"><span class="glyphicon glyphicon-warning-sign"></span> <?= lang('Sales.ecocash_not_ready') ?></div>
            <?php } else { ?>
                <div class="till-field">
                    <label for="ecocash_phone"><?= lang('Sales.phone_number') ?></label>
                    <input type="tel" id="ecocash_phone" class="form-control" placeholder="0771234567">
                </div>
            <?php } ?>
            <div id="ecocash_status" class="till-status" role="status" hidden></div>
            <button type="button" class="btn btn-default btn-block" id="ecocash_check" hidden><span class="glyphicon glyphicon-refresh"></span> <?= lang('Sales.ecocash_check_again') ?></button>
            <?php if ($ecocash_ready) { ?>
                <button type="button" class="btn btn-link btn-sm" id="ecocash_by_code" aria-expanded="false"><?= lang('Sales.ecocash_already_paid') ?></button>
            <?php } ?>
            <div id="ecocash_manual" <?= $ecocash_ready ? 'hidden' : '' ?>>
                <div class="till-field">
                    <label for="ecocash_code"><?= lang('Sales.ecocash_manual') ?></label>
                    <input type="text" id="ecocash_code" class="form-control" maxlength="40" autocomplete="off" placeholder="MP261231.1148.A12345">
                </div>
                <label class="checkbox-inline"><input type="checkbox" name="ecocash_seen" id="ecocash_seen" value="1"> <?= lang('Sales.ecocash_seen') ?></label>
            </div>
        </div>
    <?= form_close() ?>

    <button type="button" class="btn btn-success btn-block till-action" id="add_payment_button">
        <span class="glyphicon glyphicon-ok"></span> <span id="payment_action_label"><?= lang('Sales.take_payment') ?></span>
    </button>
<?php } ?>
