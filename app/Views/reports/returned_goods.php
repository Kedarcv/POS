<?php
/**
 * Goods returned, on paper.
 *
 * @var string       $from
 * @var string       $to
 * @var string       $reason
 * @var array        $report
 * @var list<object> $suppliers
 * @var array        $config
 */
use App\Libraries\Returns;

$symbol  = esc($config['currency_symbol']);
$money   = static fn (float $amount): string => to_currency_no_money((string) round($amount, 4));
$reasons = ['' => lang('Reports.returns_all_reasons')];

foreach (Returns::REASONS as $code) {
    $reasons[$code] = Returns::reasonName($code);
}
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style', ['landscape' => true]) ?>
<?= view('reports/paper_tools') ?>

<form method="get" action="<?= site_url('reports/returned_goods') ?>" class="form-inline print_hide" style="margin-bottom:12px;">
    <input type="date" name="from" class="form-control input-sm" value="<?= $from ?>" aria-label="<?= lang('Reports.returns_from') ?>">
    <input type="date" name="to" class="form-control input-sm" value="<?= $to ?>" aria-label="<?= lang('Reports.returns_to') ?>">
    <?= form_dropdown('reason', $reasons, $reason, ['class' => 'form-control input-sm', 'aria-label' => lang('Reports.returns_reason')]) ?>
    <button class="btn btn-default btn-sm"><?= lang('Reports.eod_show') ?></button>
</form>

<div class="paper">
    <?= view('reports/paper_head', ['title' => lang('Reports.returned_goods'), 'lines' => [to_date(strtotime($from)) . ' - ' . to_date(strtotime($to)), $reason === '' ? '' : ($reasons[$reason] ?? '')]]) ?>

    <table class="lines">
        <thead>
            <tr>
                <th class="first"><?= lang('Reports.date') ?></th>
                <th><?= lang('Reports.returns_number') ?></th>
                <th><?= lang('Reports.returns_original') ?></th>
                <th><?= lang('Reports.eod_details') ?></th>
                <th><?= lang('Reports.returns_reason') ?></th>
                <th><?= lang('Reports.returns_went') ?></th>
                <th><?= lang('Reports.employee') ?></th>
                <th class="num"><?= lang('Reports.eod_qty') ?></th>
                <th class="num last"><?= lang('Reports.returns_refund') . ' ' . $symbol ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($report['lines'] as $line) { ?>
                <tr class="line">
                    <td><?= to_datetime(strtotime($line->sale_time)) ?></td>
                    <td><a href="<?= site_url('sales/receipt/' . (int) $line->sale_id) ?>">POS <?= (int) $line->sale_id ?></a></td>
                    <td><?= $line->return_of === null ? lang('Reports.returns_no_receipt') : 'POS ' . (int) $line->return_of ?></td>
                    <td><?= esc(trim($line->item_number . ' ' . $line->name)) ?></td>
                    <td><?= esc($line->reason . ((string) $line->return_note === '' ? '' : ': ' . $line->return_note)) ?></td>
                    <td><?= lang($line->damaged ? 'Sales.return_damaged' : 'Sales.return_to_shelf') ?></td>
                    <td><?= esc($line->employee) ?></td>
                    <td class="num"><?= to_quantity_decimals((string) $line->quantity) ?></td>
                    <td class="num"><?= $money($line->refund) ?></td>
                </tr>
            <?php } ?>
            <?php if ($report['lines'] === []) { ?><tr><td colspan="9"><?= lang('Reports.nothing_found') ?></td></tr><?php } ?>
        </tbody>
    </table>

    <div class="paper-totals">
        <div class="top">
            <div class="counts">
                <p><?= lang('Reports.returns_count') ?>: <?= $report['returns'] ?></p>
                <p><?= lang('Reports.returns_without') ?>: <?= $report['no_receipt'] ?></p>
                <p><?= lang('Reports.returns_items') ?>: <?= to_quantity_decimals((string) $report['quantity']) ?></p>
                <p><?= lang('Reports.returns_damaged') ?>: <?= to_quantity_decimals((string) $report['damaged']) ?></p>
            </div>
            <table>
                <?php foreach ($report['reasons'] as $name => $sums) { ?>
                    <tr><td class="num"><?= esc($name) . ' (' . to_quantity_decimals((string) $sums['quantity']) . ') ' . $symbol ?></td><td class="num"><?= $money($sums['refund']) ?></td></tr>
                <?php } ?>
                <tr><td class="num"><strong><?= lang('Reports.returns_total') . ' ' . $symbol ?></strong></td><td class="num"><strong><?= $money($report['refund']) ?></strong></td></tr>
                <tr><td class="num"><?= lang('Reports.returns_damaged_cost') . ' ' . $symbol ?></td><td class="num"><?= $money($report['damaged_cost']) ?></td></tr>
            </table>
        </div>
    </div>

    <?php if ($suppliers !== [] && $reason === '') { ?>
        <h2 style="font-size:14px;margin-top:24px;"><?= lang('Reports.returns_suppliers') ?></h2>
        <table class="lines">
            <thead>
                <tr>
                    <th class="first"><?= lang('Reports.date') ?></th>
                    <th><?= lang('Reports.returns_number') ?></th>
                    <th><?= lang('Reports.returns_supplier') ?></th>
                    <th><?= lang('Reports.eod_details') ?></th>
                    <th><?= lang('Reports.returns_reason') ?></th>
                    <th><?= lang('Reports.employee') ?></th>
                    <th class="num last"><?= lang('Reports.eod_qty') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($suppliers as $line) { ?>
                    <tr class="line">
                        <td><?= to_datetime(strtotime($line->receiving_time)) ?></td>
                        <td>RECV <?= (int) $line->receiving_id ?></td>
                        <td><?= esc($line->company_name) ?></td>
                        <td><?= esc(trim($line->item_number . ' ' . $line->name)) ?></td>
                        <td><?= esc($line->comment) ?></td>
                        <td><?= esc($line->employee) ?></td>
                        <td class="num"><?= to_quantity_decimals((string) $line->quantity) ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    <?php } ?>
</div>

<?= view('partial/footer') ?>
