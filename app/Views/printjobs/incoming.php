<?php
/**
 * Jobs the till has sent that nobody in the print shop has accepted yet.
 *
 * @var list<object>               $incoming
 * @var list<array<string, mixed>> $workers   empty for people who cannot assign jobs
 * @var int                        $person_id
 */
?>
<div class="panel <?= $incoming === [] ? 'panel-default' : 'panel-warning' ?>" id="incoming_jobs">
    <div class="panel-heading"><strong><span class="glyphicon glyphicon-inbox"></span> New jobs waiting to be accepted (<?= count($incoming) ?>)</strong></div>
    <?php if ($incoming === []) { ?>
        <div class="panel-body text-muted">Nothing waiting. New jobs appear here the moment the till sends them.</div>
    <?php } else { ?>
        <table class="table" style="margin-bottom:0;">
            <?php foreach ($incoming as $job) {
                $late = $job->deadline && strtotime($job->deadline) < time(); ?>
                <tr>
                    <td style="width:22%;">
                        <a href="<?= base_url('printjobs/view/' . $job->id) ?>"><strong><?= esc($job->job_number) ?></strong></a>
                        <?php if ($job->priority === 'urgent') { ?><span class="label label-danger">Urgent</span><?php } ?>
                        <br><small class="text-muted"><?= to_datetime(strtotime($job->created_at)) ?><?= trim((string) $job->sent_by_name) !== '' ? ' · ' . esc($job->sent_by_name) : '' ?></small>
                    </td>
                    <td>
                        <?= (int) $job->quantity ?> × <?= \App\Models\Printjob::typeLabel($job->job_type) ?><?= trim((string) $job->customer_name) !== '' ? ' · ' . esc($job->customer_name) : '' ?>
                        <br><small><?= esc(mb_strimwidth((string) $job->notes, 0, 140, '…')) ?></small>
                    </td>
                    <td style="width:18%;" class="<?= $late ? 'text-danger' : '' ?>">
                        <?= $job->deadline ? ($late ? 'Late: ' : 'Needed ') . to_datetime(strtotime($job->deadline)) : '<span class="text-muted">No deadline</span>' ?>
                    </td>
                    <td class="text-right" style="width:30%;">
                        <?php if ($workers !== []) { ?>
                            <?= form_open('printjobs/assign/' . (int) $job->id, ['class' => 'form-inline', 'style' => 'display:inline-block;margin-bottom:4px;']) ?>
                                <input type="hidden" name="from_list" value="1">
                                <?php $best = array_values(array_filter($workers, static fn (array $w): bool => $w['suggested']))[0]['id'] ?? 0; ?>
                                <select name="employee_id" class="form-control input-sm" style="max-width:190px;" aria-label="Who should do <?= esc($job->job_number, 'attr') ?>">
                                    <?= view('printjobs/worker_options', ['workers' => $workers, 'selected' => (int) $job->assigned_to ?: $best]) ?>
                                </select>
                                <button type="submit" class="btn btn-primary btn-sm"><?= (int) $job->assigned_to > 0 ? 'Change' : 'Assign' ?></button>
                            <?= form_close() ?>
                        <?php } ?>
                        <?php if (in_array((int) $job->assigned_to, [0, $person_id], true)) { ?>
                            <button type="button" class="btn btn-success accept-job" data-id="<?= (int) $job->id ?>"><span class="glyphicon glyphicon-ok"></span> Accept job</button>
                        <?php } else { ?>
                            <br><small class="text-muted">Waiting for <?= esc($job->assigned_name) ?></small>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </table>
    <?php } ?>
</div>
