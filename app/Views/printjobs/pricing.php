<?php
/**
 * Print Pricing Management
 *
 * @var string $title
 * @var array $grouped
 * @var array<string, string> $type_labels
 * @var array $machines
 * @var bool $from_server
 * @var bool $rounds
 * @var array $material_list
 */
use App\Libraries\Print_prices;

?>

<?= view('partial/header') ?>
<?= view('partial/flash') ?>

<div class="row" style="margin-bottom: 12px;">
    <div class="col-xs-12">
        <div style="display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0;">
                <a href="<?= base_url('printjobs') ?>" class="btn btn-default btn-sm" style="margin-right:8px;"><span class="glyphicon glyphicon-arrow-left"></span> Back</a>
                <i class="glyphicon glyphicon-usd"></i> <?= esc($title) ?>
            </h3>
            <button class="btn btn-success btn-sm" data-toggle="modal" data-target="#addPricingModal">
                <i class="glyphicon glyphicon-plus"></i> Add Pricing
            </button>
        </div>
    </div>
</div>

<p class="text-muted">Every job gets its price from this list. The closest match wins: the same product or material, how it is printed, the smallest size it fits, then the biggest minimum quantity.</p>
<?php if ($from_server): ?><div class="alert alert-info">This list comes from the server. Change prices there: a change made here is replaced the next time the list is updated.</div><?php endif; ?>
<?= form_open('printjobs/save_rounding', ['class' => 'well well-sm', 'style' => 'max-width:640px;']) ?>
    <label style="font-weight:normal;margin:0;"><input type="checkbox" name="round" value="1" <?= $rounds ? 'checked' : '' ?> onchange="this.form.submit()"> <strong>Round print job prices to whole dollars</strong></label>
    <div class="text-muted">$7.50 becomes $8 and $7.49 becomes $7. Prices under $0.50 keep their cents. A price somebody types stays as typed, and shop items are never rounded.</div>
<?= form_close() ?>
<p><input type="search" class="form-control" id="price_search" placeholder="Search the price list" aria-label="Search the price list" style="max-width:320px;"></p>

<?php foreach ($type_labels as $type => $label): ?>
    <?php $items = $grouped[$type] ?? []; ?>
    <div class="row price-group" style="margin-bottom: 15px;">
        <div class="col-xs-12">
            <div class="panel panel-default">
                <div class="panel-heading">
                    <strong><?= esc($label) ?></strong>
                    <span class="badge"><?= count($items) ?></span>
                </div>
                <?php if (! empty($items)): ?>
                <div class="panel-body" style="padding:0;">
                    <table class="table table-striped table-condensed" style="margin-bottom:0;">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Product or material</th>
                                <th>Printed with</th>
                                <th>Machine</th>
                                <th>Charged</th>
                                <th>Largest size</th>
                                <th>Min Qty</th>
                                <th>Price/Unit</th>
                                <th>Setup Fee</th>
                                <th>Minimum</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $p): ?>
                            <tr>
                                <td><strong><?= esc($p->name) ?></strong></td>
                                <td><?= esc($p->material ?: 'Any') ?></td>
                                <td><?= esc($p->print_method ?: '-') ?></td>
                                <td><?= esc($p->machine ?: '-') ?></td>
                                <td><?= esc(Print_prices::BASES[$p->price_basis] ?? $p->price_basis) ?></td>
                                <td><?= $p->max_width_mm > 0 && $p->max_height_mm > 0 ? (int) $p->max_width_mm . ' × ' . (int) $p->max_height_mm . ' mm' : 'Any' ?><?= $p->size_description ? '<br><small class="text-muted">' . esc($p->size_description) . '</small>' : '' ?></td>
                                <td><?= (int) $p->min_quantity ?></td>
                                <td><?= to_currency($p->price_per_unit) ?></td>
                                <td><?= to_currency($p->setup_fee) ?></td>
                                <td><?= (float) $p->min_charge > 0 ? to_currency($p->min_charge) : '-' ?></td>
                                <td>
                                    <button class="btn btn-xs btn-default edit-pricing"
                                        data-id="<?= $p->id ?>"
                                        data-name="<?= esc($p->name) ?>"
                                        data-type="<?= $p->job_type ?>"
                                        data-method="<?= esc($p->print_method, 'attr') ?>"
                                        data-machine="<?= esc($p->machine, 'attr') ?>"
                                        data-material="<?= esc($p->material ?? '') ?>"
                                        data-size="<?= esc($p->size_description ?? '') ?>"
                                        data-minqty="<?= $p->min_quantity ?>"
                                        data-price="<?= $p->price_per_unit ?>"
                                        data-basis="<?= esc($p->price_basis, 'attr') ?>"
                                        data-maxw="<?= (int) $p->max_width_mm ?: '' ?>"
                                        data-maxh="<?= (int) $p->max_height_mm ?: '' ?>"
                                        data-mincharge="<?= $p->min_charge ?>"
                                        data-fee="<?= $p->setup_fee ?>"
                                        title="Edit">
                                        <i class="glyphicon glyphicon-pencil"></i>
                                    </button>
                                    <?= form_open('printjobs/delete_pricing/' . $p->id, 'style="display:inline;" onsubmit="return confirm(\'Delete?\');"') ?>
                                        <button type="submit" class="btn btn-xs btn-danger" title="Delete"><i class="glyphicon glyphicon-trash"></i></button>
                                    <?= form_close() ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="panel-body text-muted text-center">No pricing entries for this type.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<!-- Add/Edit Modal -->
