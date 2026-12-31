<?php
/**
 * Scan items into a list. Behaviour in public/js/stock_count.js.
 *
 * @var object       $count
 * @var list<object> $lines
 * @var list<object> $not_scanned
 * @var list<string> $categories
 * @var list<object> $suppliers
 */

use App\Libraries\Stock_counter;

$is_open  = $count->status === 'open';
$is_count = $count->mode === Stock_counter::COUNT;
$missing  = array_sum(array_map(static fn (object $item): float => $item->on_hand * $item->cost_price, $not_scanned));
?>
<?= view('partial/header') ?>
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
    <h3 style="margin:0;"><span class="glyphicon glyphicon-barcode"></span> <?= Stock_counter::MODES[$count->mode] ?>: <?= esc($count->location_name) ?><?= $count->to_location_name === null ? '' : ' → ' . esc($count->to_location_name) ?> <small>No. <?= (int) $count->id ?><?= $count->note === '' ? '' : ' · ' . esc($count->note) ?></small></h3>
    <a href="<?= base_url('stock_counts') ?>" class="btn btn-default btn-sm">All lists</a>
</div>
<?= view('partial/flash') ?>

<?php if ($is_open): ?>
<div class="panel panel-primary">
    <div class="panel-body">
        <form id="scan_form" autocomplete="off">
            <label for="scan_text">Scan a barcode, or type a barcode or name and press Enter</label>
            <div class="input-group input-group-lg">
                <span class="input-group-addon"><span class="glyphicon glyphicon-barcode"></span></span>
                <input type="text" id="scan_text" class="form-control" autofocus>
                <span class="input-group-btn"><button type="submit" class="btn btn-primary">Add</button></span>
            </div>
        </form>
        <div id="scan_message" role="status" style="min-height:24px;margin-top:8px;font-size:16px;"></div>
        <div id="scan_choices" class="list-group" style="margin:8px 0 0;" hidden></div>
        <div id="scan_unknown" style="margin-top:8px;" hidden><strong>Not in the system yet:</strong><br></div>
        <button type="button" id="new_item_button" class="btn btn-success" style="margin-top:8px;" <?= $count->mode === Stock_counter::MOVE ? 'hidden' : '' ?>><span class="glyphicon glyphicon-plus"></span> New item</button>
    </div>
</div>

<div class="modal fade" id="new_item_modal" tabindex="-1" role="dialog" aria-labelledby="new_item_title" data-backdrop="static">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="new_item_form" autocomplete="off">
            <div class="modal-header"><h4 class="modal-title" id="new_item_title">New item</h4></div>
            <div class="modal-body">
                <div class="alert alert-danger" id="new_item_error" role="alert" hidden></div>
                <div class="form-group"><label for="ni_number">Barcode</label><input type="text" name="item_number" id="ni_number" class="form-control" maxlength="255"></div>
                <div class="form-group"><label for="ni_name">Name *</label><input type="text" name="name" id="ni_name" class="form-control" maxlength="255" required></div>
                <div class="row">
                    <div class="col-sm-6 form-group"><label for="ni_category">Category *</label><input type="text" name="category" id="ni_category" class="form-control" list="ni_categories" maxlength="255" required>
                        <datalist id="ni_categories"><?php foreach ($categories as $category): ?><option value="<?= esc($category, 'attr') ?>"><?php endforeach; ?></datalist></div>
                    <div class="col-sm-6 form-group"><label for="ni_supplier">Supplier</label><select name="supplier_id" id="ni_supplier" class="form-control"><option value="">None</option><?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier->person_id ?>"><?= esc($supplier->company_name) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="row">
                    <div class="col-sm-3 form-group"><label for="ni_quantity">How many *</label><input type="text" inputmode="decimal" name="quantity" id="ni_quantity" class="form-control" value="1" required></div>
                    <div class="col-sm-3 form-group"><label for="ni_cost">Cost price</label><input type="text" inputmode="decimal" name="cost_price" id="ni_cost" class="form-control"></div>
                    <div class="col-sm-3 form-group"><label for="ni_price">Selling price *</label><input type="text" inputmode="decimal" name="unit_price" id="ni_price" class="form-control" required></div>
                    <div class="col-sm-3 form-group"><label for="ni_reorder">Reorder at</label><input type="text" inputmode="decimal" name="reorder_level" id="ni_reorder" class="form-control"></div>
                </div>
                <div class="form-group"><label for="ni_description">Description</label><input type="text" name="description" id="ni_description" class="form-control" maxlength="255"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                <button type="submit" class="btn btn-success">Save and add to the list</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="panel panel-default">
    <div class="panel-heading"><strong>Scanned</strong> <span class="badge" id="line_count"><?= count($lines) ?></span></div>
    <div class="table-responsive">
    <table class="table" id="scan_lines" style="margin-bottom:0;">
        <thead><tr>
            <th>Item</th><th>Barcode</th><th style="width:150px;"><?= $is_count ? 'Counted' : 'Quantity' ?></th>
            <th class="text-right">In the system</th><th class="text-right"><?= $is_open && $is_count ? 'Difference' : ($is_open ? '' : 'Changed by') ?></th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($is_open ? [] : $lines as $line): ?>
            <tr>
                <td><?= esc($line->name) ?></td><td><?= esc($line->item_number) ?></td><td><?= to_quantity_decimals($line->quantity) ?></td>
                <td class="text-right"><?= to_quantity_decimals($line->expected) ?></td>
                <td class="text-right"><?= $line->change === null ? '' : ($line->change > 0 ? '+' : '') . to_quantity_decimals($line->change) ?></td><td></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php if ($is_open): ?>
<div class="panel panel-default"><div class="panel-body">
    <?= form_open('stock_counts/finish/' . (int) $count->id, ['id' => 'finish_form', 'style' => 'display:inline-block;margin-right:8px;']) ?>
        <?php if ($is_count && $not_scanned !== []): ?>
            <div class="checkbox"><label><input type="checkbox" name="empty_the_rest" id="empty_the_rest"> This was a full count: set everything I did not scan in <?= esc($count->location_name) ?> to 0</label>
                <p class="text-muted">When this page opened, <?= count($not_scanned) ?> items worth <?= to_currency((string) $missing) ?> at cost were not scanned yet. Leave this clear if you only counted part of the stock.</p></div>
        <?php endif; ?>
        <button type="submit" class="btn btn-success btn-lg">Finish and update stock</button>
    <?= form_close() ?>
    <?= form_open('stock_counts/cancel/' . (int) $count->id, ['id' => 'cancel_form', 'style' => 'display:inline-block;']) ?>
        <button type="submit" class="btn btn-default">Throw this list away</button>
    <?= form_close() ?>
</div></div>
<script>
window.stockCount = <?= json_encode(['url' => base_url('stock_counts'), 'id' => (int) $count->id, 'isCount' => $is_count, 'canAdd' => $count->mode !== Stock_counter::MOVE, 'lines' => $lines], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= base_url('js/stock_count.js') . '?v=' . filemtime(FCPATH . 'js/stock_count.js') ?>"></script>
<?php endif; ?>
<?= view('partial/footer') ?>
