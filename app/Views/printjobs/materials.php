<?php
/**
 * The print store. Material only gets here from the shop's own stock.
 *
 * @var string $title
 * @var array $grouped
 * @var array $low_stock
 * @var array $categories
 * @var array $units
 * @var array<int, string> $places                 stock locations by id
 * @var array<int, array<int, float>> $in_shop     items left in each place, by item
 * @var array<int, string> $item_names
 * @var bool $is_print_operator
 */
$amount = static fn ($number): string => rtrim(rtrim(number_format((float) $number, 2), '0'), '.');
?>

<?= view('partial/header') ?>
<?= view('partial/flash') ?>

<div class="clearfix" style="margin-bottom:12px;">
    <div class="pull-right">
        <input type="search" id="material_search" class="form-control input-sm" placeholder="Search this list" aria-label="Search this list" style="display:inline-block;width:180px;">
        <button type="button" class="btn btn-success btn-sm add-material"><i class="glyphicon glyphicon-plus"></i> Add material</button>
    </div>
    <h3 style="margin:0;">
        <a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm" style="margin-right:8px;"><span class="glyphicon glyphicon-arrow-left"></span> Back</a>
        <i class="glyphicon glyphicon-inbox"></i> <?= esc($title) ?>
    </h3>
</div>
<p class="text-muted">Everything here was taken from the shop's stock. Adding material lowers the stock of the place it comes from and records its cost as an expense.</p>

<?php if ($low_stock !== []): ?>
<div class="alert alert-warning"><strong><i class="glyphicon glyphicon-warning-sign"></i> Running low:</strong> <?= esc(implode(', ', array_column($low_stock, 'name'))) ?></div>
<?php endif; ?>

<?php foreach (array_filter($grouped) as $category => $items): ?>
<div class="panel panel-default material-group">
    <div class="panel-heading"><strong><?= esc(ucfirst($category)) ?></strong> <span class="badge"><?= count($items) ?></span></div>
    <div class="table-responsive">
    <table class="table table-striped" style="margin-bottom:0;">
        <thead><tr><th>Material</th><th>In the print store</th><th>Left in the shop</th><th>Low at</th><th>Cost</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $m): ?>
            <tr>
                <td><strong><?= esc($m->name) ?></strong><?php if (isset($item_names[$m->item_id]) && $item_names[$m->item_id] !== $m->name): ?><br><small class="text-muted">From <?= esc($item_names[$m->item_id]) ?></small><?php endif; ?></td>
                <td><?= $amount($m->current_stock) ?> <?= esc($m->unit) ?><?php if ((float) $m->current_stock <= (float) $m->reorder_level): ?> <span class="label label-danger">Low</span><?php endif; ?></td>
                <td><?php if (isset($in_shop[$m->item_id])): ?><?php foreach ($places as $place => $name): ?><div><?= esc($name) ?>: <strong><?= $amount($in_shop[$m->item_id][$place] ?? 0) ?></strong></div><?php endforeach; ?><?php else: ?><span class="text-muted">Not linked to stock</span><?php endif; ?></td>
                <td><?= $amount($m->reorder_level) ?></td>
                <td><?= to_currency($m->unit_cost) ?> / <?= esc($m->unit) ?></td>
                <td class="text-right" style="white-space:nowrap;">
                    <button type="button" class="btn btn-xs btn-success add-material" data-id="<?= (int) $m->id ?>" data-item="<?= isset($item_names[$m->item_id]) ? (int) $m->item_id : '' ?>"><i class="glyphicon glyphicon-plus"></i> Add more</button>
                    <button type="button" class="btn btn-xs btn-default edit-material" title="Edit" aria-label="Edit <?= esc($m->name, 'attr') ?>"
                        data-id="<?= (int) $m->id ?>" data-name="<?= esc($m->name, 'attr') ?>" data-category="<?= esc($m->category, 'attr') ?>" data-unit="<?= esc($m->unit, 'attr') ?>"
                        data-stock="<?= (float) $m->current_stock ?>" data-reorder="<?= (float) $m->reorder_level ?>"><i class="glyphicon glyphicon-pencil"></i></button>
                    <?php if (! $is_print_operator): ?>
                    <?= form_open('printjobs/delete_material/' . (int) $m->id, 'style="display:inline;" onsubmit="return confirm(\'Delete this material? What is left of it does not go back into the shop.\');"') ?><button type="submit" class="btn btn-xs btn-danger" title="Delete" aria-label="Delete <?= esc($m->name, 'attr') ?>"><i class="glyphicon glyphicon-trash"></i></button><?= form_close() ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endforeach; ?>
