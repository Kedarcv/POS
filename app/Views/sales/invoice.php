<?php
/**
 * A4 invoice of a sale. No tax lines: a sale sent to ZIMRA carries its own fiscal block below.
 *
 * @var string $sale_id_num
 * @var bool $print_after_sale
 * @var string $customer_info
 * @var string $company_info
 * @var string $invoice_number
 * @var string $transaction_date
 * @var string $transaction_time
 * @var float $total
 * @var bool $include_hsn
 * @var string $discount
 * @var array $cart
 * @var float $subtotal
 * @var array $taxes
 * @var array $payments
 * @var float $amount_change
 * @var string $barcode
 * @var string $sale_id
 * @var array $config
 * @var array|null $zimra
 * @var string|null $employee
 */

$displayInvoiceNo = !empty($invoice_number) ? $invoice_number : ($sale_id ?? ('POS ' . $sale_id_num));
?>

<?= view('partial/header') ?>

<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . $error_message . '</div>';
    exit;
}
?>

<?php if (!empty($customer_email)): ?>
    <script type="text/javascript">
        $(document).ready(function() {
            var send_email = function() {
                $.get('<?= site_url() . "sales/sendPdf/$sale_id_num" ?>',
                    function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        });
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

<?= view('partial/print_receipt', ['print_after_sale' => $print_after_sale, 'selected_printer' => 'invoice_printer']) ?>

<?= view('partial/document_style') ?>
<style>
    .inv-table {
        width: 100%;
        border-collapse: collapse;
        margin-top: 15px;
    }

    .inv-table th {
        background: #f6f8fa;
        color: #24292e;
        border: 1px solid #d1d5da;
        padding: 8px 10px;
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .inv-table td {
        border: 1px solid #e1e4e8;
        padding: 7px 10px;
        font-size: 13px;
    }

    .inv-total-line {
        text-align: right;
        font-weight: 600;
        background: #fafbfc;
    }

    .inv-total-val {
        text-align: right;
        font-weight: 600;
    }
</style>

<div class="print_hide" id="control_buttons" style="max-width: 820px; margin: 15px auto 5px; text-align: right;">
    <a href="javascript:window.print();" class="btn btn-primary btn-sm" id="show_print_button">
        <span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?> (A4)
    </a>
    <a href="<?= site_url("sales/receipt/$sale_id_num") ?>" class="btn btn-default btn-sm" id="show_thermal_button">
        <span class="glyphicon glyphicon-tag"></span> Till receipt
    </a>
    <a href="<?= site_url("sales/voucher/$sale_id_num") ?>" class="btn btn-default btn-sm"><span class="glyphicon glyphicon-file"></span> Receipt voucher</a>
    <?php if (isset($customer_email) && !empty($customer_email)): ?>
        <a href="javascript:void(0);" class="btn btn-info btn-sm" id="show_email_button">
            <span class="glyphicon glyphicon-envelope"></span> <?= lang('Sales.send_invoice') ?>
        </a>
    <?php endif; ?>
    <?= anchor("sales", '<span class="glyphicon glyphicon-shopping-cart"></span> ' . lang('Sales.register'), ['class' => 'btn btn-default btn-sm', 'id' => 'show_sales_button']) ?>
    <?= anchor("sales/manage", '<span class="glyphicon glyphicon-list-alt"></span> ' . lang('Sales.takings'), ['class' => 'btn btn-default btn-sm', 'id' => 'show_takings_button']) ?>
</div>

<div class="doc" id="page-wrap">
    <?= view('partial/document_head', ['title' => lang('Sales.invoice'), 'facts' => [
        'Number'  => (string) $displayInvoiceNo,
        'Date'    => (string) ($transaction_time ?: $transaction_date),
        'Cashier' => (string) ($employee ?? ''),
        'Total'   => to_currency($total),
    ]]) ?>
    <div style="padding: 14px 0 2px;">
        <strong>Billed to</strong><br>
        <?= nl2br(esc(empty($customer) ? 'Cash customer' : trim($customer . "\n" . trim(($customer_address ?? '') . "\n" . ($customer_location ?? ''))))) ?>
    </div>

    <table class="inv-table">
        <thead>
            <tr>
                <th style="width: 8%; text-align: center;">#</th>
                <th style="width: 44%; text-align: left;"><?= lang('Sales.item_name') ?></th>
                <th style="width: 12%; text-align: center;"><?= lang('Sales.quantity') ?></th>
                <th style="width: 16%; text-align: right;"><?= lang('Sales.price') ?></th>
                <?php if ($discount > 0): ?>
                    <th style="width: 10%; text-align: right;"><?= lang('Sales.discount') ?></th>
                <?php endif; ?>
                <th style="width: 20%; text-align: right;"><?= lang('Sales.total') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php
            $itemCount = 0;
            $grossQty = 0;
            $totalCols = ($discount > 0) ? 6 : 5;
            foreach ($cart as $line => $item) {
                if ($item['print_option'] == PRINT_YES) {
                    $itemCount++;
                    $grossQty += (float)$item['quantity'];
                    $itemTotal = $item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')];
            ?>
                    <tr>
                        <td style="text-align: center; color: #718096;"><?= $itemCount ?></td>
                        <td>
                            <strong><?= esc(ucfirst($item['name'] . ($item['attribute_values'] ? ' ' . $item['attribute_values'] : ''))) ?></strong>
                            <?php if (!empty($item['description'])): ?>
                                <div style="font-size: 11px; color: #718096; margin-top: 2px;"><?= esc($item['description']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($item['serialnumber'])): ?>
                                <div style="font-size: 11px; color: #4a5568;">Serial: <?= esc($item['serialnumber']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align: center;"><?= to_quantity_decimals($item['quantity']) ?></td>
                        <td style="text-align: right;"><?= to_currency($item['price']) ?></td>
                        <?php if ($discount > 0): ?>
                            <td style="text-align: right; color: #c53030;">
                                <?= ($item['discount_type'] == FIXED) ? to_currency($item['discount']) : to_decimals($item['discount']) . '%' ?>
                            </td>
                        <?php endif; ?>
                        <td style="text-align: right; font-weight: 600;"><?= to_currency($itemTotal) ?></td>
                    </tr>
            <?php
                }
            }
            ?>

            <tr>
                <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line">Gross Items (Total Qty):</td>
                <td colspan="2" class="inv-total-val"><?= to_quantity_decimals($grossQty) ?></td>
            </tr>

            <?php if ($config['receipt_show_total_discount'] && $discount > 0): ?>
                <tr>
                    <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line"><?= lang('Sales.sub_total') ?>:</td>
                    <td colspan="2" class="inv-total-val"><?= to_currency($prediscount_subtotal) ?></td>
                </tr>
                <tr>
                    <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line" style="color: #c53030;"><?= lang('Sales.customer_discount') ?>:</td>
                    <td colspan="2" class="inv-total-val" style="color: #c53030;"><?= to_currency(abs($discount) * -1) ?></td>
                </tr>
            <?php endif; ?>

            <tr style="font-size: 15px;">
                <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line" style="font-weight: 800; background: #edf2f7; color: #1a202c;"><?= lang('Sales.total') ?>:</td>
                <td colspan="2" class="inv-total-val" style="font-weight: 800; background: #edf2f7; color: #1a202c; font-size: 16px;"><?= to_currency($total) ?></td>
            </tr>

            <?php
            $onlySaleCheck = false;
            foreach ($payments as $payment_id => $payment):
                $onlySaleCheck |= ($payment['payment_type'] == lang('Sales.check'));
                $splitpayment = explode(':', $payment['payment_type']);
            ?>
                <tr>
                    <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line"><?= esc($splitpayment[0]) ?> Paid:</td>
                    <td colspan="2" class="inv-total-val" style="color: #276749;"><?= to_currency(abs((float)$payment['payment_amount'])) ?></td>
                </tr>
            <?php endforeach; ?>

            <tr>
                <td colspan="<?= $totalCols - 2 ?>" class="inv-total-line" style="font-weight: 700;">
                    <?= lang($amount_change >= 0 ? ($onlySaleCheck ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?>:
                </td>
                <td colspan="2" class="inv-total-val" style="font-weight: 700; color: #2d3748;">
                    <?= to_currency(abs((float)$amount_change)) ?>
                </td>
            </tr>
        </tbody>
    </table>

    <?php if (! empty($comments)) { ?><p style="margin-top: 14px;"><strong>Notes:</strong> <?= esc($comments) ?></p><?php } ?>
    <?php if (! empty($zimra['success'])) { ?><div style="max-width: 420px; margin: 20px 0 0 auto;"><?= view('partial/zimra_receipt_block', ['zimra' => $zimra]) ?></div><?php } ?>
</div>

<?= view('partial/footer') ?>
