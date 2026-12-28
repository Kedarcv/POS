<?php
/**
 * ZIMRA fiscal receipts: what is happening today, what needs attention, and
 * (for people with access to Settings) the device itself.
 *
 * @var object $settings
 * @var array $zimra
 * @var array $taxes
 * @var bool $registered
 * @var bool $can_set_up
 * @var object|null $day
 * @var array $recent_days
 * @var array $recent_receipts
 * @var array $waiting
 * @var int $unsent
 * @var array $problems
 * @var bool $worker_running
 */
$live = $settings->environment === 'production';
$statusLabels = [
    'WAITING'   => ['warning', 'Waiting'],
    'ISSUED'    => ['info', 'To be sent'],
    'SUBMITTED' => ['success', 'Sent'],
    'SKIPPED'   => ['default', 'Not needed'],
];
$dayLabels = ['OPEN' => 'Open', 'CLOSING' => 'Closing', 'CLOSE_FAILED' => 'Not closed yet', 'CLOSED' => 'Closed'];
?>
<?= view('partial/header') ?>

<h3>ZIMRA fiscal receipts
    <?php if ($registered) { ?>
        <span class="label label-<?= $live ? 'danger' : 'default' ?>"><?= $live ? 'LIVE' : 'Test system' ?></span>
        <span class="label label-<?= $settings->enabled ? 'success' : 'warning' ?>"><?= $settings->enabled ? 'On' : 'Off' ?></span>
    <?php } ?>
</h3>

<?php foreach (['success' => 'success', 'error' => 'danger'] as $key => $class) { ?>
    <?php if (session($key)) { ?><div class="alert alert-<?= $class ?>" role="alert"><?= esc(session($key)) ?></div><?php } ?>
<?php } ?>
<?php if ($settings->enabled && $settings->last_error && ! session('error')) { ?>
    <div class="alert alert-warning">Last problem: <?= esc($settings->last_error) ?></div>
<?php } ?>
<?php if ($settings->enabled && ! $worker_running) { ?>
    <div class="alert alert-warning">The background worker is not running. Receipts are only sent when a sale is made, and the day must be closed by hand.</div>
<?php } ?>