<?php if (array_filter($grouped) === []): ?>
<div class="panel panel-default"><div class="panel-body text-center text-muted">Nothing in the print store yet. Press <strong>Add material</strong> to take some from the shop's stock.</div></div>
<?php endif; ?>

<!-- Add material: always out of the shop's stock -->
<div class="modal fade" id="takeStockModal" tabindex="-1" role="dialog" aria-labelledby="take_title"><div class="modal-dialog"><div class="modal-content">
    <?= form_open('printjobs/take_stock', ['id' => 'take_form']) ?>
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title" id="take_title">Add material from stock</h4></div>
        <div class="modal-body">
            <div class="form-group">
                <label for="take_item_name">What do you need?</label>
                <input class="form-control" id="take_item_name" autocomplete="off" placeholder="Type a name or number, or scan the barcode">
                <input type="hidden" id="take_item" name="item_id">
                <small class="text-danger" id="take_problem" role="alert"></small>
            </div>
            <div id="take_rest" style="display:none;">
                <div class="row">
                    <div class="col-sm-7 form-group"><label for="take_location">Take it from</label><select class="form-control" id="take_location" name="location_id"></select></div>
                    <div class="col-sm-5 form-group"><label for="take_items">How many?</label><input class="form-control" type="number" id="take_items" name="items" min="0.001" step="0.001" value="1" required><small id="take_left" role="status"></small></div>
                </div>
                <div class="form-group"><label for="take_material">Add it to</label><select class="form-control" id="take_material" name="material_id"><option value="">A new material in the print store</option><?php foreach ($grouped as $items): foreach ($items as $m): ?><option value="<?= (int) $m->id ?>" data-unit="<?= esc($m->unit, 'attr') ?>" data-item="<?= (int) $m->item_id ?>" data-per="<?= (float) $m->per_item ?>"><?= esc($m->name) ?></option><?php endforeach; endforeach; ?></select></div>
                <div class="row" id="take_new">
                    <div class="col-sm-6 form-group"><label for="take_name">Name</label><input class="form-control" id="take_name" name="name" maxlength="100"></div>
                    <div class="col-sm-3 form-group"><label for="take_category">Kind</label><select class="form-control" id="take_category" name="category"><?php foreach ($categories as $c): ?><option value="<?= $c ?>"><?= ucfirst($c) ?></option><?php endforeach; ?></select></div>
                    <div class="col-sm-3 form-group"><label for="take_unit">Used up in</label><select class="form-control" id="take_unit" name="unit"><?php foreach ($units as $u): ?><option value="<?= $u ?>" <?= $u === 'piece' ? 'selected' : '' ?>><?= $u ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="form-group" id="take_per_field"><label for="take_per">One of them holds</label><div class="input-group" style="max-width:240px;"><input class="form-control" type="number" id="take_per" min="0.001" step="0.001"><span class="input-group-addon" id="take_unit_label"></span></div><small class="text-muted">For example, a 1 litre bottle of ink holds 1000 ml.</small></div>
                <input type="hidden" id="take_gives" name="gives">
                <div class="alert alert-info" id="take_summary" style="margin:0;" role="status"></div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button><button class="btn btn-success" id="take_save" disabled>Add material</button></div>
    <?= form_close() ?>
