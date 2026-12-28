<?php
/**
 * @var string             $role
 * @var list<object>       $branches
 * @var array<int, object> $today
 * @var array<int, float>  $value
 * @var list<object>       $devices    computers asking to connect
 * @var array<int, list<object>> $places
 * @var string             $free_code
 * @var int                $open_until
 * @var array<int, int>    $waiting messages each computer has not collected yet
 */
$is_hq = $role === 'hq';
$names = array_column($branches, 'name', 'code');
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<div class="clearfix" style="margin-bottom:12px;">
    <h3 style="margin:0;" class="pull-left">Branches</h3>
    <?php if ($role !== 'branch') { ?>
        <a class="btn btn-primary pull-right" href="<?= base_url('branches/new') ?>"><span class="glyphicon glyphicon-plus"></span> Add branch</a>
    <?php } ?>
</div>

<?php if ($is_hq) { ?>
    <?= view('branches/devices', ['devices' => $devices, 'places' => $places, 'free_code' => $free_code, 'open_until' => $open_until, 'branches' => $branches]) ?>
<?php } ?>
<?php if ($role === 'off') { ?>
    <div class="alert alert-info">
        This install is not connected to other branches yet. <a class="alert-link" href="<?= base_url('branches/setup') ?>">Set up the connection</a> to combine sales and stock.
    </div>
<?php } elseif ($role === 'branch') { ?>
    <p class="text-muted">This list comes from head office. Branch details are changed there.</p>
<?php } ?>

<?php if ($branches === []) { ?>
    <div class="panel panel-default"><div class="panel-body text-center text-muted" style="padding:40px;">No branches yet.</div></div>
<?php } else { ?>
<div class="panel panel-default table-responsive">
    <table class="table table-hover" style="margin:0;">
        <thead><tr>
            <th>Branch</th><th>Contact</th>
            <?php if ($is_hq) { ?><th class="text-right">Sales today</th><th class="text-right">Taken today</th><th class="text-right">Stock at cost</th><th>Last heard from</th><?php } ?>
            <th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($branches as $b) {
            $day = $today[(int) $b->id] ?? null; ?>
            <tr>
                <td>
                    <a href="<?= base_url('branches/view/' . $b->id) ?>"><strong><?= esc($b->name) ?></strong></a> <span class="text-muted"><?= esc($b->code) ?></span>
                    <?php if ($b->is_hq) { ?><span class="label label-primary">Head office</span><?php } ?>
                    <?php if ($b->is_self) { ?><span class="label label-default">You are here</span><?php } ?>
                    <?php if ($b->status === 'closed') { ?><span class="label label-danger">Closed</span><?php } ?>
                    <br><small class="text-muted"><?= esc(implode(' · ', array_filter([$b->address, $b->city, $b->shop_code === '' ? '' : 'same shop as ' . ($names[$b->shop_code] ?? $b->shop_code),
                        $b->print_code === '' ? '' : 'prints at ' . ($names[$b->print_code] ?? $b->print_code)]))) ?></small>
                </td>
                <td><?= esc($b->manager) ?><br><small class="text-muted"><?= esc($b->phone) ?></small></td>
                <?php if ($is_hq) { ?>
                    <td class="text-right"><?= (int) ($day->sales ?? 0) ?></td>
                    <td class="text-right"><?= to_currency((string) ($day->total ?? 0)) ?></td>
                    <td class="text-right"><?= $b->shop_code === '' ? to_currency((string) ($value[(int) $b->id] ?? 0)) : '<span class="text-muted">shared</span>' ?></td>
                    <td><?= view('branches/last_seen', ['branch' => $b]) ?><?php if (($waiting[(int) $b->id] ?? 0) > 0) { ?><br><small class="text-warning"><?= $waiting[(int) $b->id] ?> messages waiting for it</small><?php } ?></td>
                <?php } ?>
                <td class="text-right">
                    <?php if ($role !== 'branch') { ?><a class="btn btn-default btn-sm" href="<?= base_url('branches/edit/' . $b->id) ?>">Edit</a><?php } ?>
                </td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
</div>
<?php } ?>
<?= view('partial/footer') ?>
