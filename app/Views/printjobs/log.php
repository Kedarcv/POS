<?php
/**
 * @var string       $title
 * @var string       $from
 * @var string       $to
 * @var string       $event
 * @var string       $term
 * @var list<object> $events
 */
$kinds = ['' => 'Every action', 'sent_from_till' => 'Sent from the till', 'created' => 'Created', 'accepted' => 'Accepted', 'assigned' => 'Assigned',
    'status' => 'Moved', 'difficulty' => 'Difficulty scored', 'edited' => 'Details changed', 'material' => 'Material used', 'file_added' => 'File added', 'file_removed' => 'File removed', 'deleted' => 'Deleted'];
if ($is_print_operator) {
    unset($kinds['difficulty']);
}
?>
<?= view('partial/header') ?>

<h3 style="margin-top:0;"><a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm"><span class="glyphicon glyphicon-arrow-left"></span> <?= lang('Printjobs.title') ?></a> <?= esc($title) ?></h3>
<ul class="nav nav-tabs" style="margin-bottom:12px;">
    <li><a href="<?= base_url('printjobs/history') ?>">Finished jobs</a></li>
    <li class="active"><a href="<?= base_url('printjobs/log') ?>">Every action</a></li>
</ul>
<form method="get" class="form-inline" style="margin-bottom:12px;">
    <label for="from">From</label> <input type="date" id="from" name="from" class="form-control input-sm" value="<?= esc($from, 'attr') ?>">
    <label for="to">to</label> <input type="date" id="to" name="to" class="form-control input-sm" value="<?= esc($to, 'attr') ?>">
    <select name="event" class="form-control input-sm" aria-label="Action">
        <?php foreach ($kinds as $value => $label) { ?><option value="<?= $value ?>" <?= $value === $event ? 'selected' : '' ?>><?= $label ?></option><?php } ?>
    </select>
    <input type="search" name="q" class="form-control input-sm" placeholder="Job number or note" value="<?= esc($term, 'attr') ?>">
    <button class="btn btn-primary btn-sm">Show</button>
</form>
<div class="panel panel-default">
    <?php if ($events === []) { ?>
        <div class="panel-body text-muted">Nothing happened in this period. Try a longer one.</div>
    <?php } else { ?>
        <?= view('printjobs/timeline', ['events' => $events, 'with_job' => true]) ?>
    <?php } ?>
</div>
<?php if (count($events) >= 500) { ?><p class="text-muted">Showing the latest 500 actions. Choose a shorter period to see older ones.</p><?php } ?>

<?= view('partial/footer') ?>
