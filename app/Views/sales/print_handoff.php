<?php
/**
 * Hand a job to the print shop and see where every job is. Used on the
 * register and on the "Sale complete" screen; behaviour in public/js/till.js.
 *
 * @var array    $cart
 * @var int|null $handoff_sale_id
 */
use App\Models\Printjob;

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
                    <h4 class="modal-title" id="send_to_printing_title"><?= lang('Sales.send_to_printing') ?></h4>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger" id="send_to_printing_error" role="alert" hidden></div>
                    <div class="row">
                        <div class="col-sm-8 form-group">
                            <label for="print_job_type"><?= lang('Sales.print_job_type') ?></label>
                            <select name="job_type" id="print_job_type" class="form-control">
                                <?php foreach (Printjob::JOB_TYPES as $type) { ?>
                                    <option value="<?= $type ?>"><?= ucwords(str_replace('_', ' ', $type)) ?></option>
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
                        </div>
                        <div class="col-sm-6 form-group">
                            <label class="till-urgent"><input type="checkbox" name="priority" value="urgent"> <?= lang('Sales.print_urgent') ?></label>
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
            <div class="modal-body" id="print_queue_list"></div>
        </div>
    </div>
</div>
