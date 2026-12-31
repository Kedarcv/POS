<?php
/**
 * Start a stock count, or go back to one that is still open.
 *
 * @var list<object>       $counts
 * @var array<int, string> $places
 */

use App\Libraries\Stock_counter;

$badges = ['open' => ['warning', 'Open'], 'done' => ['success', 'Done'], 'cancelled' => ['default', 'Thrown away']];
$modes  = Stock_counter::MODES;
if (count($places) < 2) {
    unset($modes[Stock_counter::MOVE]);
}
?>
<?= view('partial/header') ?>
<h3 style="margin-top:0;"><span class="glyphicon glyphicon-barcode"></span> Scan stock</h3>
<?= view('partial/flash') ?>
<div class="row">
    <div class="col-md-4">
        <div class="panel panel-primary">
            <div class="panel-heading"><strong>Start</strong></div>
            <div class="panel-body">
                <?= form_open('stock_counts/start') ?>
                    <?php foreach ($modes as $mode => $label): ?>
                        <div class="radio"><label><input type="radio" name="mode" value="<?= $mode ?>" <?= $mode === Stock_counter::COUNT ? 'checked' : '' ?>> <?= $label ?></label></div>
                    <?php endforeach; ?>
                    <div class="form-group">
                        <label for="location_id">Where</label>
                        <?= form_dropdown('location_id', $places, '', ['id' => 'location_id', 'class' => 'form-control']) ?>
                    </div>
                    <div class="form-group" id="to_place" hidden>
                        <label for="to_location_id">Move to</label>
                        <?= form_dropdown('to_location_id', $places, '', ['id' => 'to_location_id', 'class' => 'form-control']) ?>
                    </div>
                    <div class="form-group">
                        <label for="note">Note (optional)</label>
                        <input type="text" name="note" id="note" class="form-control" maxlength="255" placeholder="For example: shelf 3">
                    </div>
                    <button type="submit" class="btn btn-primary btn-block btn-lg">Start scanning</button>
                <?= form_close() ?>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Lists</strong></div>
            <?php if ($counts === []): ?>
                <div class="panel-body text-muted">Nothing yet.</div>
            <?php else: ?>
                <div class="table-responsive"><table class="table" style="margin-bottom:0;">
                    <thead><tr><th>No.</th><th>What</th><th>Where</th><th>Started</th><th class="text-right">Items</th><th></th></tr></thead>
                    <?php foreach ($counts as $count): ?>
                        <tr>
                            <td><a href="<?= base_url('stock_counts/list/' . (int) $count->id) ?>"><?= (int) $count->id ?></a></td>
                            <td><?= Stock_counter::MODES[$count->mode] ?><?= $count->note === '' ? '' : '<br><small class="text-muted">' . esc($count->note) . '</small>' ?></td>
                            <td><?= esc($count->location_name) ?><?= $count->to_location_name === null ? '' : ' → ' . esc($count->to_location_name) ?></td>
                            <td><?= to_datetime(strtotime($count->started_at)) ?><br><small class="text-muted"><?= esc($count->started_by_name) ?></small></td>
                            <td class="text-right"><?= (int) $count->items ?></td>
                            <td class="text-right">
                                <?php if ($count->status === 'open'): ?>
                                    <a class="btn btn-warning btn-sm" href="<?= base_url('stock_counts/list/' . (int) $count->id) ?>">Continue</a>
                                <?php else: ?>
                                    <span class="label label-<?= $badges[$count->status][0] ?>"><?= $badges[$count->status][1] ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table></div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
(function ($) {
    function show() { $('#to_place').prop('hidden', $('input[name=mode]:checked').val() !== 'move'); }
    $('input[name=mode]').on('change', show);
    $('#to_location_id option:nth-child(2)').prop('selected', true);
    show();
})(jQuery);
</script>
<?= view('partial/footer') ?>
