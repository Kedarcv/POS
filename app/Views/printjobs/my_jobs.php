<?php

use App\Models\Printjob;

/**
 * Somebody's own work: today's jobs, the backlog from earlier days, what they
 * finished today, and what is ready from earlier days and not collected.
 *
 * @var string       $title
 * @var list<object> $today       still to do, came in today
 * @var list<object> $backlog     still to do, from earlier days
 * @var list<object> $finished    today
 * @var list<object> $uncollected
 */
$status_config = [
    'pending'    => ['label' => 'Pending', 'color' => '#94a3b8', 'icon' => 'glyphicon-time'],
    'designing'  => ['label' => 'Designing', 'color' => '#8b5cf6', 'icon' => 'glyphicon-pencil'],
    'proof_sent' => ['label' => 'Proof Sent', 'color' => '#3b82f6', 'icon' => 'glyphicon-send'],
    'approved'   => ['label' => 'Approved', 'color' => '#22c55e', 'icon' => 'glyphicon-ok-circle'],
    'printing'   => ['label' => 'Printing', 'color' => '#f59e0b', 'icon' => 'glyphicon-print'],
    'finishing'  => ['label' => 'Finishing', 'color' => '#f97316', 'icon' => 'glyphicon-scissors'],
    'qc'         => ['label' => 'QC', 'color' => '#06b6d4', 'icon' => 'glyphicon-search'],
    'ready'      => ['label' => 'Ready', 'color' => '#22c55e', 'icon' => 'glyphicon-ok-sign'],
    'collected'  => ['label' => 'Collected', 'color' => '#64748b', 'icon' => 'glyphicon-briefcase'],
];
$next_status = [
    'pending'    => 'designing',
    'designing'  => 'proof_sent',
    'proof_sent' => 'approved',
    'approved'   => 'printing',
    'printing'   => 'finishing',
    'finishing'  => 'qc',
    'qc'         => 'ready',
    'ready'      => 'collected',
];
?>

<?= view('partial/header') ?>

<div class="row" style="margin-bottom: 12px;">
    <div class="col-xs-12">
        <div style="display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0;"><i class="glyphicon glyphicon-user"></i> <?= esc($title) ?></h3>
            <?php if (! $is_print_operator): ?>
            <div>
                <?php if ($sees_performance): ?><a href="<?= base_url('printjobs/performance') ?>" class="btn btn-default btn-sm"><i class="glyphicon glyphicon-stats"></i> Performance</a><?php endif; ?>
                <a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm">
                    <i class="glyphicon glyphicon-th-large"></i> All Jobs (Kanban)
                </a>
            </div>
            <?php else: ?>
            <a href="<?= base_url('printjobs/mine') ?>" class="btn btn-success"><i class="glyphicon glyphicon-plus"></i> <?= lang('Printjobs.new_job') ?></a>
            <?php endif; ?>
        </div>
        <p class="text-muted" style="margin-top: 4px;">In order: pending first, then each step up to quality check. A new day starts a new count; finished jobs move to History.</p>
    </div>
</div>

<div id="my_jobs">
<div class="btn-group" style="margin-bottom:6px;">
    <?php foreach (['my_today' => ['Today', $today], 'my_backlog' => ['Backlog', $backlog], 'finished_today' => ['Finished today', $finished], 'uncollected' => ['Waiting for collection', $uncollected]] as $part => [$label, $list]): ?>
        <button type="button" class="btn btn-sm btn-<?= $part === 'my_backlog' && $list !== [] ? 'danger' : 'default' ?>" data-jump="<?= $part ?>" <?= $list === [] ? 'disabled' : '' ?>><?= $label ?> <span class="badge"><?= count($list) ?></span></button>
    <?php endforeach; ?>
</div>
<h4 id="my_today">Today (<?= count($today) ?>)</h4>
<?php if ($today === []): ?>
    <p class="text-muted">No new jobs waiting for you today.</p>
