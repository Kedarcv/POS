<?php
/**
 * One day's sales on A4 paper, in the layout the shop files every evening.
 *
 * @var string       $date
 * @var int          $employee_id
 * @var list<object> $employees
 * @var array        $report
 * @var array        $config
 */
$summary = $report['summary'];
$symbol  = esc($config['currency_symbol']);
$money   = static fn (float $amount): string => to_currency_no_money(abs($amount) < 0.00005 ? '0' : (string) round($amount, 4));
$number  = static fn (float $quantity): string => number_format($quantity, max(2, quantity_decimals()));
$cashier = '';

foreach ($employees as $person) {
    if ((int) $person->person_id === $employee_id) {
        $cashier = $person->first_name . ' ' . $person->last_name;
    }
}

$totals = [
    [lang('Reports.eod_sales'), $summary['sales'], true],
    [lang('Reports.eod_returns'), $summary['returns'], true],
    [lang('Reports.eod_discounts'), $summary['discounts'], true],
    [lang('Reports.eod_tax'), $summary['tax_added'], true],
    [lang('Reports.eod_tax_included'), $summary['tax_included'], false],
    [lang('Reports.eod_rounding'), $summary['rounding'], false],
    [lang('Reports.eod_total'), $summary['total'], true],
    [lang('Reports.eod_owed'), $summary['owed'], false],
    [lang('Reports.eod_paid'), $summary['paid'], true],
];
?>

<?= view('partial/header') ?>

<?= view('reports/paper_style') ?>

<form method="get" action="<?= site_url('reports/end_of_day') ?>" class="form-inline print_hide" style="max-width:800px;margin:0 auto 12px;">
    <label for="eod_date"><?= lang('Reports.date') ?></label>
    <input type="date" id="eod_date" name="date" class="form-control input-sm" value="<?= $date ?>" max="<?= date('Y-m-d') ?>">
    <select name="employee_id" class="form-control input-sm" aria-label="<?= lang('Reports.employee') ?>">
        <option value="0"><?= lang('Reports.eod_all_cashiers') ?></option>
        <?php foreach ($employees as $person) { ?>
            <option value="<?= (int) $person->person_id ?>" <?= (int) $person->person_id === $employee_id ? 'selected' : '' ?>><?= esc($person->first_name . ' ' . $person->last_name) ?></option>
        <?php } ?>
    </select>
    <button class="btn btn-default btn-sm"><?= lang('Reports.eod_show') ?></button>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</form>

<div class="paper">
    <?= view('reports/paper_head', ['title' => lang('Reports.eod_title'), 'lines' => [
        lang('Reports.eod_for', [date('l', strtotime($date)) . ' ' . to_date(strtotime($date))]),
        $cashier,
    ]]) ?>

    <table class="lines">
        <thead>
            <tr>
                <th class="first" style="width:20%;"><?= lang('Reports.eod_part_no') ?></th>
                <th><?= lang('Reports.eod_details') ?></th>
                <th class="num"><?= lang('Reports.eod_qty') ?></th>
                <th class="num"><?= lang('Reports.eod_amount') . ' ' . $symbol ?></th>
                <th class="num"><?= lang('Reports.eod_discount') . ' ' . $symbol ?></th>
                <th class="num last"><?= lang('Reports.eod_total') . ' ' . $symbol ?></th>
            </tr>
        </thead>
        <tbody><tr class="section"><td colspan="6"><?= lang('Reports.eod_sales') ?></td></tr></tbody>
        <?php if ($report['sales'] === []) { ?>
            <tbody><tr><td colspan="6"><?= lang('Reports.eod_none') ?></td></tr></tbody>
        <?php } ?>
        <?php foreach ($report['sales'] as $sale) { ?>
            <tbody class="group">
                <tr class="sale"><td colspan="6"><?= (int) $sale['sale_id'] . ' ' . to_date(strtotime($sale['sale_time'])) . ' ' . date('H:i', strtotime($sale['sale_time'])) . '&nbsp; ' . esc(mb_strtoupper((string) $sale['cashier'])) ?></td></tr>
                <?php foreach ($sale['lines'] as $line) { ?>
                    <tr class="line">
                        <td><?= esc($line['item_number'] !== '' ? $line['item_number'] : '-') ?></td>
                        <td><?= esc($line['name']) ?></td>
                        <td class="num"><?= $number($line['quantity']) ?></td>
                        <td class="num"><?= $money($line['price']) ?></td>
                        <td class="num"><?= $money($line['discount']) ?></td>
                        <td class="num"><?= $money($line['total']) ?></td>
                    </tr>
                <?php } ?>
                <?php if (abs($sale['tax_added']) > 0) { ?>
                    <tr class="line"><td></td><td colspan="4"><?= lang('Reports.eod_tax') ?></td><td class="num"><?= $money($sale['tax_added']) ?></td></tr>
                <?php } ?>
                <tr class="paid">
                    <td colspan="5">
                        <?php if ($sale['payments'] === []) { ?>
                            <?= lang('Reports.eod_no_payment') ?>
                        <?php } ?>
                        <?php foreach ($sale['payments'] as $type => $amount) { ?>
                            <?= esc((string) $type) . ' ' . to_currency((string) $amount) ?>&nbsp;
                        <?php } ?>
                    </td>
                    <td class="num"><?= $money($sale['total']) ?></td>
                </tr>
            </tbody>
        <?php } ?>
    </table>

    <div class="paper-totals">
        <div class="top">
            <div class="counts">
                <p><?= lang('Reports.eod_invoices') ?>: <?= $summary['invoices'] ?></p>
                <p><?= lang('Reports.eod_average_invoice') ?>: <?= to_currency((string) $summary['average_invoice']) ?></p>
                <p style="margin-top:12px;"><?= lang('Reports.eod_items') ?>: <?= to_quantity_decimals((string) $summary['items']) ?></p>
                <p><?= lang('Reports.eod_average_item') ?>: <?= to_currency((string) $summary['average_item']) ?></p>
            </div>
            <table>
                <?php foreach ($totals as [$label, $amount, $always]) {
                    if ($always || abs($amount) >= 0.005) { ?>
                    <tr><td class="num"><?= $label . ' ' . $symbol ?></td><td class="num"><?= $money($amount) ?></td></tr>
                <?php }
                    } ?>
            </table>
        </div>
        <?php if ($report['payments'] !== []) { ?>
            <div class="by-type">
                <table>
                    <?php foreach ($report['payments'] as $type => $payment) { ?>
                        <tr><td><?= $payment['count'] . ' ' . esc((string) $type) ?></td><td class="num"><?= to_currency((string) $payment['amount']) ?></td></tr>
                    <?php } ?>
                </table>
            </div>
        <?php } ?>
        <?php if ($report['accounts'] !== []) { ?>
            <div class="by-type">
                <p><strong>Paid on tabs and laybys, on top of the sales above</strong></p>
                <table>
                    <?php foreach ($report['accounts'] as $method => $payment) { ?>
                        <tr><td><?= $payment['count'] . ' ' . esc(ucfirst(str_replace('_', ' ', (string) $method))) ?></td><td class="num"><?= to_currency((string) $payment['amount']) ?></td></tr>
                    <?php } ?>
                </table>
            </div>
        <?php } ?>
    </div>
</div>

<?= view('partial/footer') ?>
