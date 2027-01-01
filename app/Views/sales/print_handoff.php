<?php
/**
 * Hand a job to the print shop and see where every job is. Used on the
 * register and on the "Sale complete" screen; behaviour in public/js/till.js.
 *
 * @var array    $cart
 * @var int|null $handoff_sale_id
 */
use App\Libraries\Print_performance;
use App\Libraries\Print_prices;
use App\Libraries\Print_shop;
use App\Models\Machine;
use App\Models\Printjob;
use App\Models\Printjobfile;
use App\Models\Printmaterial;

$lines = [];

foreach ($cart ?? [] as $item) {
    $lines[] = to_quantity_decimals($item['quantity']) . ' x ' . $item['name'] . (! empty($item['description']) ? ' (' . $item['description'] . ')' : '');
}
?>
<div class="modal fade" id="send_to_printing_modal" tabindex="-1" role="dialog" aria-labelledby="send_to_printing_title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <?= form_open('sales/send_to_printing', ['id' => 'send_to_printing_form']) ?>
                <input type="hidden" name="sale_id" value="<?= (int) ($handoff_sale_id ?? 0) ?>">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="<?= lang('Common.close') ?>"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="send_to_printing_title" data-new="<?= esc(lang('Sales.print_new_job'), 'attr') ?>"><?= lang('Sales.send_to_printing') ?></h4>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger" id="send_to_printing_error" role="alert" hidden></div>
                    <?php if (empty($handoff_sale_id)) { ?>
                    <div class="form-group">
                        <label for="print_client"><?= lang('Sales.print_client') ?> (<?= lang('Sales.optional') ?>)</label>
                        <input type="search" id="print_client" class="form-control" autocomplete="off" value="<?= esc($customer ?? '', 'attr') ?>" data-source="<?= site_url('customers/suggest') ?>">
                        <input type="hidden" name="customer_id" id="print_client_id" value="<?= isset($customer) ? (int) $customer_id : 0 ?>" data-first="<?= isset($customer) ? (int) $customer_id : 0 ?>">
                    </div>
                    <?php } ?>
                    <div class="row">
                        <div class="col-sm-8 form-group">
                            <label for="print_job_type"><?= lang('Sales.print_job_type') ?></label>
                            <select name="job_type" id="print_job_type" class="form-control">
                                <?php foreach (Printjob::typeOptions() as $type => $label) { ?>
                                    <option value="<?= $type ?>"><?= esc($label) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="print_quantity"><?= lang('Sales.quantity') ?></label>
                            <input type="number" min="1" step="1" name="quantity" id="print_quantity" class="form-control" value="1" required>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="print_details"><?= lang('Sales.print_details') ?></label>
                        <textarea name="details" id="print_details" class="form-control" rows="4" required><?= esc(implode("\n", $lines)) ?></textarea>
                    </div>
                    <div class="row">
                        <div class="col-sm-4 form-group"><label for="print_width"><?= lang('Sales.print_width') ?></label><input type="number" min="1" name="width_mm" id="print_width" class="form-control"></div>
                        <div class="col-sm-4 form-group"><label for="print_height"><?= lang('Sales.print_height') ?></label><input type="number" min="1" name="height_mm" id="print_height" class="form-control"></div>
                        <div class="col-sm-4 form-group"><label for="print_size_unit"><?= lang('Sales.print_size_unit') ?></label><select id="print_size_unit" class="form-control" data-size-unit><option value="mm">mm</option><option value="cm">cm</option><option value="m">m</option></select><small class="text-muted" data-size-about></small></div>
                    </div>
                    <div class="row">
                        <div class="col-sm-12 form-group"><label for="print_material"><?= lang('Sales.print_material') ?></label><input name="material" id="print_material" class="form-control" maxlength="100" autocomplete="off"><script type="application/json" id="print_products"><?= json_encode(['listed' => (object) Print_prices::products(), 'store' => array_column(model(Printmaterial::class)->select('name')->orderBy('name', 'ASC')->findAll(), 'name')], JSON_HEX_TAG) ?></script></div>
                    </div>
                    <div class="form-group" id="print_method_field" style="display:none;"><label for="print_method"><?= lang('Sales.print_method') ?></label><select name="print_method" id="print_method" class="form-control"></select></div>
                    <p class="text-info" id="print_quote_note" role="status"></p>
                    <div class="row">
                        <div class="col-sm-4 form-group"><label for="print_finish"><?= lang('Printjobs.finish') ?></label><select name="finish" id="print_finish" class="form-control"><?php foreach (Printjob::FINISHES as $finish) { ?><option value="<?= $finish ?>"><?= lang('Printjobs.' . $finish) ?></option><?php } ?></select></div>
                        <div class="col-sm-4 form-group"><label for="print_colors"><?= lang('Printjobs.colors') ?></label><select name="colors" id="print_colors" class="form-control"><?php foreach (Printjob::COLOR_MODES as $colors) { ?><option value="<?= $colors ?>"><?= lang('Printjobs.' . $colors) ?></option><?php } ?></select></div>
                        <div class="col-sm-4 form-group"><label for="print_machine"><?= lang('Printjobs.machine') ?></label><select name="machine" id="print_machine" class="form-control"><option value=""><?= lang('Sales.print_machine_later') ?></option><?php foreach (model(Machine::class)->getAvailable() as $machine) { ?><option value="<?= esc($machine->name, 'attr') ?>"><?= esc($machine->name) ?></option><?php } ?></select></div>
                    </div>
                    <div class="row">
                        <?php foreach (['raw_files' => 'print_raw_files', 'ready_files' => 'print_ready_files'] as $field => $label) { ?>
                        <div class="col-sm-6 form-group"><label for="<?= $label ?>"><?= lang('Sales.' . $label) ?> (<?= lang('Sales.optional') ?>)</label><input type="file" name="<?= $field ?>[]" id="<?= $label ?>" multiple accept="<?= Printjobfile::ACCEPT ?>" data-max="<?= Printjobfile::MAX_MB ?>" data-max-total="<?= Printjobfile::MAX_TOTAL_MB ?>" style="max-width:100%;"></div>
                        <?php } ?>
                    </div>
                    <fieldset class="form-group" id="print_workers" data-source="<?= site_url('sales/print_people') ?>" data-anyone="<?= esc(lang('Sales.print_anyone'), 'attr') ?>" data-suggested="<?= esc(lang('Sales.print_least_work'), 'attr') ?>" hidden>
                        <legend><?= lang('Sales.print_give_to') ?></legend>
                        <div id="print_worker_list"></div>
                    </fieldset>
                    <div class="form-group">
                        <label for="print_difficulty"><?= lang('Sales.print_difficulty') ?></label>
                        <select name="difficulty" id="print_difficulty" class="form-control" required>
                            <option value=""><?= lang('Sales.print_difficulty_choose') ?></option>
                            <?php for ($score = 1; $score <= Print_shop::HARDEST; $score++) { ?><option value="<?= $score ?>"><?= $score . ' - ' . Print_performance::level($score) ?></option><?php } ?>
                        </select>
                    </div>
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label for="print_deadline"><?= lang('Sales.print_needed_by') ?> (<?= lang('Sales.optional') ?>)</label>
                            <input type="datetime-local" name="deadline" id="print_deadline" class="form-control">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label for="print_phone"><?= lang('Sales.phone_number') ?> (<?= lang('Sales.optional') ?>)</label>
                            <input type="tel" name="phone" id="print_phone" class="form-control" placeholder="0771234567">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label for="print_price"><?= lang('Sales.print_price') ?> (<?= lang('Sales.optional') ?>)</label>
                            <input type="text" inputmode="decimal" name="price" id="print_price" class="form-control">
                            <small class="text-muted"><?= lang('Sales.print_price_auto') ?></small>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label class="till-urgent"><input type="checkbox" name="priority" value="urgent"> <?= lang('Sales.print_urgent') ?></label>
                            <?php if ($lines !== []) { ?><label class="till-urgent"><input type="checkbox" name="in_sale" id="print_in_sale" value="1" checked> <?= lang('Sales.print_in_sale') ?></label><?php } ?>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                    <button type="submit" class="btn btn-primary"><span class="glyphicon glyphicon-send"></span> <?= lang('Sales.send_to_printing') ?></button>
                </div>
            <?= form_close() ?>
        </div>
    </div>
</div>

<div class="modal fade" id="print_queue_modal" tabindex="-1" role="dialog" aria-labelledby="print_queue_title">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="<?= lang('Common.close') ?>"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="print_queue_title"><?= lang('Sales.print_queue') ?></h4>
            </div>
            <div class="modal-body">
                <button type="button" class="btn btn-primary pull-right" id="print_new_job"><span class="glyphicon glyphicon-plus"></span> <?= lang('Sales.print_new_job') ?></button>
                <?= form_open('sales/print_pay', ['id' => 'print_pay_form', 'class' => 'form-inline', 'style' => 'margin-bottom:14px;']) ?>
                    <label for="print_reference"><?= lang('Sales.print_reference') ?></label>
                    <input class="form-control" id="print_reference" name="reference" maxlength="40" autocomplete="off" placeholder="PRINT-<?= date('Y-md') ?>-001" required>
                    <input type="hidden" name="price" id="print_pay_price">
                    <button class="btn btn-success"><?= lang('Sales.print_take_payment') ?></button>
                <?= form_close() ?>
                <div id="print_queue_list"></div>
            </div>
        </div>
    </div>
</div>
