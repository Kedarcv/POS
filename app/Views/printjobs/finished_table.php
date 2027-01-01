<?php
/**
 * Finished jobs under the day they were finished: newest day first, and in the
 * order they were finished within the day.
 *
 * @var list<object> $jobs     Printjob::getFinished()
 * @var bool         $show_who whose job each one was
 */

use App\Models\Printjob;

$days = [];

foreach ($jobs as $job) {
    $days[$job->completed_at === null ? '' : date('Y-m-d', strtotime($job->completed_at))][] = $job;
}
krsort($days);
?>
<div class="table-responsive">
<table class="table table-condensed finished-jobs" style="margin-bottom:0;">
    <thead><tr><th style="width:80px;">Finished</th><th>Job</th><?php if ($show_who): ?><th>Done by</th><?php endif; ?><th>What</th><th>Customer</th><th>Started</th><th>Now</th><th></th></tr></thead>
    <?php foreach ($days as $day => $finished): ?>
    <tbody>
        <tr class="active"><th colspan="<?= $show_who ? 8 : 7 ?>"><?= $day === '' ? 'No finish time recorded' : date('l j F Y', strtotime($day)) . ($day === date('Y-m-d') ? ' (today)' : '') ?> &middot; <?= count($finished) ?> <?= count($finished) === 1 ? 'job' : 'jobs' ?></th></tr>
        <?php foreach ($finished as $job): ?>
        <tr>
            <td><strong><?= $job->completed_at === null ? '' : date('H:i', strtotime($job->completed_at)) ?></strong></td>
            <td style="white-space:nowrap;"><a href="<?= base_url('printjobs/view/' . (int) $job->id) ?>"><?= esc($job->job_number) ?></a></td>
            <?php if ($show_who): ?><td><?= trim((string) $job->worker_name) !== '' ? esc($job->worker_name) : '<span class="text-muted">Nobody recorded</span>' ?></td><?php endif; ?>
            <td><?= (int) $job->quantity ?> &times; <?= esc(Printjob::typeLabel($job->job_type)) ?><?php if (! empty($job->notes)): ?><br><small class="text-muted"><?= esc(mb_strimwidth($job->notes, 0, 90, '…')) ?></small><?php endif; ?></td>
            <td><?= esc((string) $job->customer_name) ?></td>
            <td style="white-space:nowrap;"><?= $job->accepted_at === null ? '' : date('d M H:i', strtotime($job->accepted_at)) ?></td>
            <td><span class="label label-<?= $job->status === 'ready' ? 'success' : 'default' ?>"><?= $job->status === 'ready' ? 'Ready' : 'Collected' ?></span></td>
            <td class="text-right"><?php if ($job->status === 'ready'): ?><button type="button" class="btn btn-success btn-xs move-job" data-id="<?= (int) $job->id ?>" data-from="ready" data-next="collected"><i class="glyphicon glyphicon-arrow-right"></i> <?= lang('Printjobs.collected') ?></button><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
    <?php endforeach; ?>
</table>
</div>
