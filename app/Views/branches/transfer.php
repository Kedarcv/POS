<?php
/**
 * @var object                     $transfer
 * @var list<array<string, mixed>> $items
 * @var array<string, string>      $names
 * @var bool                       $is_ours
 * @var array<int, string>         $locations
 */
$status = ['sent' => 'On the way', 'received' => 'Received', 'declined' => 'Declined, stock returned to the sender'][$transfer->status] ?? $transfer->status;
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<h3 style="margin-top:0;"><?= esc($transfer->reference) ?> <small><?= esc($names[$transfer->from_code] ?? $transfer->from_code) ?> to <?= esc($names[$transfer->to_code] ?? $transfer->to_code) ?></small></h3>
<p>
    <strong><?= esc($status) ?>.</strong> Sent by <?= esc($transfer->sent_by) ?> on <?= esc(to_datetime(strtotime($transfer->sent_at))) ?>.
    <?php if ($transfer->received_at !== null) { ?>Answered by <?= esc((string) $transfer->received_by) ?> on <?= esc(to_datetime(strtotime($transfer->received_at))) ?>.<?php } ?>
    <?php if ($transfer->note !== '') { ?><br>Note: <?= esc($transfer->note) ?><?php } ?>
</p>
<?php if ($is_ours) { ?><?= form_open('branches/transfers/' . $transfer->uuid) ?><?php } ?>
<div class="panel panel-default table-responsive">
    <table class="table" style="margin:0;">
        <thead><tr><th>Item</th><th class="text-right">Sent</th><th class="text-right" style="width:180px;"><?= $is_ours ? 'Arrived' : 'Received' ?></th></tr></thead>
        <tbody>
        <?php foreach ($items as $line => $item) {
            $short = $item['received'] !== null && (float) $item['received'] < (float) $item['quantity']; ?>
            <tr class="<?= $short ? 'warning' : '' ?>">
                <td><?= esc($item['name']) ?> <span class="text-muted"><?= esc((string) $item['item_number']) ?></span></td>
                <td class="text-right"><?= to_exact_quantity((string) $item['quantity']) ?></td>
                <td class="text-right">
                    <?php if ($is_ours) { ?>
                        <input class="form-control text-right" name="received[<?= $line ?>]" inputmode="decimal" aria-label="Arrived: <?= esc($item['name'], 'attr') ?>" value="<?= esc((string) (old('received', [], false)[$line] ?? to_exact_quantity((string) $item['quantity'])), 'attr') ?>">
                    <?php } else { ?>
                        <?= $item['received'] === null ? '–' : to_exact_quantity((string) $item['received']) . ($short ? ' (short)' : '') ?>
                    <?php } ?>
                </td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
</div>
<?php if ($is_ours) { ?>
    <div class="form-inline">
        <label for="location">Put on</label>
        <select class="form-control" id="location" name="location"><?php foreach ($locations as $id => $name) { ?><option value="<?= $id ?>"><?= esc($name) ?></option><?php } ?></select>
        <button class="btn btn-success" name="answer" value="receive">Receive stock</button>
        <button class="btn btn-default" name="answer" value="decline" onclick="return confirm('Send all of it back? The sender gets the stock back on their shelf.');">Decline all</button>
    </div>
    <p class="help-block">Count what arrived. Anything missing shows as short for both branches.</p>
    <?= form_close() ?>
<?php } ?>
<?= view('partial/footer') ?>
