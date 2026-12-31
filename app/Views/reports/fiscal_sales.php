<?php
/**
 * Fiscal, non-fiscal or all sales, on paper.
 *
 * @var string $from
 * @var string $to
 * @var string $kind
 * @var array  $report
 * @var bool   $zimra_on
 * @var array  $config
 */
use App\Models\Reports\Fiscal_sales;

$symbol = esc($config['currency_symbol']);
$money  = static fn (float $amount): string => to_currency_no_money((string) round($amount, 4));
$titles = [Fiscal_sales::ALL => 'All sales, fiscal and non-fiscal', Fiscal_sales::FISCAL => 'Fiscal sales', Fiscal_sales::OTHER => 'Non-fiscal sales'];
$both   = $kind === Fiscal_sales::ALL;
$items  = static fn (object $sale): string => implode(', ', array_unique(array_filter([$kind === Fiscal_sales::OTHER ? null : $sale->fiscal_items, $kind === Fiscal_sales::FISCAL ? null : $sale->other_items])));
$columns = 6 + ($report['branches'] ? 1 : 0) + ($both ? 2 : 0) - ($kind === Fiscal_sales::OTHER ? 1 : 0);
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style', ['landscape' => true]) ?>
<?= view('reports/paper_tools') ?>

<form method="get" action="<?= site_url('reports/fiscal_sales') ?>" class="form-inline print_hide" style="margin-bottom:12px;">
    <?= form_dropdown('kind', $titles, $kind, ['class' => 'form-control input-sm', 'aria-label' => 'Which sales']) ?>
    <input type="date" name="from" class="form-control input-sm" value="<?= $from ?>" aria-label="<?= lang('Reports.returns_from') ?>">
    <input type="date" name="to" class="form-control input-sm" value="<?= $to ?>" aria-label="<?= lang('Reports.returns_to') ?>">
    <button class="btn btn-default btn-sm"><?= lang('Reports.eod_show') ?></button>
</form>
<?php if (! $zimra_on) { ?>
    <div class="alert alert-warning print_hide">ZIMRA fiscal receipts are not switched on, so new sales get no ZIMRA receipt number yet.</div>
<?php } ?>

<div class="paper">
    <?= view('reports/paper_head', ['title' => $titles[$kind], 'lines' => [to_date(strtotime($from)) . ' - ' . to_date(strtotime($to))]]) ?>
    <table class="lines">
        <thead><tr>
            <th class="first"><?= lang('Reports.date') ?></th>
            <?php if ($report['branches']) { ?><th>Branch</th><?php } ?>
            <th>Sale</th><th><?= lang('Reports.employee') ?></th><th>Items</th>
            <?php if ($kind !== Fiscal_sales::OTHER) { ?><th>ZIMRA receipt</th><?php } ?>
            <?php if ($both) { ?><th class="num">Fiscal <?= $symbol ?></th><th class="num">Non-fiscal <?= $symbol ?></th><?php } ?>
            <th class="num last"><?= lang('Reports.total') . ' ' . $symbol ?></th>
        </tr></thead>
        <tbody>
            <?php foreach ($report['sales'] as $sale) { ?>
                <tr class="line">
                    <td><?= to_datetime(strtotime($sale->sale_time)) ?></td>
                    <?php if ($report['branches']) { ?><td><?= esc($sale->branch) ?></td><?php } ?>
                    <td>POS <?= (int) $sale->sale_id ?></td>
                    <td><?= esc($sale->cashier) ?></td>
                    <td><?= esc(mb_strimwidth($items($sale), 0, 90, '...')) ?></td>
                    <?php if ($kind !== Fiscal_sales::OTHER) { ?>
                        <td><?= ! $sale->has_lines ? 'Not needed' : ($sale->zimra_no === null ? 'None' : 'No. ' . esc($sale->zimra_no) . ($sale->zimra_status === 'ISSUED' ? ' (being sent)' : '')) ?></td>
                    <?php } ?>
                    <?php if ($both) { ?><td class="num"><?= $money($sale->fiscal) ?></td><td class="num"><?= $money($sale->other) ?></td><?php } ?>
                    <td class="num"><?= $money($both ? $sale->total : ($kind === Fiscal_sales::FISCAL ? $sale->fiscal : $sale->other)) ?></td>
                </tr>
            <?php } ?>
            <?php if ($report['sales'] === []) { ?><tr><td colspan="<?= $columns ?>"><?= lang('Reports.nothing_found') ?></td></tr><?php } ?>
        </tbody>
    </table>
    <?php if ($report['count'] > count($report['sales'])) { ?><p>Only the first <?= count($report['sales']) ?> sales are listed. The totals cover all <?= $report['count'] ?>. Choose fewer days to see every sale.</p><?php } ?>

    <div class="paper-totals"><div class="top">
        <div class="counts"><p>Sales: <?= $report['count'] ?></p></div>
        <table>
            <?php if ($kind !== Fiscal_sales::OTHER) { ?>
                <tr><td class="num">Fiscal, with a ZIMRA receipt <?= $symbol ?></td><td class="num"><?= $money($report['receipted']) ?></td></tr>
                <tr><td class="num">Fiscal, no ZIMRA receipt <?= $symbol ?></td><td class="num"><?= $money($report['missing']) ?></td></tr>
            <?php } ?>
            <?php if ($kind !== Fiscal_sales::FISCAL) { ?><tr><td class="num">Non-fiscal <?= $symbol ?></td><td class="num"><?= $money($report['other']) ?></td></tr><?php } ?>
            <tr><td class="num"><strong><?= lang('Reports.total') . ' ' . $symbol ?></strong></td><td class="num"><strong><?= $money($both ? $report['total'] : ($kind === Fiscal_sales::FISCAL ? $report['fiscal'] : $report['other'])) ?></strong></td></tr>
        </table>
    </div></div>
</div>
<?= view('partial/footer') ?>
