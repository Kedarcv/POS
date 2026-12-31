<?php
/**
 * @var string                                                                                                                         $role
 * @var string                                                                                                                         $term
 * @var bool                                                                                                                           $low
 * @var list<object>                                                                                                                   $branches
 * @var list<array{name:string,number:string,category:string,total:float,low:bool,branches:array<int,array{quantity:float,low:bool}>}> $products
 */
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<?php if ($role !== 'hq') { ?>
    <div class="alert alert-info">Combined stock is only kept at head office.</div>
<?php } else { ?>
<?= view('reports/paper_style', ['landscape' => count($branches) > 4]) ?>
<form method="get" class="form-inline paper-tools print_hide">
    <input type="search" name="q" class="form-control input-sm" style="width:280px;" placeholder="Item, barcode or category" aria-label="Search" value="<?= esc($term, 'attr') ?>">
    <label class="checkbox-inline"><input type="checkbox" name="low" value="1" <?= $low ? 'checked' : '' ?>> Only where stock is low</label>
    <button class="btn btn-default btn-sm">Show</button>
    <a class="btn btn-default btn-sm" href="<?= base_url('branches/transfers/new') ?>"><span class="glyphicon glyphicon-transfer"></span> Send stock</a>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</form>

<div class="paper">
<?= view('reports/paper_head', ['title' => $title, 'lines' => [lang('Reports.as_at', [to_datetime(time())]), $low ? 'Only where stock is low' : '', $term === '' ? '' : 'Search: ' . $term]]) ?>
    <table class="lines">
        <thead><tr><th class="first">Item</th><th>Category</th><?php foreach ($branches as $b) { ?><th class="num"><?= esc($b->name) ?></th><?php } ?><th class="num last">Total</th></tr></thead>
        <tbody>
        <?php foreach ($products as $p) { ?>
            <tr class="line">
                <td><?= esc($p['name']) ?> <span class="text-muted"><?= esc($p['number']) ?></span></td><td><?= esc($p['category']) ?></td>
                <?php foreach ($branches as $b) {
                    $at = $p['branches'][(int) $b->id] ?? null; ?>
                    <td class="num"><?= $at === null ? '<span class="text-muted">–</span>' : to_exact_quantity((string) $at['quantity']) . ($at['low'] ? ' <span class="label label-warning">low</span>' : '') ?></td>
                <?php } ?>
                <th class="num"><?= to_exact_quantity((string) $p['total']) ?></th>
            </tr>
        <?php } ?>
        <?php if ($products === []) { ?><tr class="line"><td colspan="<?= count($branches) + 3 ?>" class="text-muted">No items found.</td></tr><?php } ?>
        </tbody>
    </table>
<?php if (count($products) >= 300) { ?><p style="margin-top:10px;"><strong>Showing the first 300 items. Search to narrow the list.</strong></p><?php } ?>
</div>
<?php } ?>
<?= view('partial/footer') ?>