<?php endif; ?>
<?php foreach (['' => $today, 'Backlog: not finished on earlier days' => $backlog] as $heading => $jobs): ?>
    <?php if ($jobs === []) { continue; } ?>
    <?php if ($heading !== ''): ?><h4 class="text-danger" id="my_backlog"><?= $heading ?> (<?= count($jobs) ?>)</h4><?php endif; ?>
    <div class="row my-jobs-list">
        <?php foreach ($jobs as $job): ?>
            <?php
            $cfg = $status_config[$job->status] ?? ['label' => ucfirst($job->status), 'color' => '#94a3b8', 'icon' => 'glyphicon-question-sign'];
            $overdue = !empty($job->deadline) && strtotime($job->deadline) < time() && $job->status !== 'ready';
            ?>
            <div class="col-xs-12 col-sm-6 col-md-4" style="margin-bottom: 14px;">
                <div class="panel panel-default my-job-card" data-id="<?= (int) $job->id ?>"
                     style="border-left: 4px solid <?= esc($cfg['color']) ?>; cursor: pointer; margin-bottom: 0;">
                    <div class="panel-body">
                        <div style="display: flex; justify-content: space-between; align-items: start;">
                            <strong><?= esc($job->job_number) ?></strong>
                            <span class="label" style="background: <?= esc($cfg['color']) ?>;">
                                <i class="glyphicon <?= esc($cfg['icon']) ?>"></i> <?= esc($cfg['label']) ?>
                            </span>
                        </div>
                        <div style="margin: 6px 0; color: #555;">
                            <?= esc(\App\Models\Printjob::typeLabel($job->job_type)) ?>
                            &middot; Qty <?= (int) $job->quantity ?>
                            <?php if (!empty($job->machine)): ?>
                                &middot; <i class="glyphicon glyphicon-cog"></i> <?= esc($job->machine) ?>
                            <?php endif; ?>
                        </div>
                        <div style="font-size: 85%; color:#777;"><i class="glyphicon glyphicon-log-in"></i> Came in <?= date('j M, H:i', strtotime($job->created_at)) ?></div>
                        <?= view('printjobs/difficulty_badge', ['job' => $job]) ?>
                        <?php if (! $is_print_operator && $job->accepted_at !== null && ! in_array($job->status, \App\Models\Printjob::FINISHED_STATUSES, true)): ?>
                            <button type="button" class="btn btn-xs btn-default score-job" data-id="<?= (int) $job->id ?>"><?= $job->difficulty === null ? 'How hard is it?' : 'Change score' ?></button>
                        <?php endif; ?>
                        <?php if (!empty($job->notes)): ?>
                            <div style="font-size: 85%; color: #777; margin-bottom: 6px;">
                                <?= esc(mb_strimwidth($job->notes, 0, 90, '…')) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($job->deadline)): ?>
                            <div style="font-size: 85%; <?= $overdue ? 'color:#dc3545; font-weight:bold;' : 'color:#777;' ?>">
                                <i class="glyphicon glyphicon-calendar"></i>
                                Due <?= esc(date('M j, g:ia', strtotime($job->deadline))) ?>
                                <?= $overdue ? ' (overdue)' : '' ?>
                            </div>
                        <?php endif; ?>

                        <div style="margin-top: 10px; display: flex; gap: 6px;">
                            <a href="<?= base_url('printjobs/view/' . $job->id) ?>" class="btn btn-default btn-xs">
                                <i class="glyphicon glyphicon-eye-open"></i> View
                            </a>
                            <?php if (isset($next_status[$job->status])): ?>
                                <button type="button" class="btn btn-success btn-xs move-job" data-id="<?= (int) $job->id ?>" data-from="<?= $job->status ?>" data-next="<?= $next_status[$job->status] ?>">
                                        <i class="glyphicon glyphicon-arrow-right"></i> <?= lang('Printjobs.' . $next_status[$job->status]) ?>
                                    </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>

<div class="panel panel-success" id="finished_today">
    <div class="panel-heading">
        <a href="<?= base_url('printjobs/history' . ($is_print_operator ? '' : '?worker=' . (int) $person_id)) ?>" class="btn btn-default btn-xs pull-right"><span class="glyphicon glyphicon-list-alt"></span> History</a>
        <strong>Finished today (<?= count($finished) ?>)</strong>
    </div>
    <?php if ($finished === []): ?>
        <div class="panel-body text-muted">Nothing finished yet today. The count starts again each day.</div>
    <?php else: ?>
        <?= view('printjobs/finished_table', ['jobs' => $finished, 'show_who' => false]) ?>
    <?php endif; ?>
</div>
<?php if ($uncollected !== []): ?>
<div class="panel panel-default" id="uncollected">
    <div class="panel-heading"><strong>Ready from earlier days, not collected yet (<?= count($uncollected) ?>)</strong></div>
    <?= view('printjobs/finished_table', ['jobs' => $uncollected, 'show_who' => false]) ?>
</div>
<?php endif; ?>

</div>

<script type="text/javascript">
$(document).ready(function() {
    $('#my_jobs').on('click', '.my-job-card', function(e) {
        if (!$(e.target).closest('a, button').length) {
            window.location = '<?= base_url('printjobs/view/') ?>' + $(this).data('id');
        }
    });
    $('#my_jobs').on('click', '[data-jump]', function() {
        document.getElementById($(this).data('jump')).scrollIntoView({behavior: 'smooth'});
    });
    // New and moved jobs show without loading the page again.
    window.refreshJobs = function() {
        return $.get(window.location.href).then(function(html) {
            var next = new DOMParser().parseFromString(html, 'text/html').getElementById('my_jobs');
            if (!next) {
                window.location.reload();
                return;
            }
            document.getElementById('my_jobs').innerHTML = next.innerHTML;
        });
    };
});
</script>

<?= view('printjobs/actions') ?>
<?= view('partial/footer') ?>