</div></div></div>

<!-- Edit -->
<div class="modal fade" id="editMaterialModal" tabindex="-1" role="dialog" aria-labelledby="edit_title"><div class="modal-dialog"><div class="modal-content">
    <?= form_open('printjobs/save_material', ['id' => 'material_form']) ?>
        <input type="hidden" name="id" id="material_id">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title" id="edit_title">Edit material</h4></div>
        <div class="modal-body">
            <div class="form-group"><label for="material_name">Name</label><input class="form-control" name="name" id="material_name" maxlength="100" required></div>
            <div class="row">
                <div class="col-sm-6 form-group"><label for="material_category">Kind</label><select class="form-control" name="category" id="material_category"><?php foreach ($categories as $c): ?><option value="<?= $c ?>"><?= ucfirst($c) ?></option><?php endforeach; ?></select></div>
                <div class="col-sm-6 form-group"><label for="material_reorder">Warn when it is down to</label><div class="input-group"><input class="form-control" type="number" step="0.01" min="0" name="reorder_level" id="material_reorder"><span class="input-group-addon edit-unit"></span></div></div>
            </div>
            <?php if (! $is_print_operator): ?>
            <div class="form-group"><label for="material_stock">Counted in the print store</label><div class="input-group" style="max-width:240px;"><input class="form-control" type="number" step="0.01" name="current_stock" id="material_stock"><span class="input-group-addon edit-unit"></span></div><small class="text-muted">Only to correct a wrong count. It does not change the shop's stock.</small></div>
            <?php endif; ?>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button><button class="btn btn-success">Save</button></div>
    <?= form_close() ?>
</div></div></div>

