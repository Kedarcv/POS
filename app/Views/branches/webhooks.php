<?php
/**
 * @var string       $role
 * @var list<object> $hooks
 * @var string|null  $secret
 */
use App\Libraries\Webhooks;

?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<?php if ($role !== 'hq') { ?>
    <div class="alert alert-info">Webhooks are sent by the head office server, for all branches together. Set them up there.</div>
<?php } else { ?>
<p>Tell another system, such as your ERP or website, as soon as something happens in any shop.</p>
<?php if (! empty($secret)) { ?>
    <div class="alert alert-success">
        <strong>Signing secret.</strong> Copy it now: it is not shown again. The other system uses it to check that a call really comes from here.
        <input class="form-control" readonly value="<?= esc($secret, 'attr') ?>" aria-label="Signing secret" onclick="this.select()" style="font-family:monospace;margin-top:8px;">
    </div>
<?php } ?>

<div class="panel panel-default table-responsive">
    <table class="table" style="margin:0;">
        <thead><tr><th>Send to</th><th>Events</th><th>State</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($hooks as $hook) { ?>
            <tr>
                <td><strong><?= esc($hook->name) ?></strong><br><small class="text-muted" style="word-break:break-all;"><?= esc($hook->url) ?></small></td>
                <td><?= esc(implode(', ', array_map(static fn (string $e): string => Webhooks::EVENTS[$e] ?? $e, explode(',', $hook->events)))) ?></td>
                <td>
                    <?php if ($hook->last_error !== '') { ?>
                        <span class="label label-warning">Not answering</span> <?= (int) $hook->waiting ?> waiting<br><small><?= esc($hook->last_error) ?></small>
                    <?php } else { ?>
                        <span class="label label-success">Working</span><?= (int) $hook->waiting > 0 ? ' ' . (int) $hook->waiting . ' waiting' : '' ?>
                        <br><small class="text-muted"><?= $hook->last_sent_at === null ? 'Nothing sent yet' : 'Last sent ' . esc(to_datetime(strtotime($hook->last_sent_at))) ?></small>
                    <?php } ?>
                </td>
                <td class="text-right" style="white-space:nowrap;">
                    <?= form_open('branches/webhooks/test/' . $hook->id, ['style' => 'display:inline-block;']) ?><button class="btn btn-default btn-sm">Send a test</button><?= form_close() ?>
                    <?= form_open('branches/webhooks/delete/' . $hook->id, ['style' => 'display:inline-block;', 'onsubmit' => "return confirm('Stop sending to this address? Events still waiting for it are dropped.');"]) ?><button class="btn btn-default btn-sm">Remove</button><?= form_close() ?>
                </td>
            </tr>
        <?php } ?>
        <?php if ($hooks === []) { ?><tr><td colspan="4" class="text-center text-muted" style="padding:30px;">No webhooks yet.</td></tr><?php } ?>
        </tbody>
    </table>
</div>

<div class="panel panel-default" style="max-width:760px;">
    <div class="panel-heading">Add a webhook</div>
    <div class="panel-body">
        <?= form_open('branches/webhooks') ?>
            <div class="form-group"><label for="hook_name">Name</label><input class="form-control" id="hook_name" name="name" maxlength="150" value="<?= esc((string) old('name', '', false), 'attr') ?>" required></div>
            <div class="form-group"><label for="hook_url">Address</label><input class="form-control" id="hook_url" name="url" type="url" maxlength="500" placeholder="https://" value="<?= esc((string) old('url', '', false), 'attr') ?>" required></div>
            <fieldset class="form-group"><legend style="font-size:14px;font-weight:bold;border:0;margin:0;">Send</legend>
                <?php foreach (Webhooks::EVENTS as $event => $label) { ?>
                    <label class="checkbox-inline" style="margin-left:0;margin-right:14px;"><input type="checkbox" name="events[]" value="<?= $event ?>" <?= in_array($event, (array) old('events', ['sale', 'print_job', 'stock'], false), true) ? 'checked' : '' ?>> <?= $label ?></label>
                <?php } ?>
            </fieldset>
            <button class="btn btn-primary">Add webhook</button>
        <?= form_close() ?>
    </div>
</div>
<?php } ?>
<?= view('partial/footer') ?>