<?php if ($registered) { ?>
<div class="row">
    <div class="col-md-6">
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Today</strong></div>
            <div class="panel-body">
                <?php if ($day !== null) { ?>
                    <p>Fiscal day <strong><?= esc($day->fiscal_day_no) ?></strong>: <?= $dayLabels[$day->status] ?? esc($day->status) ?>,
                        opened <?= esc($day->opened_at) ?>, <strong><?= (int) $day->last_receipt_counter ?></strong> receipts.</p>
                    <?php if ($can_set_up || $settings->enabled) { ?>
                        <?= form_open('zimra/close_day', ['style' => 'display:inline']) ?>
                        <button class="btn btn-default" onclick="return confirm('Close the fiscal day now? The next sale opens a new one.')">Close fiscal day</button>
                        <?= form_close() ?>
                    <?php } ?>
                <?php } else { ?>
                    <p>No fiscal day is open. The first sale opens one by itself.</p>
                    <?php if ($settings->enabled) { ?>
                        <?= form_open('zimra/open_day', ['style' => 'display:inline']) ?>
                        <button class="btn btn-default">Open fiscal day</button>
                        <?= form_close() ?>
                    <?php } ?>
                <?php } ?>
                <?php if ($settings->enabled) { ?>
                    <?= form_open('zimra/retry_pending', ['style' => 'display:inline']) ?>
                    <button class="btn btn-default">Send now</button>
                    <?= form_close() ?>
                <?php } ?>
                <p style="margin-top: 10px;">
                    To be sent: <strong><?= (int) $unsent ?></strong> · Need attention: <strong><?= count($waiting) + count($problems) ?></strong>
                    · Last contact: <?= esc($settings->last_contact_at ?? 'never') ?>
                </p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="panel panel-default">
            <div class="panel-heading"><strong>On record at ZIMRA</strong></div>
            <div class="panel-body">
                <strong><?= esc($zimra['taxPayerName'] ?? '') ?></strong>, <?= esc($zimra['deviceBranchName'] ?? '') ?><br>
                TIN <?= esc($zimra['taxPayerTIN'] ?? '') ?> · <?= empty($zimra['vatNumber']) ? 'Not registered for VAT' : 'VAT ' . esc($zimra['vatNumber']) ?><br>
                Device <?= esc($settings->device_id) ?>, serial <?= esc($settings->device_serial_no) ?>,
                <?= esc($settings->device_model_name . ' ' . $settings->device_model_version) ?><br>
                Taxes: <?= esc(implode(', ', array_map(static fn (array $t): string => $t['taxName'] . (isset($t['taxPercent']) ? " ({$t['taxPercent']}%)" : ''), $taxes))) ?>
                <?php if ($can_set_up) { ?>
                    <?= form_open('zimra/refresh', ['style' => 'margin-top:10px']) ?>
                    <button class="btn btn-default btn-sm">Test connection and refresh</button>
                    <?= form_close() ?>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<?php if ($waiting !== [] || $problems !== []) { ?>
<div class="panel panel-warning">
    <div class="panel-heading"><strong>Need attention</strong></div>
    <table class="table">
        <thead><tr><th>Sale</th><th>Amount</th><th>What to do</th><th></th></tr></thead>
        <tbody>
            <?php foreach (array_merge($waiting, $problems) as $receipt) { ?>
                <tr>
                    <td><a href="<?= site_url('sales/receipt/' . (int) $receipt->sale_id) ?>">POS <?= (int) $receipt->sale_id ?></a></td>
                    <td><?= to_currency((float) $receipt->sale_total) ?></td>
                    <td><?= esc($receipt->error_message ?? 'Waiting for its turn.') ?></td>
                    <td>
                        <?php if ($receipt->status === 'WAITING' && $receipt->sale_total < 0) { ?>
                            <?= form_open('zimra/original_sale', ['class' => 'form-inline']) ?>
                            <input type="hidden" name="sale_id" value="<?= (int) $receipt->sale_id ?>">
                            <input name="original_sale_id" class="form-control input-sm" aria-label="Original receipt number" placeholder="Original receipt, e.g. POS 12" required>
                            <button class="btn btn-primary btn-sm">Save</button>
                            <?= form_close() ?>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
</div>
<?php } ?>
<?php } ?>

<?php if ($can_set_up && $registered) { ?>
<div class="panel panel-default">
    <div class="panel-heading"><strong>Settings</strong></div>
    <div class="panel-body">
        <?= form_open('zimra/save_settings') ?>
        <div class="checkbox"><label><input type="checkbox" name="enabled" value="1" <?= $settings->enabled ? 'checked' : '' ?>>
            <strong>Give every sale and return a ZIMRA fiscal receipt</strong></label></div>
        <div class="row">
            <div class="form-group col-sm-3">
                <label for="untaxed_tax_id">Items without tax are</label>
                <select id="untaxed_tax_id" name="untaxed_tax_id" class="form-control">
                    <option value="">Choose…</option>
                    <?php foreach ($taxes as $tax) { ?>
                        <?php if (empty($tax['taxPercent'])) { ?>
                            <option value="<?= (int) $tax['taxID'] ?>" <?= (int) $settings->untaxed_tax_id === (int) $tax['taxID'] ? 'selected' : '' ?>><?= esc($tax['taxName']) ?></option>
                        <?php } ?>
                    <?php } ?>
                </select>
            </div>
            <div class="form-group col-sm-3">
                <label for="default_hs_code">HS code for items without one</label>
                <input id="default_hs_code" name="default_hs_code" class="form-control" inputmode="numeric" maxlength="8" value="<?= esc($settings->default_hs_code) ?>" placeholder="8 digits">
            </div>
            <div class="form-group col-sm-3">
                <label for="day_close_time">Close the fiscal day at</label>
                <input id="day_close_time" name="day_close_time" type="time" class="form-control" value="<?= esc($settings->day_close_time) ?>" required>
            </div>
            <div class="form-group col-sm-3">
                <label for="default_currency">Prices are in</label>
                <select id="default_currency" name="default_currency" class="form-control">
                    <?php foreach (['USD', 'ZWG'] as $currency) { ?>
                        <option <?= $settings->default_currency === $currency ? 'selected' : '' ?>><?= $currency ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>
        <button class="btn btn-primary">Save</button>
        <?= form_close() ?>
    </div>
</div>
<?php } ?>

<?php if ($can_set_up) { ?>
<details class="panel panel-default" <?= $registered ? '' : 'open' ?>>
    <summary class="panel-heading" style="cursor: pointer;"><strong><?= $registered ? 'Change the device' : 'Set up the device' ?></strong></summary>
    <div class="panel-body">
        <p><strong>Every till needs its own device from ZIMRA.</strong> Two systems on one device break the receipt numbering.</p>
        <div class="row">
            <?php foreach (['register_device', 'use_certificate'] as $form) { ?>
                <div class="col-md-6">
                    <h4><?= $form === 'register_device' ? 'New device' : 'I already have a certificate' ?></h4>
                    <?= form_open_multipart("zimra/{$form}") ?>
                    <?php if ($form === 'register_device') { ?>
                        <div class="form-group"><label for="device_id">Device ID</label><input id="device_id" name="device_id" type="number" min="1" class="form-control" required></div>
                        <div class="form-group"><label for="device_serial_no">Serial number</label><input id="device_serial_no" name="device_serial_no" maxlength="20" class="form-control" required></div>
                        <div class="form-group"><label for="activation_key">Activation key</label><input id="activation_key" name="activation_key" maxlength="8" class="form-control" autocomplete="off" required></div>
                    <?php } else { ?>
                        <div class="form-group"><label for="certificate">Certificate (.pem)</label><input id="certificate" name="certificate" type="file" required></div>
                        <div class="form-group"><label for="private_key">Private key (.pem)</label><input id="private_key" name="private_key" type="file" required></div>
                        <p class="help-block">The key is stored encrypted. Delete the files from this computer afterwards, and keep a copy somewhere safe.</p>
                    <?php } ?>
                    <div class="row">
                        <div class="form-group col-xs-6"><label for="<?= $form ?>_model">Model name</label><input id="<?= $form ?>_model" name="device_model_name" class="form-control" value="<?= esc($settings->device_model_name ?: 'Server') ?>" required></div>
                        <div class="form-group col-xs-6"><label for="<?= $form ?>_version">Model version</label><input id="<?= $form ?>_version" name="device_model_version" class="form-control" value="<?= esc($settings->device_model_version ?: 'v1') ?>" required></div>
                    </div>
                    <div class="row">
                        <div class="form-group col-xs-6"><label for="<?= $form ?>_environment">ZIMRA system</label>
                            <select id="<?= $form ?>_environment" name="environment" class="form-control">
                                <option value="production">Live (real tax records)</option>
                                <option value="test">Test (nothing counts)</option>
                            </select></div>
                        <div class="form-group col-xs-6"><label for="<?= $form ?>_confirm">For live, type LIVE</label><input id="<?= $form ?>_confirm" name="confirm_live" class="form-control" autocomplete="off"></div>
                    </div>
                    <button class="btn btn-primary"><?= $form === 'register_device' ? 'Register with ZIMRA' : 'Use this certificate' ?></button>
                    <?= form_close() ?>
                </div>
            <?php } ?>
        </div>
    </div>
</details>
<?php } elseif (! $registered) { ?>
    <div class="alert alert-info">ZIMRA fiscal receipts are not set up. Ask someone with access to Settings.</div>
<?php } ?>

<p>What gets a fiscal receipt: <a href="<?= site_url('items/fiscal') ?>">choose the categories</a>, or set it on an item or at the till.</p>
<?php if ($left_off !== []) { ?>
<details class="panel panel-default">
    <summary class="panel-heading" style="cursor: pointer;"><strong>Left off fiscal receipts</strong> (latest <?= count($left_off) ?>)</summary>
    <table class="table table-condensed">
        <thead><tr><th>Sale</th><th>Time</th><th>Item</th><th>Category</th><th class="text-right">Amount</th><th>Cashier</th><th>Why</th></tr></thead>
        <tbody>
            <?php foreach ($left_off as $line) { ?>
                <tr>
                    <td><a href="<?= site_url('sales/receipt/' . (int) $line->sale_id) ?>">POS <?= (int) $line->sale_id ?></a></td>
                    <td><?= esc($line->sale_time) ?></td>
                    <td><?= esc($line->name) ?></td>
                    <td><?= esc($line->category) ?></td>
                    <td class="text-right"><?= to_currency((float) $line->amount) ?></td>
                    <td><?= esc(trim($line->first_name . ' ' . $line->last_name)) ?></td>
                    <td><?= $line->fiscal_by_hand ? 'Chosen at the till' : 'Item or category setting' ?></td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
</details>
<?php } ?>

<?php if ($registered) { ?>
<div class="row">
    <div class="col-md-8">
        <h4>Latest receipts</h4>
        <table class="table table-condensed">
            <thead><tr><th>Sale</th><th>Type</th><th>Number</th><th>Day</th><th>Amount</th><th>Verification code</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($recent_receipts as $receipt) { ?>
                    <tr>
                        <td><a href="<?= site_url('sales/receipt/' . (int) $receipt->sale_id) ?>">POS <?= (int) $receipt->sale_id ?></a></td>
                        <td><?= $receipt->receipt_type === 'CreditNote' ? 'Return' : 'Sale' ?></td>
                        <td><?= esc($receipt->receipt_global_no ?? '-') ?></td>
                        <td><?= $receipt->fiscal_day_no ? (int) $receipt->fiscal_day_no : '-' ?></td>
                        <td><?= to_currency((float) $receipt->sale_total) ?></td>
                        <td><?= esc($receipt->verification_code ? implode('-', str_split($receipt->verification_code, 4)) : '-') ?></td>
                        <td><span class="label label-<?= $statusLabels[$receipt->status][0] ?? 'default' ?>"><?= $statusLabels[$receipt->status][1] ?? esc($receipt->status) ?></span></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <div class="col-md-4">
        <h4>Fiscal days</h4>
        <table class="table table-condensed">
            <thead><tr><th>Day</th><th>Opened</th><th>Receipts</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($recent_days as $row) { ?>
                    <tr><td><?= (int) $row->fiscal_day_no ?></td><td><?= esc($row->opened_at) ?></td><td><?= (int) $row->last_receipt_counter ?></td><td><?= $dayLabels[$row->status] ?? esc($row->status) ?></td></tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php } ?>

<?= view('partial/footer') ?>
