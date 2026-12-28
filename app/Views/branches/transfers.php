<?php
/**
 * @var object|null           $self
 * @var list<object>          $transfers
 * @var array<string, string> $names
 */
$labels = ['sent' => ['info', 'On the way'], 'received' => ['success', 'Received'], 'declined' => ['danger', 'Declined']];
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<div class="clearfix" style="margin-bottom:12px;">
    <h3 class="pull-left" style="margin:0;">Stock transfers</h3>
    <a class="btn btn-primary pull-right" href="<?= base_url('branches/transfers/new') ?>"><span class="glyphicon glyphicon-transfer"></span> Send stock</a>
</div>
<div class="panel panel-default table-responsive">
    <table class="table table-hover" style="margin:0;">
        <thead><tr><th>Transfer</th><th>From</th><th>To</th><th class="text-right">Items</th><th>Sent</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($transfers as $t) {
            [$style, $label] = $labels[$t->status] ?? ['default', $t->status];
            $url             = base_url('branches/transfers/' . $t->uuid); ?>
            <tr>
                <td><a href="<?= $url ?>"><strong><?= esc($t->reference) ?></strong></a></td><td><?= esc($names[$t->from_code] ?? $t->from_code) ?></td><td><?= esc($names[$t->to_code] ?? $t->to_code) ?></td>
                <td class="text-right"><?= count(json_decode($t->items, true) ?: []) ?></td><td><?= esc(to_datetime(strtotime($t->sent_at))) ?></td>
                <td><span class="label label-<?= $style ?>"><?= esc($label) ?></span></td>
                <td class="text-right"><?php if ($t->status === 'sent' && $self?->code === $t->to_code) { ?><a class="btn btn-success btn-sm" href="<?= $url ?>">Receive</a><?php } ?></td>
            </tr>
        <?php } ?>
        <?php if ($transfers === []) { ?><tr><td colspan="7" class="text-muted">No stock has been sent between branches yet.</td></tr><?php } ?>
        </tbody>
    </table>
</div>
<?= view('partial/footer') ?>
