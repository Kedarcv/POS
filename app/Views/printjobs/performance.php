<?php
/**
 * What each print worker finished, how hard it was, and what they have now.
 *
 * @var string                     $title
 * @var string                     $from
 * @var string                     $to
 * @var bool                       $sees_everyone
 * @var list<array<string, mixed>> $workers
 */
use App\Libraries\Print_performance;
use App\Libraries\Print_shop;

$today    = date('Y-m-d');
$periods  = ['Today' => $today, 'This week' => date('Y-m-d', strtotime('monday this week')), 'This month' => date('Y-m-01')];
$duration = static function (?int $seconds): string {
    if ($seconds === null) {
        return '-';
    }
    $minutes = intdiv($seconds, 60);

    return $minutes < 60 ? "{$minutes} min" : ($minutes < 2880 ? intdiv($minutes, 60) . ' h ' . $minutes % 60 . ' min' : round($minutes / 1440, 1) . ' days');
};
?>
<?= view('partial/header') ?>

<?= view('reports/paper_style', ['landscape' => true]) ?>
<div class="paper-tools print_hide">
<h3 style="margin-top:0;"><a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm"><span class="glyphicon glyphicon-arrow-left"></span> <?= lang('Printjobs.title') ?></a> <?= esc($title) ?></h3>
<form method="get" class="form-inline" style="margin-bottom:12px;">
    <?php foreach ($periods as $label => $start) { ?>
        <a class="btn btn-sm <?= $from === $start && $to === $today ? 'btn-primary' : 'btn-default' ?>" href="<?= base_url('printjobs/performance') . '?from=' . $start . '&amp;to=' . $today ?>"><?= $label ?></a>
    <?php } ?>
    <label for="from" style="margin-left:12px;">From</label> <input type="date" id="from" name="from" class="form-control input-sm" value="<?= $from ?>">
    <label for="to">to</label> <input type="date" id="to" name="to" class="form-control input-sm" value="<?= $to ?>">
    <button class="btn btn-default btn-sm">Show</button>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</form>
</div>

<div class="paper">
<?= view('reports/paper_head', ['lines' => [lang('Reports.for_period', [to_date(strtotime($from)) . ($from === $to ? '' : ' - ' . to_date(strtotime($to)))])]]) ?>

<?php if ($workers === []) { ?>
    <p>No print jobs were finished in this period, and none are in progress.</p>
<?php } else { ?>
        <table class="lines">
            <thead>
                <tr>
                    <th class="first">Worker</th>
                    <th class="num">Jobs finished</th>
                    <th style="width:26%;">Points</th>
                    <th class="num">Average difficulty</th>
                    <th class="num">Average time</th>
                    <th class="num">On time</th>
                    <th class="num last">Working on now</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($workers as $worker) {
                    $unscored = count($worker['finished']) - $worker['scored']; ?>
                    <tr class="line">
                        <td><a href="<?= base_url('printjobs/performance') . "?from={$from}&amp;to={$to}#worker_{$worker['id']}" ?>"><strong><?= esc($worker['name']) ?></strong></a></td>
                        <td class="num"><?= count($worker['finished']) ?></td>
                        <td>
                            <strong><?= $worker['points'] ?></strong><?= $sees_everyone ? ' <small class="text-muted">' . round($worker['share']) . '% of all points</small>' : '' ?>
                            <?php if ($sees_everyone) { ?><div style="height:6px;background:#e9ecef;border-radius:3px;"><div style="height:6px;width:<?= round($worker['share']) ?>%;background:#2c3e50;border-radius:3px;"></div></div><?php } ?>
                            <?php if ($unscored > 0) { ?><small class="text-danger"><?= $unscored ?> finished without a score</small><?php } ?>
                        </td>
                        <td class="num"><?= $worker['average_difficulty'] === null ? '-' : number_format($worker['average_difficulty'], 1) . ' / 10' ?></td>
                        <td class="num"><?= $duration($worker['average_seconds']) ?></td>
                        <td class="num"><?= $worker['due'] > 0 ? $worker['on_time'] . ' of ' . $worker['due'] : '-' ?></td>
                        <td class="num"><?= count($worker['open']) ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    <p style="margin:10px 0 0;font-size:11px;">Each finished job is worth its difficulty in points: a 3 gives 3 points, a 9 gives 9. Jobs with no score give none. Average time runs from accepting a job to marking it ready, including nights and days off. On time counts only jobs with a deadline.</p>

    <h2>Jobs</h2>
    <table class="lines">
        <thead><tr><th class="first">Job</th><th>What</th><th>Machine</th><th>Difficulty</th><th>Status</th><th>Accepted</th><th class="last">Finished</th></tr></thead>
        <?php foreach ($workers as $worker) { ?>
                <tbody id="worker_<?= $worker['id'] ?>">
                    <tr class="sale"><td colspan="7"><?= esc(mb_strtoupper($worker['name'])) ?><?php foreach ($worker['types'] as $type => $count) { ?>&nbsp; <?= $count . ' × ' . lang('Printjobs.' . $type) ?><?php } ?></td></tr>
                    <?php foreach ([...$worker['open'], ...$worker['finished']] as $job) { ?>
                        <tr class="line">
                            <td><a href="<?= base_url('printjobs/view/' . $job->id) ?>"><?= esc($job->job_number) ?></a></td>
                            <td><?= (int) $job->quantity . ' × ' . lang('Printjobs.' . $job->job_type) ?><?php if (! empty($job->notes)) { ?><br><small class="text-muted"><?= esc(mb_strimwidth($job->notes, 0, 90, '…')) ?></small><?php } ?></td>
                            <td><?= esc($job->machine ?: '-') ?></td>
                            <td>
                                <?php if ($job->difficulty === null) { ?>
                                    <button type="button" class="btn btn-xs btn-warning score-job print_hide" data-id="<?= (int) $job->id ?>">Score it</button><span class="visible-print-inline">Not scored</span>
                                <?php } else { ?>
                                    <?= (int) $job->difficulty ?> / 10 <small class="text-muted"><?= Print_performance::level((int) $job->difficulty) ?><?= $worker['id'] > 0 && (int) $job->difficulty_by === $worker['id'] ? ', own score' : '' ?></small>
                                <?php } ?>
                            </td>
                            <td><?= esc(Print_shop::LABELS[$job->status] ?? $job->status) ?></td>
                            <td><?= $job->accepted_at ? to_datetime(strtotime($job->accepted_at)) : '-' ?></td>
                            <td><?= in_array($job->status, \App\Models\Printjob::FINISHED_STATUSES, true) ? to_datetime(strtotime($job->completed_at)) : '-' ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
        <?php } ?>
    </table>
<?php } ?>
</div>

<?= view('printjobs/actions') ?>
<?= view('partial/footer') ?>
