<?php
/**
 * Shared by both job forms: search or add a material, add a machine, find a
 * client by name, and the price from the price list.
 *
 * @var string $form          selector of the form
 * @var bool   $show_price    fill the price fields, or only say whether there is a price
 * @var array  $material_list
 */
use App\Libraries\Print_prices;
use App\Models\Machine;
use App\Models\Printmaterial;

$names = array_values(array_unique(array_column($material_list, 'name')));
?>
<div class="modal fade" id="quick_add_modal" tabindex="-1" role="dialog" aria-labelledby="quick_add_title">
    <div class="modal-dialog modal-sm" role="document"><form class="modal-content" id="quick_add_form">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title" id="quick_add_title"></h4></div>
        <div class="modal-body">
            <div class="alert alert-danger" id="quick_add_error" role="alert" hidden></div>
            <div class="form-group"><label for="quick_name">Name</label><input class="form-control" id="quick_name" name="name" maxlength="100" required></div>
            <div data-kind="material">
                <div class="form-group"><label for="quick_category">Category</label><select class="form-control" id="quick_category" name="category"><?php foreach (Printmaterial::CATEGORIES as $category) { ?><option value="<?= $category ?>"><?= ucfirst($category) ?></option><?php } ?></select></div>
                <div class="form-group"><label for="quick_unit">Measured in</label><select class="form-control" id="quick_unit" name="unit"><?php foreach (Printmaterial::UNITS as $unit) { ?><option value="<?= $unit ?>"><?= $unit ?></option><?php } ?></select></div>
            </div>
            <div data-kind="machine" class="form-group"><label for="quick_type">Kind of machine</label><select class="form-control" id="quick_type" name="machine_type"><?php foreach (Machine::MACHINE_TYPES as $key => $label) { ?><option value="<?= $key ?>"><?= esc($label) ?></option><?php } ?></select></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button><button class="btn btn-success">Add</button></div>
    </form></div>
</div>
<script src="<?= base_url('js/print_products.js') . '?v=' . filemtime(FCPATH . 'js/print_products.js') ?>"></script>
<script>
$(function () {
    var $form = $(<?= json_encode($form) ?>), names = <?= json_encode($names, JSON_HEX_TAG) ?>, showPrice = <?= $show_price ? 'true' : 'false' ?>;
    var products = <?= json_encode((object) Print_prices::products(), JSON_HEX_TAG) ?>, $method = $('#print_method');
    var $material = $form.find('[name="material"]'), $machine = $form.find('[name="machine"]'), kind;

    /* Pick from the list, type to search it, or add what is missing. */
    printProducts({$material: $material, $type: $form.find('[name="job_type"]'), products: products, store: function () { return names; }, changed: function () { quote(); }});

    function open(which, name) {
        kind = which;
        $('#quick_add_title').text(which === 'machine' ? 'Add a machine' : 'Add a material');
        $('#quick_add_modal [data-kind]').each(function () { $(this).toggle($(this).data('kind') === which); });
        $('#quick_add_error').prop('hidden', true);
        $('#quick_name').val(name || '');
        $('#quick_add_modal').modal('show');
    }
    $('#add_material_here').on('click', function () { open('material', names.indexOf($material.val()) < 0 ? $material.val() : ''); });
    $('#add_machine_here').on('click', function () { open('machine'); });
    $('#quick_add_modal').on('shown.bs.modal', function () { $('#quick_name').trigger('focus'); });
    $('#quick_add_form').on('submit', function (event) {
        event.preventDefault();
        var fail = function (message) { $('#quick_add_error').prop('hidden', false).text(message); };
        $.post({url: <?= json_encode(base_url('printjobs/quick_add/')) ?> + kind, data: $(this).serialize(), dataType: 'json'}).done(function (result) {
            if (!result.success) { return fail(result.message); }
            if (kind === 'machine') {
                if (!$machine.find('option').filter(function () { return this.value === result.name; }).length) { $machine.append($('<option>').val(result.name).text(result.name)); }
                $machine.val(result.name);
            } else {
                if (names.indexOf(result.name) < 0) { names.push(result.name); names.sort(); }
                $material.val(result.name);
                quote();
            }
            $('#quick_add_modal').modal('hide');
        }).fail(function () { fail('Could not reach the server. Try again.'); });
    });

    /* The client list is searched by name, company or phone while typing. */
    function chosen(id) {
        $('#customer_id').val(id || '');
        $('#client_known').prop('hidden', !id);
        $('#client_new').prop('hidden', !!id || !$('#client_name').val());
    }
    $('#client_name').autocomplete({
        source: <?= json_encode(base_url('printjobs/client_search')) ?>, minLength: 1, delay: 200,
        focus: function () { return false; },
        select: function (event, ui) { $(this).val(ui.item.label.replace(/ \[.*$/, '')); chosen(ui.item.value); return false; }
    }).on('input', function () { chosen(''); });

    /* The price list decides until somebody types a price. */
    var timer, suggested = null, autoBw = false, asked = 0, $auto = $form.find('[name="price_auto"]');
    function quote() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            if (!$form.find('[name="job_type"]').val()) { return; }
            var mine = ++asked, data = {print_method: $method.val() || $method.data('chosen') || ''};
            ['job_type', 'material', 'width_mm', 'height_mm', 'quantity'].forEach(function (field) { data[field] = $form.find('[name="' + field + '"]').val(); });
            $.getJSON(<?= json_encode(base_url('printjobs/quote')) ?>, data).done(function (result) {
                if (mine !== asked) { return; }
                /* Only asked when the price list has more than one way to print it. */
                $method.empty();
                if (result.methods.length > 1) { $method.append($('<option value="">').text('Choose')); }
                result.methods.forEach(function (name) { $method.append($('<option>').val(name).text(name)); });
                $method.val(result.method);
                $('#print_method_field').toggle(result.methods.length > 0);
                $method.prop('required', !showPrice && result.methods.length > 1);
                if (/^black/i.test(result.method)) { $form.find('[name="colors"]').val('bw'); autoBw = true; } else if (autoBw) { $form.find('[name="colors"]').val('full_color'); autoBw = false; }
                if (result.machine && (!$machine.val() || $machine.val() === suggested)) { $machine.val(result.machine); suggested = $machine.val(); }
                if (!showPrice) {
                    $('#price_note').text(result.priced ? 'The price list covers this job. The customer can pay at the till straight away.' : result.problem + ' Without that the customer cannot pay until the till types a price.').toggleClass('alert-warning', !result.priced).toggleClass('alert-info', !!result.priced);
                    return;
                }
                <?php if ($show_price) { ?>
                $('#price_note').text(result.total > 0 ? result.note : result.problem);
                $('#use_price_list').toggle($auto.val() !== '1' && result.total > 0);
                if ($auto.val() === '1') {
                    $form.find('[name="total_cost"]').val(result.total.toFixed(2));
                    $form.find('[name="unit_cost"]').val(result.unit.toFixed(2));
                }
                <?php } ?>
            });
        }, 250);
    }
    $form.on('input change', '[name="job_type"], [name="material"], [name="width_mm"], [name="height_mm"], [name="quantity"], [name="print_method"]', quote);
    $form.on('change', '[name="job_type"]', function () { if (suggested !== null && $machine.val() === suggested) { $machine.val(''); } });
    $method.on('change', function () { $(this).data('chosen', $(this).val()); });
    <?php if ($show_price) { ?>$form.on('input', '[name="total_cost"], [name="unit_cost"]', function () { $auto.val('0'); quote(); });<?php } ?>
    $('#use_price_list').on('click', function () { $auto.val('1'); quote(); });
    quote();
});
</script>
