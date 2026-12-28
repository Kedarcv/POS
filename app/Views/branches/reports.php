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
$cell = static fn (float|int|string|null $amount): string => '<td class="text-right">' . to_currency((string) ($amount ?? 0)) . '</td>';
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<?php if ($role !== 'hq') { ?>
    <div class="alert alert-info">Combined figures are only kept at head office.</div>
<?php } else { ?>
<form method="get" class="form-inline" style="margin-bottom:14px;">
    <?= view('branches/filter') ?>
    <button class="btn btn-primary btn-sm">Show</button>
</form>

<div class="panel panel-default table-responsive">
    <div class="panel-heading">Totals</div>
    <table class="table" style="margin:0;">
        <thead><tr><th>Branch</th><th class="text-right">Sales</th><th class="text-right">Returns</th><th class="text-right">Taken</th><th class="text-right">Tax</th><th class="text-right">Cost</th><th class="text-right">Gross profit</th><th class="text-right">Expenses</th><th>Data up to</th></tr></thead>
        <tbody>
        <?php foreach ($shown as $b) {
            $row = $totals[(int) $b->id] ?? null;

            foreach (array_keys($sum) as $field) {
                $sum[$field] += (float) ($row->{$field} ?? 0);
            } ?>
            <tr>
                <td><a href="<?= base_url('branches/view/' . $b->id) ?>"><?= esc($b->name) ?></a></td>
                <td class="text-right"><?= (int) ($row->sales ?? 0) ?></td><td class="text-right"><?= (int) ($row->returns ?? 0) ?></td>
                <?= $cell($row->total ?? 0) . $cell($row->tax ?? 0) . $cell($row->cost ?? 0) . $cell($row->profit ?? 0) . $cell($row->expenses ?? 0) ?>
                <td><?= view('branches/last_seen', ['branch' => $b]) ?></td>
            </tr>
        <?php } ?>
        </tbody>
        <?php if (count($shown) > 1) { ?>
        <tfoot><tr><th>All branches</th><th class="text-right"><?= (int) $sum['sales'] ?></th><th class="text-right"><?= (int) $sum['returns'] ?></th>
            <?php foreach (['total', 'tax', 'cost', 'profit', 'expenses'] as $field) { ?><th class="text-right"><?= to_currency((string) $sum[$field]) ?></th><?php } ?><th></th></tr></tfoot>
        <?php } ?>
    </table>
</div>

<div class="row">
    <div class="col-md-4">
        <div class="panel panel-default">
            <div class="panel-heading">How customers paid</div>
            <table class="table table-condensed" style="margin:0;"><tbody>
                <?php foreach ($payments as $p) { ?><tr><td><?= esc($p->payment_type) ?></td><td class="text-right text-muted"><?= (int) $p->sales ?> sales</td><?= $cell($p->total) ?></tr><?php } ?>
                <?php if ($payments === []) { ?><tr><td class="text-muted">No payments in this period.</td></tr><?php } ?>
            </tbody></table>
        </div>
    </div>
    <div class="col-md-8">
        <div class="panel panel-default">
            <div class="panel-heading">Best sellers</div>
            <table class="table table-condensed" style="margin:0;">
                <thead><tr><th>Item</th><th class="text-right">Sold</th><th class="text-right">Taken</th><th class="text-right">Branches</th></tr></thead>
                <tbody>
                <?php foreach ($items as $i) { ?>
                    <tr><td><?= esc($i->item_name) ?> <span class="text-muted"><?= esc((string) $i->item_number) ?></span></td><td class="text-right"><?= to_exact_quantity($i->quantity) ?></td><?= $cell($i->total) ?><td class="text-right"><?= (int) $i->branches ?></td></tr>
                <?php } ?>
                <?php if ($items === []) { ?><tr><td colspan="4" class="text-muted">Nothing sold in this period.</td></tr><?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($table !== []) { ?>
<div class="panel panel-default table-responsive">
    <div class="panel-heading">Taken per day</div>
    <table class="table table-condensed" style="margin:0;">
        <thead><tr><th>Day</th><?php foreach ($shown as $b) { ?><th class="text-right"><?= esc($b->name) ?></th><?php } ?><th class="text-right">Total</th></tr></thead>
        <tbody>
        <?php foreach ($table as $day => $amounts) { ?>
            <tr><td><?= esc(to_date(strtotime($day))) ?></td><?php foreach ($shown as $b) {
                echo $cell($amounts[(int) $b->id] ?? 0);
            } ?><th class="text-right"><?= to_currency((string) array_sum($amounts)) ?></th></tr>
        <?php } ?>
        </tbody>
    </table>
</div>
<?php } ?>
<?php } ?>
<?= view('partial/footer') ?>
