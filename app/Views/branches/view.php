<?php
/**
 * @var string       $role
 * @var object       $branch
 * @var object|null  $today
 * @var object|null  $month
 * @var float        $value
 * @var list<object> $sales
 * @var list<object> $log
 * @var string|null  $key
 */
$details = ['Address' => implode(', ', array_filter([$branch->address, $branch->city])), 'Manager' => $branch->manager, 'Phone' => $branch->phone,
    'Email'           => $branch->email, 'Opening hours' => $branch->opening_hours, 'Notes' => (string) $branch->notes, 'POS version' => (string) $branch->app_version];
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<div class="clearfix" style="margin-bottom:12px;">
    <h3 class="pull-left" style="margin:0;"><?= esc($branch->name) ?> <small><?= esc($branch->code) ?></small>
        <?php if ($branch->status === 'closed') { ?><span class="label label-danger">Closed</span><?php } ?></h3>
    <?php if ($role !== 'branch') { ?><a class="btn btn-default pull-right" href="<?= base_url('branches/edit/' . $branch->id) ?>">Edit details</a><?php } ?>
</div>

<?php if (! empty($key)) { ?>
    <div class="alert alert-success">
        <strong>Connection key for <?= esc($branch->name) ?>.</strong> Copy it now: it is not shown again.
        <div class="input-group" style="margin:10px 0;">
            <input id="branch_key" class="form-control" readonly value="<?= esc($key, 'attr') ?>" aria-label="Connection key" style="font-family:monospace;">
            <span class="input-group-btn"><button type="button" class="btn btn-primary" id="copy_key">Copy</button></span>
        </div>
        On the computer at the branch, open <strong>Branches &rsaquo; Connection</strong>, choose <strong>This is a branch</strong>, and enter this key with the address <strong><?= esc(rtrim(base_url(), '/')) ?></strong>.
    </div>
    <script>
        document.getElementById('copy_key').addEventListener('click', function() {
            document.getElementById('branch_key').select();
            document.execCommand('copy');
            this.textContent = 'Copied';
        });
    </script>
<?php } ?>

<div class="row">
    <div class="col-md-5">
        <div class="panel panel-default">
            <div class="panel-heading">Details</div>
            <table class="table" style="margin:0;"><tbody>
                <?php foreach ($details as $label => $text) {
                    if (trim($text) !== '') { ?>
                        <tr><th style="width:130px;"><?= $label ?></th><td><?= nl2br(esc($text)) ?></td></tr>
                    <?php }
                    } ?>
                <?php if ($role === 'hq') { ?><tr><th>Last heard from</th><td><?= view('branches/last_seen', ['branch' => $branch]) ?></td></tr><?php } ?>
            </tbody></table>
        </div>
        <?php if ($role === 'hq' && ! $branch->is_self && $branch->status === 'active') { ?>
            <div class="panel panel-default">
                <div class="panel-heading">Connection key</div>
                <div class="panel-body">
                    <p><?= $branch->api_key_hash === null ? 'No key has been made yet.' : 'Made on ' . esc(to_datetime(strtotime($branch->api_key_issued_at))) . '. A new key stops the old one from working.' ?></p>
                    <?= form_open('branches/key/' . $branch->id, $branch->api_key_hash === null ? [] : ['onsubmit' => "return confirm('The branch stops syncing until the new key is entered there. Continue?');"]) ?>
                        <button class="btn btn-default"><?= $branch->api_key_hash === null ? 'Create key' : 'Replace key' ?></button>
                    <?= form_close() ?>
                </div>
            </div>
        <?php } ?>
    </div>
    <?php if ($role === 'hq') { ?>
    <div class="col-md-7">
        <div class="panel panel-default">
            <table class="table" style="margin:0;">
                <thead><tr><th></th><th class="text-right">Today</th><th class="text-right">This month</th></tr></thead>
                <tbody>
                    <tr><th>Sales</th><td class="text-right"><?= (int) ($today->sales ?? 0) ?></td><td class="text-right"><?= (int) ($month->sales ?? 0) ?></td></tr>
                    <tr><th>Taken</th><td class="text-right"><?= to_currency((string) ($today->total ?? 0)) ?></td><td class="text-right"><?= to_currency((string) ($month->total ?? 0)) ?></td></tr>
                    <tr><th>Gross profit</th><td class="text-right"><?= to_currency((string) ($today->profit ?? 0)) ?></td><td class="text-right"><?= to_currency((string) ($month->profit ?? 0)) ?></td></tr>
                    <tr><th>Expenses</th><td class="text-right"><?= to_currency((string) ($today->expenses ?? 0)) ?></td><td class="text-right"><?= to_currency((string) ($month->expenses ?? 0)) ?></td></tr>
                    <tr><th>Stock at cost now</th><td class="text-right" colspan="2"><?= to_currency((string) $value) ?></td></tr>
                </tbody>
            </table>
        </div>
        <div class="panel panel-default">
            <div class="panel-heading">Latest sales</div>
            <?php if ($sales === []) { ?>
                <div class="panel-body text-muted">No sales received yet.</div>
            <?php } else { ?>
            <table class="table table-condensed" style="margin:0;">
                <thead><tr><th>Sale</th><th>When</th><th>Cashier</th><th>Customer</th><th class="text-right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($sales as $sale) { ?>
                    <tr><td>POS <?= (int) $sale->sale_id ?></td><td><?= esc(to_datetime(strtotime($sale->sale_time))) ?></td><td><?= esc($sale->employee_name) ?></td>
                        <td><?= esc($sale->customer_name) ?></td><td class="text-right"><?= to_currency((string) $sale->total) ?></td></tr>
                <?php } ?>
                </tbody>
            </table>
            <?php } ?>
        </div>
        <div class="panel panel-default"><div class="panel-heading">Sync history</div><?= view('branches/log', ['log' => $log]) ?></div>
    </div>
    <?php } ?>
</div>
<?= view('partial/footer') ?>
