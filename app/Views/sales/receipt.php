<?php
/**
 * @var int $sale_id_num
 * @var bool $print_after_sale
 * @var bool $is_new_sale
 * @var string $receipt_template_view
 * @var array $config
 */

use App\Models\Employee;

$template = $receipt_template_view ?? 'receipt_default';
$is_new_sale = !empty($is_new_sale);

?>

<?= view('partial/header') ?>

<?php if (!empty($customer_email)): ?>
    <script type="text/javascript">
        $(document).ready(function() {
            var send_email = function() {
                $.get('<?= site_url() . esc("/sales/sendPdf/$sale_id_num/receipt") ?>',
                    function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        })
                    }, 'json'
                );
            };

            $("#show_email_button").click(send_email);

            <?php if (!empty($email_receipt)): ?>
                send_email();
            <?php endif; ?>
        });
    </script>
<?php endif; ?>

<?= view('partial/print_receipt', [
    'print_after_sale' => !empty($print_after_sale) && !$is_new_sale,
    'selected_printer' => 'receipt_printer',
]) ?>

<?php if ($is_new_sale) { ?>
    <?= view('sales/sale_complete') ?>
<?php } ?>

<div class="print_hide" id="control_buttons" style="text-align: right;">
    <a href="javascript:printdoc();">
        <div class="btn btn-info btn-sm" id="show_print_button"><?= '<span class="glyphicon glyphicon-print">&nbsp;</span>' . lang('Common.print') ?></div>
    </a>
    <a href="<?= site_url("sales/invoice/$sale_id_num") ?>" target="_blank" class="btn btn-primary btn-sm" id="show_a4_button">
        <span class="glyphicon glyphicon-file">&nbsp;</span>Print A4 invoice
    </a>
    <a href="<?= site_url("sales/voucher/$sale_id_num") ?>" target="_blank" class="btn btn-default btn-sm"><span class="glyphicon glyphicon-file">&nbsp;</span>Receipt voucher</a>
    <?php if (!empty($customer_email)): ?>
        <a href="javascript:void(0);">
            <div class="btn btn-info btn-sm" id="show_email_button"><?= '<span class="glyphicon glyphicon-envelope">&nbsp;</span>' . lang('Sales.send_receipt') ?></div>
        </a>
    <?php endif; ?>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_sales_button']) ?>
    <?php
    $employee = model(Employee::class);
    if ($employee->has_grant('reports_sales', session('person_id'))): ?>
        <?= anchor('sales/manage', '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang('Sales.takings'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_takings_button']) ?>
    <?php endif; ?>
</div>

<?= view('sales/' . $template) ?>

<?= view('partial/footer') ?>
