<?php
/**
 * @var string             $role
 * @var string             $from
 * @var string             $to
 * @var int|null           $branch_id
 * @var list<object>       $branches
 * @var array<int, object> $totals
 * @var list<object>       $days
 * @var list<object>       $payments
 * @var list<object>       $items
 */
$shown = array_values(array_filter($branches, static fn (object $b): bool => $branch_id === null || (int) $b->id === $branch_id));
$sum   = array_fill_keys(['sales', 'returns', 'total', 'tax', 'cost', 'profit', 'expenses'], 0.0);
$table = [];

foreach ($days as $row) {
    $table[$row->day][(int) $row->branch_id] = (float) $row->total;
}
$cell = static fn (float|int|string|null $amount): string => '<td class="num">' . to_currency((string) ($amount ?? 0)) . '</td>';
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<?php if ($role !== 'hq') { ?>
    <div class="alert alert-info">Combined figures are only kept at head office.</div>
<?php } else { ?>
<?= view('reports/paper_style', ['landscape' => true]) ?>
<form method="get" class="form-inline paper-tools print_hide">
    <?= view('branches/filter') ?>
    <button class="btn btn-default btn-sm">Show</button>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</form>

<div class="paper">
<?= view('reports/paper_head', ['title' => $title, 'lines' => [lang('Reports.for_period', [to_date(strtotime($from)) . ($from === $to ? '' : ' - ' . to_date(strtotime($to)))]), $branch_id === null ? '' : (string) (array_column($branches, 'name', 'id')[$branch_id] ?? '')]]) ?>

    <h2>Totals</h2>
    <table class="lines">
        <thead><tr><th class="first">Branch</th><th class="num">Sales</th><th class="num">Returns</th><th class="num">Taken</th><th class="num">Tax</th><th class="num">Cost</th><th class="num">Gross profit</th><th class="num">Expenses</th><th class="last">Data up to</th></tr></thead>
        <tbody>
        <?php foreach ($shown as $b) {
            $row = $totals[(int) $b->id] ?? null;

            foreach (array_keys($sum) as $field) {
                $sum[$field] += (float) ($row->{$field} ?? 0);
            } ?>
            <tr class="line">
                <td><a href="<?= base_url('branches/view/' . $b->id) ?>"><?= esc($b->name) ?></a></td>
                <td class="num"><?= (int) ($row->sales ?? 0) ?></td><td class="num"><?= (int) ($row->returns ?? 0) ?></td>
                <?= $cell($row->total ?? 0) . $cell($row->tax ?? 0) . $cell($row->cost ?? 0) . $cell($row->profit ?? 0) . $cell($row->expenses ?? 0) ?>
                <td><?= view('branches/last_seen', ['branch' => $b]) ?></td>
            </tr>
        <?php } ?>
        </tbody>
        <?php if (count($shown) > 1) { ?>
        <tfoot><tr><th>All branches</th><th class="num"><?= (int) $sum['sales'] ?></th><th class="num"><?= (int) $sum['returns'] ?></th>
            <?php foreach (['total', 'tax', 'cost', 'profit', 'expenses'] as $field) { ?><th class="num"><?= to_currency((string) $sum[$field]) ?></th><?php } ?><th></th></tr></tfoot>
        <?php } ?>
    </table>

                <h2>How customers paid</h2>
            <table class="lines"><tbody>
                <?php foreach ($payments as $p) { ?><tr class="line"><td><?= esc($p->payment_type) ?></td><td class="num text-muted"><?= (int) $p->sales ?> sales</td><?= $cell($p->total) ?></tr><?php } ?>
                <?php if ($payments === []) { ?><tr class="line"><td class="text-muted">No payments in this period.</td></tr><?php } ?>
            </tbody></table>
                <h2>Best sellers</h2>
            <table class="lines">
                <thead><tr><th class="first">Item</th><th class="num">Sold</th><th class="num">Taken</th><th class="num last">Branches</th></tr></thead>
                <tbody>
                <?php foreach ($items as $i) { ?>
                    <tr class="line"><td><?= esc($i->item_name) ?> <span class="text-muted"><?= esc((string) $i->item_number) ?></span></td><td class="num"><?= to_exact_quantity($i->quantity) ?></td><?= $cell($i->total) ?><td class="num"><?= (int) $i->branches ?></td></tr>
                <?php } ?>
                <?php if ($items === []) { ?><tr class="line"><td colspan="4" class="text-muted">Nothing sold in this period.</td></tr><?php } ?>
                </tbody>
            </table>

<?php if ($table !== []) { ?>
    <h2>Taken per day</h2>
    <table class="lines">
        <thead><tr><th class="first">Day</th><?php foreach ($shown as $b) { ?><th class="num"><?= esc($b->name) ?></th><?php } ?><th class="num last">Total</th></tr></thead>
        <tbody>
        <?php foreach ($table as $day => $amounts) { ?>
            <tr class="line"><td><?= esc(to_date(strtotime($day))) ?></td><?php foreach ($shown as $b) {
                echo $cell($amounts[(int) $b->id] ?? 0);
            } ?><th class="num"><?= to_currency((string) array_sum($amounts)) ?></th></tr>
        <?php } ?>
        </tbody>
    </table>
<?php } ?>
</div>
<?php } ?>
<?= view('partial/footer') ?>
