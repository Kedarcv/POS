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
<?= view('reports/paper_style', ['landscape' => true]) ?>
<form method="get" class="form-inline paper-tools print_hide">
    <select name="type" class="form-control input-sm" aria-label="Kind of record">
        <?php foreach (Branch_reports::DOCUMENTS as $value => $label) { ?><option value="<?= $value ?>" <?= $value === $entity ? 'selected' : '' ?>><?= $label ?></option><?php } ?>
    </select>
    <?= view('branches/filter') ?>
    <input type="search" name="q" class="form-control input-sm" placeholder="Search" aria-label="Search" value="<?= esc($term, 'attr') ?>">
    <button class="btn btn-default btn-sm">Show</button>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</form>

<div class="paper">
<?= view('reports/paper_head', ['title' => $title, 'lines' => [Branch_reports::DOCUMENTS[$entity], lang('Reports.for_period', [to_date(strtotime($from)) . ($from === $to ? '' : ' - ' . to_date(strtotime($to)))]), $branch_id === null ? '' : (string) (array_column($branches, 'name', 'id')[$branch_id] ?? ''), $term === '' ? '' : 'Search: ' . $term]]) ?>
    <table class="lines">
        <thead><tr><th class="first">When</th><th>Branch</th><th>Record</th><th class="<?= $entity === 'customer' ? 'last' : '' ?>"><?= $entity === 'customer' ? 'Phone' : ($entity === 'movement' ? 'Location' : 'Status or payment') ?></th><?php if ($entity !== 'customer') { ?><th class="num last"><?= $entity === 'movement' ? 'Quantity' : 'Amount' ?></th><?php } ?></tr></thead>
        <tbody>
        <?php foreach ($records as $r) { ?>
            <tr class="line"><td><?= $r->doc_time === null ? '' : esc(to_datetime(strtotime($r->doc_time))) ?></td><td><?= esc($names[$r->branch_id] ?? '') ?></td><td><?= esc($r->title) ?></td><td><?= esc($r->status) ?></td>
                <?php if ($entity !== 'customer') { ?><td class="num"><?= $entity === 'movement' ? to_exact_quantity($r->amount) : to_currency($r->amount) ?></td><?php } ?></tr>
        <?php } ?>
        <?php if ($records === []) { ?><tr class="line"><td colspan="5" class="text-muted">Nothing found.</td></tr><?php } ?>
        </tbody>
    </table>
<?php if (count($records) >= 300) { ?><p style="margin-top:10px;"><strong>Showing the latest 300. Choose a shorter period to see older ones.</strong></p><?php } ?>
</div>
<?php } ?>
<?= view('partial/footer') ?>
