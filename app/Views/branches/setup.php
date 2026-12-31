<?php
/**
 * @var string                                                  $role
 * @var object|null                                             $self
 * @var string                                                  $address
 * @var bool                                                    $catalogue
 * @var string                                                  $timezone
 * @var int                                                     $waiting
 * @var int                                                     $failed
 * @var int|null                                                $last_beat
 * @var list<object>                                            $log
 * @var array{main:string,waiting:bool,copied_at:int}|null      $shop
 * @var array<string, string>                                   $names
 * @var int                                                     $trouble   messages that could not be applied
 * @var array{worker:bool,pending:int,last_ok:int,error:string} $health
 */
$when = static fn (?int $time): string => $time === null || $time === 0 ? 'never' : esc(to_datetime($time));
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>
<?php if ($join !== null) { ?><?= view('branches/joining', ['join' => $join]) ?><?php } ?>

<?php if ($role === 'off') { ?>
<h3 style="margin-top:0;">What is this install?</h3>
<div class="row">
    <div class="col-md-6">
        <div class="panel panel-primary">
            <div class="panel-heading">This is a branch</div>
            <div class="panel-body">
                <p>It sends its sales and stock to head office. The till keeps working without internet and catches up later.</p>
                <?= form_open('branches/setup') ?>
                    <input type="hidden" name="role" value="branch">
                    <?= view('branches/connection_fields', ['address' => $address, 'catalogue' => $catalogue, 'connected' => false]) ?>
                    <button class="btn btn-primary">Connect</button>
                <?= form_close() ?>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="panel panel-default">
            <div class="panel-heading">This is head office</div>
            <div class="panel-body">
                <p>Branches send their records here, so it has to run on a server they can reach over the internet or your own network. Only one install can be head office.</p>
                <?= form_open('branches/setup') ?>
                    <input type="hidden" name="role" value="hq">
                    <?php if ($self === null) { ?>
                        <div class="form-group"><label for="hq_name">Name of this shop</label><input class="form-control" id="hq_name" name="name" maxlength="120" value="<?= esc((string) old('name', 'Head office', false), 'attr') ?>" required></div>
                        <div class="form-group"><label for="hq_code">Short code</label><input class="form-control" id="hq_code" name="code" maxlength="8" value="<?= esc((string) old('code', 'HQ', false), 'attr') ?>" required></div>
                    <?php } ?>
                    <button class="btn btn-default">Make this head office</button>
                <?= form_close() ?>
            </div>
        </div>
    </div>
</div>
<?php } else { ?>
<div class="row">
    <div class="col-md-5">
        <div class="panel panel-default">
            <div class="panel-heading"><?= $role === 'hq' ? 'This is head office' : 'Connected as ' . esc((string) $self?->name) ?></div>
            <table class="table" style="margin:0;"><tbody>
                <tr><th>Last successful sync</th><td><?= $when($health['last_ok']) ?></td></tr>
                <tr><th>Waiting to be sent</th><td><?= $health['pending'] ?> records</td></tr>
                <tr><th>Background worker</th><td><?= $health['worker'] ? '<span class="text-success">Running</span>' : '<span class="text-danger">Not running</span>, last seen ' . $when($last_beat) ?></td></tr>
                <tr><th>Time zone</th><td><?= esc($timezone) ?><br><small class="text-muted">Every branch should use the same one, or sales land on the wrong day in the reports. Change it under Configuration, Locale.</small></td></tr>
                <?php if ($self !== null && $self->print_code !== '') { ?><tr><th>Print jobs go to</th><td><?= esc($names[$self->print_code] ?? $self->print_code) ?></td></tr><?php } ?>
                <?php if ($shop !== null) { ?><tr><th>Stock</th><td>
                    <?php if ($shop['main'] === $self?->code) { ?>
                        Shared with the other computers in this shop. This is the main one.
                    <?php } elseif ($shop['waiting']) { ?>
                        <span class="text-warning">Waiting for the stock of <?= esc($names[$shop['main']] ?? $shop['main']) ?>.</span> That computer has to be on and connected.
                    <?php } else { ?>
                        Shared with <?= esc($names[$shop['main']] ?? $shop['main']) ?>, copied <?= $when($shop['copied_at']) ?>
                    <?php } ?>
                </td></tr><?php } ?>
                <?php if ($health['error'] !== '') { ?><tr class="warning"><th>Last problem</th><td><?= esc($health['error']) ?></td></tr><?php } ?>
            </tbody></table>
            <div class="panel-body">
                <?php if (! $health['worker']) { ?>
                    <p>The desktop app starts the worker itself. On a server, keep <code>php spark sync:worker</code> running.</p>
                <?php } ?>
                <?= form_open('branches/sync', ['style' => 'display:inline-block;']) ?><button class="btn btn-primary"><span class="glyphicon glyphicon-refresh"></span> Sync now</button><?= form_close() ?>
                <?php if ($shop !== null && $shop['main'] !== $self?->code && ! $shop['waiting']) { ?>
                    <?= form_open('branches/copy_stock', ['style' => 'display:inline-block;', 'onsubmit' => "return confirm('Replace the quantities here with those of the main computer? Use this when the two do not agree.');"]) ?><button class="btn btn-default">Copy stock again</button><?= form_close() ?>
                <?php } ?>
                <?= form_open('branches/setup', ['style' => 'display:inline-block;', 'onsubmit' => "return confirm('Stop syncing? Changes are kept and sent when you connect again.');"]) ?>
                    <input type="hidden" name="role" value="off"><button class="btn btn-default">Disconnect</button>
                <?= form_close() ?>
            </div>
        </div>
        <?php if ($role === 'branch') { ?>
        <div class="panel panel-default">
            <div class="panel-heading">Change connection</div>
            <div class="panel-body">
                <?= form_open('branches/setup') ?>
                    <input type="hidden" name="role" value="branch">
                    <?= view('branches/connection_fields', ['address' => $address, 'catalogue' => $catalogue, 'connected' => true]) ?>
                    <button class="btn btn-default">Save</button>
                <?= form_close() ?>
            </div>
        </div>
        <?php } ?>
    </div>
    <div class="col-md-7">
        <div class="panel panel-default"><div class="panel-heading">Sync history</div><?= view('branches/log', ['log' => $log]) ?></div>
    </div>
</div>
<?php } ?>

<?php if ($trouble > 0) { ?>
<div class="alert alert-warning">
    <?= $trouble ?> messages from other computers could not be applied here. Everything else went on.
    <?= form_open('branches/retry', ['style' => 'display:inline-block;margin-left:8px;']) ?><button class="btn btn-default btn-sm">Try them again</button><?= form_close() ?>
</div>
<?php } ?>
<?php if ($waiting + $failed > 0) { ?>
<div class="panel panel-default"><div class="panel-body">
    <?= $waiting ?> WhatsApp messages and ERP updates are waiting, <?= $failed ?> failed.
    <?php if ($failed > 0) { ?><?= form_open('branches/retry', ['style' => 'display:inline-block;margin-left:8px;']) ?><button class="btn btn-default btn-sm">Try the failed ones again</button><?= form_close() ?><?php } ?>
</div></div>
<?php } ?>
<?= view('partial/footer') ?>
