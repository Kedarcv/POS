<?php

use App\Libraries\Sync\Branch_reports;

/**
 * @var string       $role
 * @var string       $entity
 * @var string       $term
 * @var list<object> $branches
 * @var list<object> $records
 */
$names = array_column($branches, 'name', 'id');
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<?php if ($role !== 'hq') { ?>
    <div class="alert alert-info">Combined records are only kept at head office.</div>
<?php } else { ?>
<form method="get" class="form-inline" style="margin-bottom:14px;">
    <select name="type" class="form-control input-sm" aria-label="Kind of record">
        <?php foreach (Branch_reports::DOCUMENTS as $value => $label) { ?><option value="<?= $value ?>" <?= $value === $entity ? 'selected' : '' ?>><?= $label ?></option><?php } ?>
    </select>
    <?= view('branches/filter') ?>
    <input type="search" name="q" class="form-control input-sm" placeholder="Search" aria-label="Search" value="<?= esc($term, 'attr') ?>">
    <button class="btn btn-primary btn-sm">Show</button>
</form>
<div class="panel panel-default table-responsive">
    <table class="table table-condensed" style="margin:0;">
        <thead><tr><th>When</th><th>Branch</th><th>Record</th><th><?= $entity === 'customer' ? 'Phone' : ($entity === 'movement' ? 'Location' : 'Status or payment') ?></th><?php if ($entity !== 'customer') { ?><th class="text-right"><?= $entity === 'movement' ? 'Quantity' : 'Amount' ?></th><?php } ?></tr></thead>
        <tbody>
        <?php foreach ($records as $r) { ?>
            <tr><td><?= $r->doc_time === null ? '' : esc(to_datetime(strtotime($r->doc_time))) ?></td><td><?= esc($names[$r->branch_id] ?? '') ?></td><td><?= esc($r->title) ?></td><td><?= esc($r->status) ?></td>
                <?php if ($entity !== 'customer') { ?><td class="text-right"><?= $entity === 'movement' ? to_exact_quantity($r->amount) : to_currency($r->amount) ?></td><?php } ?></tr>
        <?php } ?>
        <?php if ($records === []) { ?><tr><td colspan="5" class="text-muted">Nothing found.</td></tr><?php } ?>
        </tbody>
    </table>
</div>
<?php if (count($records) >= 300) { ?><p class="text-muted">Showing the latest 300. Choose a shorter period to see older ones.</p><?php } ?>
<?php } ?>
<?= view('partial/footer') ?>
