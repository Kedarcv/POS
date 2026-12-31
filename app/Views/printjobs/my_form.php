<?php
/**
 * A job made by someone in the print shop. No amounts: the price list sets them and the till takes the money.
 *
 * @var string      $title
 * @var object|null $job      when changing one
 * @var array       $machines
 * @var array       $material_list
 * @var object|null $client   the client chosen for it
 */
use App\Libraries\Print_shop;
use App\Models\Printjob;

$value  = static fn (string $field, string $default = ''): string => (string) old($field, $job->{$field} ?? $default, false);
$select = static function (string $field, string $label, array $options, string $default) use ($value): void { ?>
    <div class="form-group">
        <label for="<?= $field ?>"><?= $label ?></label>
        <select class="form-control" id="<?= $field ?>" name="<?= $field ?>">
            <?php foreach ($options as $key => $text) { ?><option value="<?= esc((string) $key, 'attr') ?>" <?= $value($field, $default) === (string) $key ? 'selected' : '' ?>><?= esc($text) ?></option><?php } ?>
        </select>
    </div>
<?php };
$labels       = static fn (array $keys): array => array_combine($keys, array_map(static fn (string $k): string => lang('Printjobs.' . $k), $keys));
$machineNames = array_column($machines, 'name');
if ($value('machine') !== '' && ! in_array($value('machine'), $machineNames, true)) {
    $machineNames[] = $value('machine');
}
$deadline = $value('deadline') === '' ? '' : date('Y-m-d\TH:i', strtotime($value('deadline')) ?: time());
?>
<?= view('partial/header') ?>

<h3 style="margin-top:0;">
    <a href="<?= base_url($job === null ? 'printjobs' : 'printjobs/view/' . $job->id) ?>" class="btn btn-default btn-sm" style="margin-right:8px;"><span class="glyphicon glyphicon-arrow-left"></span> Back</a>
    <?= esc($title) ?>
</h3>
<?= view('partial/flash') ?>