<script>
$(function () {
    var places = <?= json_encode((object) $places, JSON_HEX_TAG) ?>, item = null, wanted = '', searchUrl = <?= json_encode(base_url('printjobs/stock_search')) ?>;
    var number = function (value) { return Math.round((parseFloat(value) || 0) * 1000) / 1000; };

    $('#material_search').on('input', function () {
        var term = this.value.trim().toLowerCase();
        $('.material-group').each(function () {
            var $found = $(this).find('tbody tr').hide().filter(function () { return $(this).find('td:first').text().toLowerCase().indexOf(term) >= 0; }).show();
            $(this).toggle($found.length > 0);
        });
    });

    function refresh() {
        $('#take_rest').toggle(item !== null);
        if (item === null) { $('#take_save').prop('disabled', true); return; }
        var $into = $('#take_material option:selected'), isNew = !$('#take_material').val();
        var unit = isNew ? $('#take_unit').val() : $into.data('unit');
        var have = number(item.stock[$('#take_location').val()]), take = number($('#take_items').val()), per = unit === 'piece' ? 1 : number($('#take_per').val());
        $('#take_new').toggle(isNew);
        $('#take_name').prop('required', isNew);
        $('#take_per_field').toggle(unit !== 'piece');
        $('#take_unit_label').text(unit);
        $('#take_gives').val(number(take * per));
        var enough = take > 0 && take <= have;
        $('#take_left').attr('class', enough ? 'text-muted' : 'text-danger').text(take > have ? 'Only ' + have + ' there.' : number(have - take) + ' will be left there.');
        $('#take_save').prop('disabled', !enough || per <= 0);
        $('#take_summary').toggle(enough && per > 0).text(places[$('#take_location').val()] + ': ' + have + ' → ' + number(have - take) + '. Print store: + ' + number(take * per) + ' ' + unit + '.');
    }
    function choose(found) {
        item = found;
        $('#take_problem').text('');
        $('#take_item').val(found.value);
        $('#take_item_name').val(found.label);
        var $place = $('#take_location').empty(), most = null;
        $.each(places, function (id, name) {
            var have = number(found.stock[id]);
            $place.append($('<option>').val(id).text(name + ' (' + have + ')').prop('disabled', have <= 0));
            if (have > 0 && (most === null || have > number(found.stock[most]))) { most = id; }
        });
        if (most !== null) { $place.val(most); } else { $('#take_problem').text('There is none left in the shop.'); }
        /* The same item goes back into the material it filled before. */
        var $known = $('#take_material option').filter(function () { return $(this).data('item') === found.value; });
        $('#take_material').val(wanted || ($known.length ? $known.first().val() : ''));
        $('#take_name').val(found.name.substring(0, 100));
        $('#take_category').val(/ink|toner/i.test(found.name) ? (/toner/i.test(found.name) ? 'toner' : 'ink') : /vinyl|contravision/i.test(found.name) ? 'vinyl' : /laminat/i.test(found.name) ? 'laminate' : /paper|bond|chromo|glossy/i.test(found.name) ? 'paper' : 'other');
        $('#take_unit').val('piece');
        fillPer();
        $('#take_items').trigger('focus').trigger('select');
    }
    function fillPer() {
        var $into = $('#take_material option:selected');
        $('#take_per').val($('#take_material').val() && $into.data('item') === item.value ? $into.data('per') : '');
        refresh();
    }

    $('.add-material').on('click', function () {
        $('#take_form')[0].reset();
        $('#take_item').val('');
        $('#take_problem').text('');
        item = null;
        wanted = $(this).data('id') || '';
        refresh();
        $('#takeStockModal').modal('show');
        if ($(this).data('item')) { $.getJSON(searchUrl, {item: $(this).data('item')}).done(function (found) { if (found.length) { choose(found[0]); } }); }
    });
    $('#takeStockModal').on('shown.bs.modal', function () { if (item === null) { $('#take_item_name').trigger('focus'); } });

    var $search = $('#take_item_name').autocomplete({
        source: searchUrl, minLength: 0, delay: 200, appendTo: '#takeStockModal',
        focus: function () { return false; },
        response: function (event, ui) { $('#take_problem').text(ui.content.length ? '' : 'Nothing in stock matches that.'); },
        select: function (event, ui) { choose(ui.item); return false; }
    }).on('input', function () { item = null; $('#take_item').val(''); refresh(); }).on('focus click', function () { if (item === null) { $(this).autocomplete('search', this.value); } });
    $search.autocomplete('instance')._renderItem = function (list, found) {
        var left = $.map(places, function (name, id) { return name + ' ' + number(found.stock[id]); }).join(' · ');
        return $('<li>').append($('<div>').text(found.label).append($('<small style="display:block;opacity:.8;">').text(left))).appendTo(list);
    };
    /* The barcode reader presses Enter before the list is there. */
    $search.on('keydown', function (event) {
        if (event.key !== 'Enter' || item !== null) { return; }
        event.preventDefault();
        var term = this.value.trim();
        if (term === '') { return; }
        $.getJSON(searchUrl, {term: term}).done(function (found) {
            if (item !== null) { return; }
            var exact = found.filter(function (row) { return row.number === term; });
            if (exact.length === 1 || found.length === 1) { $search.autocomplete('close'); choose(exact[0] || found[0]); }
        });
    });
    $('#take_location, #take_items, #take_unit, #take_per').on('input change', refresh);
    $('#take_material').on('change', fillPer);
    $('#take_form').on('submit', function (event) { if (item === null) { event.preventDefault(); return; } $('#take_save').prop('disabled', true); });

    $('.edit-material').on('click', function () {
        var $button = $(this);
        $.each({id: 'id', name: 'name', category: 'category', reorder: 'reorder', stock: 'stock'}, function (field, key) { $('#material_' + field).val($button.data(key)); });
        $('.edit-unit').text($button.data('unit'));
        $('#editMaterialModal').modal('show');
    });
});
</script>

<?= view('partial/footer') ?>
