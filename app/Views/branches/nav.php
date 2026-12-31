<?php
/**
 * Tabs, sync status and the last message, at the top of every branch page.
 *
 * @var string                                                  $tab
 * @var string                                                  $role
 * @var string                                                  $title
 * @var array{state:string}|null                                $join
 * @var array{worker:bool,pending:int,last_ok:int,error:string} $health
 */
$tabs = ['index' => ['branches', 'Branches', 'home']];
if ($role === 'hq') {
    $tabs += [
        'reports' => ['branches/reports', 'Sales', 'stats'],
        'stock'   => ['branches/stock', 'Stock', 'th'],
        'records'  => ['branches/records', 'Other records', 'list-alt'],
        'webhooks' => ['branches/webhooks', 'Webhooks', 'send'],
    ];
}
$tabs += [
    'transfers' => ['branches/transfers', 'Stock transfers', 'transfer'],
    'setup'     => ['branches/setup', 'Connection', 'cog'],
];
$active = ['form' => 'index', 'view' => 'index', 'transfer' => 'transfers', 'transfer_form' => 'transfers'][$tab] ?? $tab;

[$style, $text] = match (true) {
    $join !== null && $role === 'off' => ['info', $join['state'] === 'refused' ? 'Refused by the server' : 'Connecting to the server'],
    $role === 'off'         => ['default', 'Not connected'],
    $health['error'] !== '' => ['warning', 'Cannot sync, ' . $health['pending'] . ' waiting'],
    ! $health['worker']     => ['warning', 'Background worker is not running'],
    $health['pending'] > 0  => ['info', 'Syncing, ' . $health['pending'] . ' waiting'],
    default                 => ['success', 'Up to date'],
};
?>
<ul class="nav nav-tabs" style="margin-bottom:14px;">
    <?php foreach ($tabs as $key => [$path, $label, $icon]) { ?>
        <li <?= $key === $active ? 'class="active"' : '' ?>><a href="<?= base_url($path) ?>"><span class="glyphicon glyphicon-<?= $icon ?>"></span> <?= $label ?></a></li>
    <?php } ?>
    <li class="pull-right"><a href="<?= base_url('branches/setup') ?>"><span class="label label-<?= $style ?>" style="font-size:13px;"><?= esc($text) ?></span></a></li>
</ul>
<?= view('partial/flash') ?>