<div class="modal fade" id="addPricingModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <?= form_open('printjobs/save_pricing', ['class' => 'form-horizontal']) ?>
            <input type="hidden" name="id" id="pricing_id" value="">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title" id="pricingModalTitle">Add Pricing</h4>
            </div>
            <div class="modal-body">
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Name</label>
                    <div class="col-xs-7"><input type="text" name="name" id="pricing_name" class="form-control input-sm" required></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Job Type</label>
                    <div class="col-xs-7">
                        <select name="job_type" id="pricing_type" class="form-control input-sm" required>
                            <?php foreach ($type_labels as $t => $label): ?>
                                <option value="<?= $t ?>"><?= esc($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Product or material</label>
                    <div class="col-xs-7"><input type="text" name="material" id="pricing_material" class="form-control input-sm" maxlength="100" list="pricing_materials" placeholder="Empty = any material"><datalist id="pricing_materials"><?php foreach ($material_list as $m): ?><option value="<?= esc($m->name, 'attr') ?>"><?php endforeach; ?></datalist></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4" for="pricing_method">Printed with</label>
                    <div class="col-xs-7"><input type="text" name="print_method" id="pricing_method" class="form-control input-sm" maxlength="60" placeholder="Such as UV. Empty = one price for all"></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4" for="pricing_machine">Usual machine</label>
                    <div class="col-xs-7"><select name="machine" id="pricing_machine" class="form-control input-sm"><option value="">None</option><?php foreach ($machines as $m): ?><option value="<?= esc($m->name, 'attr') ?>"><?= esc($m->name) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4" for="pricing_basis">Charged</label>
                    <div class="col-xs-7"><select name="price_basis" id="pricing_basis" class="form-control input-sm"><?php foreach (Print_prices::BASES as $key => $label): ?><option value="<?= $key ?>"><?= esc($label) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Largest size (mm)</label>
                    <div class="col-xs-7"><div class="input-group input-group-sm"><input type="number" min="0" name="max_width_mm" id="pricing_maxw" class="form-control" placeholder="Any" aria-label="Largest width"><span class="input-group-addon">×</span><input type="number" min="0" name="max_height_mm" id="pricing_maxh" class="form-control" placeholder="Any" aria-label="Largest height"></div><small class="text-muted">For a price that only covers one size, such as A4 (210 × 297).</small></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Size Description</label>
                    <div class="col-xs-7"><input type="text" name="size_description" id="pricing_size" class="form-control input-sm" placeholder="e.g. A4, 3x2m"></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Min Quantity</label>
                    <div class="col-xs-3"><input type="number" name="min_quantity" id="pricing_minqty" class="form-control input-sm" value="1" min="1"></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Price Per Unit</label>
                    <div class="col-xs-4"><input type="number" step="0.01" name="price_per_unit" id="pricing_price" class="form-control input-sm" required></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Setup Fee</label>
                    <div class="col-xs-4"><input type="number" step="0.01" name="setup_fee" id="pricing_fee" class="form-control input-sm" value="0"></div>
                </div>
                <div class="form-group form-group-sm">
                    <label class="control-label col-xs-4">Minimum charge</label>
                    <div class="col-xs-4"><input type="number" step="0.01" min="0" name="min_charge" id="pricing_mincharge" class="form-control input-sm" value="0"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default btn-sm" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success btn-sm">Save</button>
            </div>
            <?= form_close() ?>
        </div>
    </div>
</div>

<script type="text/javascript">
$(document).ready(function() {
    $('.edit-pricing').on('click', function() {
        $('#pricingModalTitle').text('Edit Pricing');
        $('#pricing_id').val($(this).data('id'));
        $('#pricing_name').val($(this).data('name'));
        $('#pricing_type').val($(this).data('type'));
        $('#pricing_material').val($(this).data('material'));
        $('#pricing_method').val($(this).data('method'));
        $('#pricing_machine').val($(this).data('machine'));
        $('#pricing_size').val($(this).data('size'));
        $('#pricing_minqty').val($(this).data('minqty'));
        $('#pricing_price').val($(this).data('price'));
        $('#pricing_fee').val($(this).data('fee'));
        $('#pricing_basis').val($(this).data('basis'));
        $('#pricing_maxw').val($(this).data('maxw'));
        $('#pricing_maxh').val($(this).data('maxh'));
        $('#pricing_mincharge').val($(this).data('mincharge'));
        $('#addPricingModal').modal('show');
    });

    $('#price_search').on('input', function() {
        var term = this.value.trim().toLowerCase();
        $('.price-group').each(function() {
            var $found = $(this).find('tbody tr').hide().filter(function() { return $(this).text().toLowerCase().indexOf(term) >= 0; }).show();
            $(this).toggle(term === '' || $found.length > 0);
        });
    });

    $('#addPricingModal').on('hidden.bs.modal', function() {
        $('#pricingModalTitle').text('Add Pricing');
        $('#addPricingModal form')[0].reset();
        $('#pricing_id').val('');
    });
});
</script>

<?= view('partial/footer') ?>
