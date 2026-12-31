<?php
/**
 * Profit and loss, on paper.
 *
 * @var string $from
 * @var string $to
 * @var array  $report
 * @var array  $config
 */
$symbol = esc($config['currency_symbol']);
$money  = static fn (float $amount): string => $amount <= -0.005 ? '(' . to_currency_no_money((string) abs($amount)) . ')' : to_currency_no_money((string) (abs($amount) < 0.005 ? 0 : $amount));
$row    = static function (string $label, float $amount, bool $bold = false) use ($money): void { ?>
    <tr class="line"><?= $bold ? '<th>' . esc($label) . '</th><th class="num">' . $money($amount) . '</th>' : '<td>' . esc($label) . '</td><td class="num">' . $money($amount) . '</td>' ?></tr>
<?php };
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style') ?>
<?= view('reports/paper_tools') ?>
<?= view('reports/period_form', ['page' => 'reports/profit_loss', 'from' => $from, 'to' => $to]) ?>
<div class="paper">
    <?= view('reports/paper_head', ['title' => 'Profit and loss', 'lines' => [to_date(strtotime($from)) . ' - ' . to_date(strtotime($to))]]) ?>
    <table class="lines">
        <thead><tr><th class="first"></th><th class="num last"><?= $symbol ?></th></tr></thead>
        <tbody>
            <tr class="section"><td colspan="2">Sales</td></tr>
            <?php $row("Sales, VAT included ({$report['count']} transactions)", $report['sales']) ?>
            <?php $row('Less returns', $report['returns']) ?>
            <?php $row('Less VAT', -$report['vat']) ?>
            <?php $row('Net sales', $report['net'], true) ?>
            <tr class="section"><td colspan="2">Cost of goods sold</td></tr>
            <?php $row('What the goods cost', -$report['cost']) ?>
            <?php if ($report['damaged'] !== 0.0) {
                $row('Returned goods that were damaged', -$report['damaged']);
            } ?>
            <?php $row('Gross profit', $report['gross'], true) ?>
            <tr class="section"><td colspan="2">Expenses</td></tr>
            <?php foreach ($report['expenses'] as $name => $amount) {
                $row((string) $name, -$amount);
            } ?>
            <?php if ($report['expenses'] === []) { ?><tr class="line"><td colspan="2">No expenses recorded in this period.</td></tr><?php } ?>
            <?php $row('Total expenses', -$report['spent'], true) ?>
        </tbody>
    </table>
    <div class="paper-totals"><div class="top">
        <strong><?= $report['profit'] < 0 ? 'Net loss' : 'Net profit' ?></strong><strong><?= $symbol . ' ' . $money($report['profit']) ?></strong>
    </div></div>
    <?php if ($report['no_cost'] > 0) { ?><p><?= $report['no_cost'] ?> sale lines have no cost price, so the profit shown is higher than the real one.</p><?php } ?>
    <p>Credit and layby sales count on the day of the sale, not when they are paid. Shop stock used by the print shop is under expenses.</p>
</div>
<?= view('partial/footer') ?>
