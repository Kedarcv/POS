<?php
/**
 * What each person finished, by day. People who only print see their own.
 *
 * @var string             $title
 * @var string             $from
 * @var string             $to
 * @var int                $worker  0 for everyone
 * @var array<int, string> $people  who can be chosen; empty for people who only print
 * @var string             $term
 * @var list<object>       $jobs
 */
$each = [];

foreach ($jobs as $job) {
    $each[(int) $job->worker_id] = ($each[(int) $job->worker_id] ?? 0) + 1;
}
arsort($each);
$link = static fn (int $id): string => base_url('printjobs/history?' . http_build_query(['worker' => $id, 'from' => $from, 'to' => $to, 'q' => $term]));
?>
<?= view('partial/header') ?>

<h3 style="margin-top:0;"><a href="<?= base_url($is_print_operator ? 'printjobs/myjobs' : 'printjobs') ?>" class="btn btn-default btn-sm"><span class="glyphicon glyphicon-arrow-left"></span> <?= $is_print_operator ? 'My jobs' : lang('Printjobs.title') ?></a> <?= esc($title) ?></h3>
<ul class="nav nav-tabs" style="margin-bottom:12px;">
    <li class="active"><a href="<?= base_url('printjobs/history') ?>">Finished jobs</a></li>
    <li><a href="<?= base_url('printjobs/log') ?>">Every action</a></li>
</ul>
<form method="get" class="form-inline" style="margin-bottom:12px;">
    <?php if ($people !== []): ?>
    <label for="worker">Who</label>
    <select name="worker" id="worker" class="form-control input-sm">
        <option value="0">Everyone</option>
        <?php foreach ($people as $id => $name): ?><option value="<?= $id ?>" <?= $id === $worker ? 'selected' : '' ?>><?= esc($name) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <label for="from">From</label> <input type="date" id="from" name="from" class="form-control input-sm" value="<?= esc($from, 'attr') ?>">
    <label for="to">to</label> <input type="date" id="to" name="to" class="form-control input-sm" value="<?= esc($to, 'attr') ?>">
    <input type="search" name="q" class="form-control input-sm" placeholder="Number, customer or note" value="<?= esc($term, 'attr') ?>">
    <button class="btn btn-primary btn-sm">Show</button>
</form>
<?php if ($people !== [] && $worker === 0 && $each !== []): ?>
<p>
    <?php foreach ($each as $id => $count): ?>
        <?php if ($id > 0): ?><a class="btn btn-default btn-sm" href="<?= esc($link($id), 'attr') ?>"><?= esc($people[$id] ?? 'Former staff') ?> <span class="badge"><?= $count ?></span></a><?php else: ?><span class="btn btn-default btn-sm disabled">Nobody recorded <span class="badge"><?= $count ?></span></span><?php endif; ?>
    <?php endforeach; ?>
</p>
<?php endif; ?>
<div class="panel panel-default">
    <div class="panel-heading"><strong><?= count($jobs) ?> <?= count($jobs) === 1 ? 'job' : 'jobs' ?> finished</strong></div>
    <?php if ($jobs === []): ?>
        <div class="panel-body text-muted">Nothing matches. Try a longer period.</div>
    <?php else: ?>
        <?= view('printjobs/finished_table', ['jobs' => $jobs, 'show_who' => $people !== [] && $worker === 0]) ?>
    <?php endif; ?>
</div>

<?= view('printjobs/actions') ?>
<?= view('partial/footer') ?>
