<?php
/**
 * A job made by someone in the print shop. No prices: the office adds those.
 *
 * @var string      $title
 * @var object|null $job      when changing one
 * @var array       $machines
 */
use App\Libraries\Print_performance;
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
        <div class="col-sm-5"><?php $select('job_type', 'What is it?', $labels(Printjob::JOB_TYPES), 'banner'); ?></div>
        <div class="col-sm-3"><div class="form-group"><label for="quantity">How many?</label><input class="form-control" type="number" id="quantity" name="quantity" min="1" max="1000000" value="<?= esc($value('quantity', '1'), 'attr') ?>" required></div></div>
        <div class="col-sm-4"><?php $select('priority', 'Priority', ['normal' => 'Normal', 'urgent' => 'Urgent'], 'normal'); ?></div>
    </div>
    <div class="form-group">
        <label for="notes">What has to be done?</label>
        <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="5000" required><?= esc($value('notes')) ?></textarea>
    </div>
    <div class="row">
        <?php if ($job === null) { ?><div class="col-sm-5"><div class="form-group"><label for="client_name">Customer's name</label><input class="form-control" id="client_name" name="client_name" maxlength="120" value="<?= esc($value('client_name'), 'attr') ?>"></div></div><?php } ?>
        <div class="col-sm-3"><div class="form-group"><label for="client_phone">Customer's phone</label><input class="form-control" type="tel" id="client_phone" name="client_phone" maxlength="40" value="<?= esc($value('client_phone'), 'attr') ?>"></div></div>
        <div class="col-sm-4"><div class="form-group"><label for="deadline">Needed by</label><input class="form-control" type="datetime-local" id="deadline" name="deadline" value="<?= esc($deadline, 'attr') ?>"></div></div>
    </div>
    <div class="row">
        <div class="col-sm-3"><div class="form-group"><label for="width_mm">Width (mm)</label><input class="form-control" type="number" min="1" max="1000000" id="width_mm" name="width_mm" value="<?= esc($value('width_mm'), 'attr') ?>"></div></div>
        <div class="col-sm-3"><div class="form-group"><label for="height_mm">Height (mm)</label><input class="form-control" type="number" min="1" max="1000000" id="height_mm" name="height_mm" value="<?= esc($value('height_mm'), 'attr') ?>"></div></div>
        <div class="col-sm-6"><div class="form-group"><label for="material">Material</label><input class="form-control" id="material" name="material" maxlength="100" value="<?= esc($value('material'), 'attr') ?>"></div></div>
    </div>
    <div class="row">
        <div class="col-sm-4"><?php $select('finish', 'Finish', $labels(Printjob::FINISHES), 'matte'); ?></div>
        <div class="col-sm-4"><?php $select('colors', 'Colours', $labels(Printjob::COLOR_MODES), 'full_color'); ?></div>
        <div class="col-sm-4"><?php $select('machine', 'Machine', ['' => 'Not chosen yet'] + array_combine($machineNames, $machineNames), ''); ?></div>
    </div>
    <div class="form-group">
        <label>How hard is this job?</label>
        <div id="difficulty_choice">
            <?php for ($score = 1; $score <= Print_shop::HARDEST; $score++) { ?>
                <label class="radio-inline" style="margin:0 14px 6px 0;" title="<?= esc(Print_performance::level($score), 'attr') ?>"><input type="radio" name="difficulty" value="<?= $score ?>" <?= $value('difficulty') === (string) $score ? 'checked' : '' ?> required> <?= $score ?></label>
            <?php } ?>
        </div>
        <p class="text-muted">1 is very easy, 10 is the hardest. It counts towards your points when the job is finished.</p>
    </div>
    <?php if ($job === null) { ?>
    <div class="row">
        <div class="col-sm-6"><div class="well well-sm"><label for="raw_files">Raw images</label><p class="text-muted">What the customer brought.</p><input type="file" id="raw_files" name="raw_files[]" multiple data-job-files accept="<?= \App\Models\Printjobfile::ACCEPT ?>"></div></div>
        <div class="col-sm-6"><div class="well well-sm"><label for="ready_files">Ready to print</label><p class="text-muted">Edited files. You can add these later too.</p><input type="file" id="ready_files" name="ready_files[]" multiple data-job-files accept="<?= \App\Models\Printjobfile::ACCEPT ?>"></div></div>
    </div>
    <p class="text-muted">Pictures (PNG, JPG, GIF, WebP) or PDF, up to <?= \App\Models\Printjobfile::MAX_MB ?> MB each. The job is put on your list. The office adds the price.</p>
    <?php } ?>
    <button class="btn btn-primary btn-lg"><?= $job === null ? 'Create job' : 'Save changes' ?></button>
<?= form_close() ?>
<?= view('printjobs/file_check') ?>
<?= view('partial/footer') ?>
