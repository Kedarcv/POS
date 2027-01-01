<?php
/**
 * Who is free and who is busy, for whoever hands out the jobs.
 *
 * @var list<array<string, mixed>> $workers Print_workload::people()
 */

use App\Libraries\Print_workload;

$printers = array_filter($workers, static fn (array $w): bool => $w['is_printer']);
$shown    = $printers === [] ? $workers : array_filter($workers, static fn (array $w): bool => $w['is_printer'] || $w['jobs'] > 0);
$looks    = [
    Print_workload::FREE    => ['success', 'Free'],
    Print_workload::WAITING => ['info', 'Has jobs waiting'],
    Print_workload::BUSY    => ['warning', 'Busy'],
    Print_workload::LEAVE   => ['default', 'On leave'],
];
?>
<div class="panel panel-default" id="print_team">
    <div class="panel-heading"><strong><span class="glyphicon glyphicon-user"></span> Who is available</strong></div>
    <?php if ($shown === []): ?>
        <div class="panel-body text-muted">Nobody has access to print jobs yet. Add print staff under Employees.</div>
    <?php else: ?>
        <div class="table-responsive">
        <table class="table table-condensed" style="margin-bottom:0;">
            <thead><tr><th>Name</th><th>Now</th><th>Working on</th><th class="text-right">Open jobs</th><th class="text-right">Done today</th><th class="text-right" title="The difficulty of their open jobs added up. A job nobody has scored counts as 5.">Load</th></tr></thead>
            <tbody>
            <?php foreach ($shown as $worker): ?>
                <tr>
                    <td><?= esc($worker['name']) ?><?php if ($worker['suggested']): ?> <span class="label label-primary">Next job</span><?php endif; ?></td>
                    <td><span class="label label-<?= $looks[$worker['state']][0] ?>"><?= $looks[$worker['state']][1] ?></span></td>
                    <td>
                        <?php foreach ($worker['current'] as $i => $job): ?><?= $i > 0 ? ', ' : '' ?><a href="<?= base_url('printjobs/view/' . (int) $job->id) ?>"><?= esc($job->job_number) ?></a><?php endforeach; ?>
                        <?= $worker['current'] === [] ? '<span class="text-muted">Nothing</span>' : '' ?>
                    </td>
                    <td class="text-right"><?= $worker['jobs'] ?></td>
                    <td class="text-right"><a href="<?= esc(base_url('printjobs/history?' . http_build_query(['worker' => $worker['id'], 'from' => date('Y-m-d'), 'to' => date('Y-m-d')])), 'attr') ?>" title="See the jobs <?= esc($worker['name'], 'attr') ?> completed"><?= $worker['finished'] ?> <span class="glyphicon glyphicon-list"></span></a></td>
                    <td class="text-right"><?= $worker['load'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>
