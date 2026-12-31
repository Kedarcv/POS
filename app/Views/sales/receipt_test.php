<?= view('partial/print_receipt', [
    'print_after_sale' => false,
    'selected_printer' => 'receipt_printer',
]) ?>

<?= view('partial/receipt_body', [
    'config'           => $config,
    'transaction_time' => '2026-11-17 18:04',
    'sale_id_num'      => 123,
    'sale_id'          => 'R000123',
    'employee'         => 'Mary',
    'customer'         => 'Walk-in',
    'cart'             => [
        [
            'name'              => 'USB Cable 1m',
            'attribute_values'  => '',
            'quantity'          => 2,
            'price'             => 2.00,
            'total'             => 4.00,
            'discounted_total'  => 4.00,
            'discount'          => 0,
            'discount_type'     => FIXED,
            'print_option'      => PRINT_YES,
            'description'       => '',
            'serialnumber'      => '',
        ],
        [
            'name'              => 'LED Bulb 9W',
            'attribute_values'  => '',
            'quantity'          => 1,
            'price'             => 3.50,
            'total'             => 3.50,
            'discounted_total'  => 3.50,
            'discount'          => 0,
            'discount_type'     => FIXED,
            'print_option'      => PRINT_YES,
            'description'       => '',
            'serialnumber'      => '',
        ],
    ],
    'discount'         => 0.38,
    'subtotal'         => 7.50,
    'taxes'            => [
        ['tax_rate' => 15.5, 'sale_tax_amount' => 1.10, 'tax_group' => 'VAT'],
    ],
    'total'            => 8.22,
    'payments'         => [
        ['payment_type' => 'Cash', 'payment_amount' => 10.00],
    ],
    'amount_change'    => 1.78,
    'zimra'            => null,
    'compact'          => false,
]) ?>

<div class="print_hide" style="text-align: center; margin: 12px 0;">
    <button type="button" class="btn btn-primary btn-sm" onclick="printdoc()">Print Test Receipt</button>
</div>
<?php if (service('request')->getGet('print') !== null) { ?>
    <script>window.addEventListener('load', function () { window.print(); });
        window.addEventListener('afterprint', function () { window.close(); });</script>
<?php } ?>
