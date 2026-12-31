<?php
/**
 * What the chosen customer still owes, and taking money towards it.
 *
 * @var string $controller_name
 * @var list<array{id: int, name: string, balance: float, tab: bool, late: bool}> $customer_accounts
 * @var string $customer
 * @var int $customer_id
 * @var bool $sees_laybys
 */
use App\Libraries\Customer_tab;

$owing  = array_values(array_filter($customer_accounts, static fn (array $account): bool => $account['balance'] > 0));
$credit = array_sum(array_map(static fn (array $account): float => max(0, -$account['balance']), $customer_accounts));
?>
<?php if (session('account_error')) { ?><div class="alert alert-danger" role="alert"><?= esc(session('account_error')) ?></div><?php } ?>
<?php if (session('account_voucher')) { ?>
    <div class="alert alert-success" role="status">Payment saved. <a class="btn btn-default btn-sm" target="_blank" href="<?= site_url('sales/accountVoucher/' . (int) session('account_voucher')) ?>"><span class="glyphicon glyphicon-print"></span> Print receipt voucher</a></div>
<?php } ?>
<?php if ($owing !== [] || $credit > 0) { ?>
<div class="till-account">
    <?php foreach (array_slice($owing, 0, 4) as $account) { ?>
        <div><span><?= esc($account['name']) ?><?php if ($account['late']) { ?> <span class="label label-danger">Late</span><?php } ?></span><strong><?= to_currency($account['balance']) ?></strong></div>
    <?php } ?>
    <?php if (count($owing) > 4) { ?><div><span><?= count($owing) - 4 ?> more</span><strong><?= to_currency(array_sum(array_column(array_slice($owing, 4), 'balance'))) ?></strong></div><?php } ?>
    <?php if ($credit > 0) { ?><div><span>Paid ahead on the tab</span><strong><?= to_currency($credit) ?></strong></div><?php } ?>
    <?php if ($owing !== []) { ?>
        <div class="till-account-total"><span>Owes in total</span><strong><?= to_currency(array_sum(array_column($owing, 'balance'))) ?></strong></div>
        <button type="button" class="btn btn-primary btn-sm btn-block" data-toggle="modal" data-target="#account_payment"><span class="glyphicon glyphicon-usd"></span> Pay what they owe</button>
    <?php } ?>
    <?php if ($sees_laybys) { ?><a class="btn btn-link btn-xs btn-block" href="<?= base_url('laybys/history/' . (int) $customer_id) ?>">See everything on their account</a><?php } ?>
</div>
<?php } ?>

<?php if ($owing !== []) { ?>
<div class="modal fade" id="account_payment" tabindex="-1" role="dialog" aria-labelledby="account_payment_title"><div class="modal-dialog modal-sm"><div class="modal-content">
    <?= form_open("{$controller_name}/payAccount", ['id' => 'account_payment_form', 'autocomplete' => 'off']) ?>
        <input type="hidden" name="customer_id" value="<?= (int) $customer_id ?>">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title" id="account_payment_title">Payment from <?= esc($customer) ?></h4></div>
        <div class="modal-body">
            <div class="form-group"><label for="account_id">What for?</label><select class="form-control" id="account_id" name="account_id"><?php foreach ($owing as $account) { ?><option value="<?= $account['id'] ?>" data-owed="<?= to_currency_no_money((string) $account['balance']) ?>"><?= esc($account['name'] . ': ' . to_currency($account['balance'])) ?></option><?php } ?></select></div>
            <div class="form-group"><label for="account_amount">Amount paid</label><input class="form-control" id="account_amount" name="amount" inputmode="decimal" required value="<?= to_currency_no_money((string) $owing[0]['balance']) ?>"><small class="text-muted">They can pay all of it or just a part.</small></div>
            <div class="form-group"><label for="account_method">Paid by</label><select class="form-control" id="account_method" name="method"><?php foreach (Customer_tab::METHODS as $method) { ?><option value="<?= $method ?>" data-code="<?= in_array(lang('Sales.' . $method), get_reference_code_payment_types(), true) ? 1 : 0 ?>"><?= lang('Sales.' . $method) ?></option><?php } ?></select></div>
            <div class="form-group" id="account_reference_field" hidden><label for="account_reference"><?= lang('Sales.approval_code') ?></label><input class="form-control" id="account_reference" name="reference" maxlength="40"></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button><button class="btn btn-success">Save payment</button></div>
    <?= form_close() ?>
</div></div></div>
<script>
$(function () {
    $('#account_id').on('change', function () { $('#account_amount').val($(this).find(':selected').data('owed')); });
    $('#account_method').on('change', function () {
        var code = $(this).find(':selected').data('code') === 1, cash = this.value === 'cash';
        $('#account_reference_field').prop('hidden', cash);
        $('#account_reference').prop('required', code);
        if (cash) { $('#account_reference').val(''); }
    });
    $('#account_payment').on('shown.bs.modal', function () { $('#account_amount').trigger('focus').trigger('select'); });
    $('#account_payment_form').on('submit', function () { $(this).find('.btn-success').prop('disabled', true); });
});
</script>
<?php } ?>
