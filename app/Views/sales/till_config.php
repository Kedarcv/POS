<?php

use Config\OSPOS;

/**
 * Settings and texts for public/js/till.js.
 *
 * @var array $till
 */
$labels = [];

foreach (['exact_amount', 'amount_received', 'amount_due', 'change_to_give', 'still_to_pay', 'take_payment', 'giftcard_number',
    'ecocash_waiting', 'ecocash_send_prompt', 'ecocash_timeout', 'ecocash_failed', 'must_enter_reference_code',
    'print_none_open', 'print_ready', 'print_working', 'print_sent', 'print_hand_over', 'print_urgent', 'setup_layby', 'return', 'return_amount'] as $key) {
    $labels[$key] = lang('Sales.' . $key);
}
$format = new NumberFormatter(config(OSPOS::class)->settings['number_locale'], NumberFormatter::DECIMAL);
$till   = ($till ?? []) + [
    'decimalPoint' => $format->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
    'decimals'     => totals_decimals(),
    'money'        => to_currency(1234.5),
    'labels'       => $labels,
    'urls'         => [
        'sales'          => site_url('sales'),
        'complete'       => site_url('sales/complete'),
        'deletePayment'  => site_url('sales/deletePayment/'),
        'ecocash'        => site_url('sales/initiate_ecocash'),
        'ecocashStatus'  => site_url('sales/check_ecocash/'),
        'printQueue'     => site_url('sales/print_queue'),
        'printCollected' => site_url('sales/print_collected/'),
    ],
];
?>
<script>window.TILL = <?= json_encode($till, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= base_url('js/till.js') . '?v=' . filemtime(FCPATH . 'js/till.js') ?>"></script>
