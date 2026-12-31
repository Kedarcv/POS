<?php
/**
 * Opening and closing stock with the sales of the period, on paper.
 *
 * @var string             $from
 * @var string             $to
 * @var bool               $per_item
 * @var int                $location
 * @var array<int, string> $locations
 * @var array              $report
 * @var array              $trade     profit and loss of the same period
 * @var array              $config
 */
$symbol  = esc($config['currency_symbol']);
$money   = static fn (float $amount): string => to_currency_no_money((string) round($amount, 2));
$columns = ['opening' => 'Opening', 'received' => 'Received', 'sold' => 'Sold', 'printing' => 'Used for printing', 'adjusted' => 'Corrected', 'closing' => 'Closing'];
$late    = $report['since'] !== null && $from <= substr($report['since'], 0, 10);
$more    = form_dropdown('location', ['0' => 'All locations'] + $locations, (string) $location, ['class' => 'form-control input-sm', 'aria-label' => 'Location'])
    . ' <label class="checkbox-inline"><input type="checkbox" name="items" value="1"' . ($per_item ? ' checked' : '') . '> Every item</label>';
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style', ['landscape' => true]) ?>
<?= view('reports/paper_tools') ?>
<?= view('reports/period_form', ['page' => 'reports/stock_account', 'from' => $from, 'to' => $to, 'more' => $more]) ?>
<div class="paper">
    <?= view('reports/paper_head', ['title' => 'Opening and closing stock', 'lines' => [to_date(strtotime($from)) . ' - ' . to_date(strtotime($to)), $locations[$location] ?? '']]) ?>
    <table class="lines">
        <thead><tr><th class="first"><?= $per_item ? 'Item' : 'Category' ?></th><?php foreach ($columns as $key => $label) { ?><?php if ($per_item) { ?><th class="num"><?= $label ?> qty</th><?php } ?><th class="num<?= $key === 'closing' ? ' last' : '' ?>"><?= $label . ' ' . $symbol ?></th><?php } ?></tr></thead>
        <tbody>
        <?php $category = null; ?>
        <?php foreach ($report['rows'] as $line) { ?>
            <?php if ($per_item && $line['category'] !== $category) {
                $category = $line['category']; ?><tr class="section"><td colspan="13"><?= esc($category) ?></td></tr><?php } ?>
            <tr class="line">
                <td><?= esc($per_item ? $line['name'] : $line['category']) ?></td>
                <?php foreach (array_keys($columns) as $key) { ?><?php if ($per_item) { ?><td class="num"><?= (float) round($line[$key . '_qty'], 3) ?></td><?php } ?><td class="num"><?= $money($line[$key]) ?></td><?php } ?>
            </tr>
        <?php } ?>
        <?php if ($report['rows'] === []) { ?><tr><td colspan="13"><?= lang('Reports.nothing_found') ?></td></tr><?php } ?>
        </tbody>
        <tfoot><tr class="line"><th><?= lang('Reports.total') ?></th><?php foreach (array_keys($columns) as $key) { ?><?php if ($per_item) { ?><th class="num"><?= (float) round($report['totals'][$key . '_qty'], 3) ?></th><?php } ?><th class="num"><?= $money($report['totals'][$key]) ?></th><?php } ?></tr></tfoot>
    </table>
    <div class="paper-totals"><div class="top">
        <table>
            <tr><td>Opening stock <?= $symbol ?></td><td class="num"><?= $money($report['totals']['opening']) ?></td></tr>
            <tr><td>Closing stock <?= $symbol ?></td><td class="num"><?= $money($report['totals']['closing']) ?></td></tr>
        </table>
        <table>
            <tr><td class="num">Sales less returns, VAT included <?= $symbol ?></td><td class="num"><?= $money($trade['sales'] + $trade['returns']) ?></td></tr>
            <tr><td class="num">VAT <?= $symbol ?></td><td class="num"><?= $money($trade['vat']) ?></td></tr>
            <tr><td class="num"><strong>Net sales <?= $symbol ?></strong></td><td class="num"><strong><?= $money($trade['net']) ?></strong></td></tr>
        </table>
    </div></div>
    <p>Stock is valued at what each item costs today.<?= $location > 0 ? ' Sales are for all locations.' : '' ?><?= $trade['branches'] ? ' Sales include every branch; stock is this shop only.' : '' ?></p>
    <?php if ($late) { ?><p>Stock records here start on <?= to_date(strtotime($report['since'])) ?>, so there is no opening stock before that day. Stock loaded that day is under Received.</p><?php } ?>
    <?php if ($report['no_cost'] > 0) { ?><p><?= $report['no_cost'] ?> items in stock have no cost price and count as zero.</p><?php } ?>
</div>
<?= view('partial/footer') ?>
