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
<form method="get" class="form-inline" style="margin-bottom:14px;">
    <input type="search" name="q" class="form-control input-sm" style="width:280px;" placeholder="Item, barcode or category" aria-label="Search" value="<?= esc($term, 'attr') ?>">
    <label class="checkbox-inline"><input type="checkbox" name="low" value="1" <?= $low ? 'checked' : '' ?>> Only where stock is low</label>
    <button class="btn btn-primary btn-sm">Show</button>
    <a class="btn btn-default btn-sm" href="<?= base_url('branches/transfers/new') ?>"><span class="glyphicon glyphicon-transfer"></span> Send stock</a>
</form>
<div class="panel panel-default table-responsive">
    <table class="table table-hover table-condensed" style="margin:0;">
        <thead><tr><th>Item</th><th>Category</th><?php foreach ($branches as $b) { ?><th class="text-right"><?= esc($b->name) ?></th><?php } ?><th class="text-right">Total</th></tr></thead>
        <tbody>
        <?php foreach ($products as $p) { ?>
            <tr>
                <td><?= esc($p['name']) ?> <span class="text-muted"><?= esc($p['number']) ?></span></td><td><?= esc($p['category']) ?></td>
                <?php foreach ($branches as $b) {
                    $at = $p['branches'][(int) $b->id] ?? null; ?>
                    <td class="text-right"><?= $at === null ? '<span class="text-muted">–</span>' : to_exact_quantity((string) $at['quantity']) . ($at['low'] ? ' <span class="label label-warning">low</span>' : '') ?></td>
                <?php } ?>
                <th class="text-right"><?= to_exact_quantity((string) $p['total']) ?></th>
            </tr>
        <?php } ?>
        <?php if ($products === []) { ?><tr><td colspan="<?= count($branches) + 3 ?>" class="text-muted">No items found.</td></tr><?php } ?>
        </tbody>
    </table>
</div>
<?php if (count($products) >= 300) { ?><p class="text-muted">Showing the first 300 items. Search to narrow the list.</p><?php } ?>
<?php } ?>
<?= view('partial/footer') ?>
