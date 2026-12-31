<?php
/**
 * From and to dates above a printable report, with the usual periods one click away.
 *
 * @var string $page
 * @var string $from
 * @var string $to
 * @var string $more extra fields, already escaped
 */
$periods = [
    'Today'      => [date('Y-m-d'), date('Y-m-d')],
    'This month' => [date('Y-m-01'), date('Y-m-d')],
    'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'This year'  => [date('Y-01-01'), date('Y-m-d')],
];
?>
<form method="get" action="<?= site_url($page) ?>" class="form-inline print_hide" style="margin-bottom:12px;">
    <input type="date" name="from" class="form-control input-sm" value="<?= $from ?>" aria-label="<?= lang('Reports.returns_from') ?>">
    <input type="date" name="to" class="form-control input-sm" value="<?= $to ?>" aria-label="<?= lang('Reports.returns_to') ?>">
    <?= $more ?? '' ?>
    <button class="btn btn-default btn-sm"><?= lang('Reports.eod_show') ?></button>
    <?php foreach ($periods as $label => [$first, $last]) { ?><a class="btn btn-link btn-sm" href="<?= site_url($page) . "?from={$first}&amp;to={$last}" ?>"><?= $label ?></a><?php } ?>
</form>
