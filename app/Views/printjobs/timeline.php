<?php
/**
 * What happened to a job, one line per action.
 *
 * @var list<object> $events
 * @var bool         $with_job
 * @var bool         $is_print_operator who do not see scores
 */
use App\Libraries\Print_shop;

$names = [
    'created'      => 'Created', 'sent_from_till' => 'Sent from the till', 'accepted' => 'Accepted', 'assigned' => 'Assigned',
    'edited'       => 'Details changed', 'status' => 'Moved', 'difficulty' => 'Difficulty scored', 'material' => 'Material used', 'file_added' => 'File added',
    'priced' => 'Price set at the till', 'paid' => 'Paid', 'refunded' => 'Payment taken back', 'design_asked' => 'Design work needed', 'design_approved' => 'Design work agreed', 'design_declined' => 'Customer said no to design work',
    'file_removed' => 'File removed', 'deleted' => 'Deleted',
];
?>
<table class="table table-condensed" style="margin-bottom:0;">
    <?php foreach ($events as $event) {
        if ($is_print_operator && $event->event === 'difficulty') {
            continue;
        } ?>
        <tr>
            <td style="width:<?= $with_job ? '17' : '30' ?>%;" class="text-muted"><?= to_datetime(strtotime($event->created_at)) ?></td>
            <?php if ($with_job) { ?><td style="width:17%;"><a href="<?= base_url('printjobs/view/' . $event->print_job_id) ?>"><?= esc($event->job_number) ?></a></td><?php } ?>
            <td>
                <?= esc($names[$event->event] ?? $event->event) ?>
                <?php if ($event->event === 'status') { ?>
                    <?= esc(Print_shop::LABELS[$event->from_status] ?? (string) $event->from_status) ?> → <strong><?= esc(Print_shop::LABELS[$event->to_status] ?? (string) $event->to_status) ?></strong>
                <?php } ?>
                <?php if (! empty($event->note)) { ?><br><small><?= esc($event->note) ?></small><?php } ?>
            </td>
            <td class="text-right"><?= esc(trim((string) $event->person_name) ?: 'System') ?></td>
        </tr>
    <?php } ?>
</table>
