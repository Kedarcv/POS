<?php
/**
 * Jobs the till has sent that nobody in the print shop has accepted yet.
 *
 * @var list<object> $incoming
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
                        <?= (int) $job->quantity ?> × <?= lang('Printjobs.' . $job->job_type) ?><?= trim((string) $job->customer_name) !== '' ? ' · ' . esc($job->customer_name) : '' ?>
                        <br><small><?= esc(mb_strimwidth((string) $job->notes, 0, 140, '…')) ?></small>
                    </td>
                    <td style="width:18%;" class="<?= $late ? 'text-danger' : '' ?>">
                        <?= $job->deadline ? ($late ? 'Late: ' : 'Needed ') . to_datetime(strtotime($job->deadline)) : '<span class="text-muted">No deadline</span>' ?>
                    </td>
                    <td class="text-right" style="width:14%;">
                        <button type="button" class="btn btn-success accept-job" data-id="<?= (int) $job->id ?>" data-difficulty="<?= (int) $job->difficulty ?>"><span class="glyphicon glyphicon-ok"></span> Accept job</button>
                    </td>
                </tr>
            <?php } ?>
        </table>
    <?php } ?>
</div>