<?= form_open_multipart('printjobs/mine' . ($job === null ? '' : '/' . (int) $job->id), ['id' => 'my_job_form', 'style' => 'max-width:900px;']) ?>
    <div class="row">
        <div class="col-sm-5"><?php $select('job_type', 'What is it?', Printjob::typeOptions($job->job_type ?? null), 'large_format'); ?></div>
        <div class="col-sm-3"><div class="form-group"><label for="quantity">How many?</label><input class="form-control" type="number" id="quantity" name="quantity" min="1" max="1000000" value="<?= esc($value('quantity', '1'), 'attr') ?>" required></div></div>
        <div class="col-sm-4"><?php $select('priority', 'Priority', ['normal' => 'Normal', 'urgent' => 'Urgent'], 'normal'); ?></div>
    </div>
    <div class="form-group">
        <label for="notes">What has to be done?</label>
        <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="5000" required><?= esc($value('notes')) ?></textarea>
    </div>
    <div class="row">
        <div class="col-sm-5"><div class="form-group">
            <label for="client_name">Client</label>
            <input class="form-control" id="client_name" name="client_name" maxlength="120" autocomplete="off" placeholder="Type a name or phone number" value="<?= esc($client === null ? $value('client_name') : trim($client->first_name . ' ' . $client->last_name), 'attr') ?>">
            <input type="hidden" id="customer_id" name="customer_id" value="<?= $client === null ? '' : (int) $client->person_id ?>">
            <p class="text-muted" id="client_known" <?= $client === null ? 'hidden' : '' ?>><span class="glyphicon glyphicon-ok"></span> In your client list</p>
            <?php if ($job === null) { ?><label class="checkbox-inline" id="client_new" <?= $client === null ? '' : 'hidden' ?>><input type="checkbox" name="save_client" value="1" <?= old('save_client') === null ? '' : 'checked' ?>> Add as a new client</label><?php } ?>
        </div></div>
        <div class="col-sm-3"><div class="form-group"><label for="client_phone">Customer's phone</label><input class="form-control" type="tel" id="client_phone" name="client_phone" maxlength="40" value="<?= esc($value('client_phone'), 'attr') ?>"></div></div>
        <div class="col-sm-4"><div class="form-group"><label for="deadline">Needed by</label><input class="form-control" type="datetime-local" id="deadline" name="deadline" value="<?= esc($deadline, 'attr') ?>"></div></div>
    </div>
    <div class="row">
        <div class="col-sm-3"><div class="form-group"><label for="width_mm">Width</label><input class="form-control" type="number" min="1" max="1000000" id="width_mm" name="width_mm" value="<?= esc($value('width_mm'), 'attr') ?>"></div></div>
        <div class="col-sm-3"><div class="form-group"><label for="height_mm">Height</label><input class="form-control" type="number" min="1" max="1000000" id="height_mm" name="height_mm" value="<?= esc($value('height_mm'), 'attr') ?>"></div></div>
        <div class="col-sm-2"><div class="form-group"><label for="size_unit">Size is in</label><select class="form-control" id="size_unit" data-size-unit><option value="mm">mm</option><option value="cm">cm</option><option value="m">m</option></select><small class="text-muted" data-size-about></small></div></div>
        <div class="col-sm-4"><div class="form-group"><label for="material">Product or material</label><div class="input-group"><input class="form-control" id="material" name="material" maxlength="100" autocomplete="off" placeholder="Click to choose, or type to search" value="<?= esc($value('material'), 'attr') ?>"><span class="input-group-btn"><button type="button" class="btn btn-default" id="add_material_here"><span class="glyphicon glyphicon-plus"></span> New</button></span></div></div></div>
    </div>
    <div class="form-group" id="print_method_field" style="display:none;max-width:420px;"><label for="print_method">Printed with</label><select class="form-control" id="print_method" name="print_method" data-chosen="<?= esc($value('print_method'), 'attr') ?>"></select></div>
    <div class="row">
        <div class="col-sm-4"><?php $select('finish', 'Finish', $labels(Printjob::FINISHES), 'none'); ?></div>
        <div class="col-sm-4"><?php $select('colors', 'Colours', $labels(Printjob::COLOR_MODES), 'full_color'); ?></div>
        <div class="col-sm-4"><?php $select('machine', 'Machine', ['' => 'Not chosen yet'] + array_combine($machineNames, $machineNames), ''); ?><button type="button" class="btn btn-link btn-xs" id="add_machine_here" style="margin-top:-10px;padding-left:0;"><span class="glyphicon glyphicon-plus"></span> Machine not on the list</button></div>
    </div>
    <div class="alert alert-info" id="price_note" role="status">The price comes from the price list.</div>
    <?php if ($job === null) { ?>
    <div class="row">
        <div class="col-sm-6"><div class="well well-sm"><label for="raw_files">Raw images</label><p class="text-muted">What the customer brought.</p><input type="file" id="raw_files" name="raw_files[]" multiple data-job-files accept="<?= \App\Models\Printjobfile::ACCEPT ?>"></div></div>
        <div class="col-sm-6"><div class="well well-sm"><label for="ready_files">Ready to print</label><p class="text-muted">Edited files. You can add these later too.</p><input type="file" id="ready_files" name="ready_files[]" multiple data-job-files accept="<?= \App\Models\Printjobfile::ACCEPT ?>"></div></div>
    </div>
    <p class="text-muted">Pictures (PNG, JPG, GIF, WebP) or PDF, up to <?= \App\Models\Printjobfile::MAX_MB ?> MB each. The job is put on your list and gets a reference for the customer to pay with at the till.</p>
    <?php } ?>
    <button class="btn btn-primary btn-lg"><?= $job === null ? 'Create job' : 'Save changes' ?></button>
<?= form_close() ?>
<?= view('printjobs/job_form_tools', ['form' => '#my_job_form', 'show_price' => false, 'material_list' => $material_list]) ?>
<?= view('printjobs/file_check') ?>
<?= view('partial/footer') ?>
