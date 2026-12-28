<?php
/**
 * The files of a job, in two groups: what the customer brought, and what is ready to print.
 *
 * @var object       $job
 * @var list<object> $attachments
 */
use App\Models\Printjobfile;

$groups = [
    Printjobfile::RAW   => ['Raw images', 'What the customer brought: photos, logos, their own design.', 'default'],
    Printjobfile::READY => ['Ready to print', 'The edited files. Print from these.', 'success'],
];
?>
<?php foreach ($groups as $kind => [$heading, $hint, $style]) {
    $files = array_filter($attachments, static fn (object $f): bool => ($f->kind === Printjobfile::READY ? Printjobfile::READY : Printjobfile::RAW) === $kind); ?>
<div class="panel panel-<?= $style ?>">
    <div class="panel-heading"><strong><?= $heading ?></strong> <span class="badge"><?= count($files) ?></span></div>
    <div class="panel-body">
        <p class="text-muted"><?= $hint ?></p>
        <?php if ($files !== []) { ?>
        <div class="row">
            <?php foreach ($files as $file) {
                $picture = in_array(strtolower($file->file_type), Printjobfile::IMAGE_TYPES, true); ?>
                <div class="col-xs-6 col-sm-4 col-md-3" style="margin-bottom:12px;">
                    <div class="thumbnail" style="margin-bottom:4px;">
                        <?php if ($file->file_path === '') { ?>
                            <div class="text-center text-muted" style="height:110px;padding-top:42px;"><?= $file->sync_state === 'refused' ? 'Not a picture or PDF' : 'Still on its way…' ?></div>
                        <?php } elseif ($picture) { ?>
                            <a href="<?= base_url('printjobs/download_file/' . $file->id . '?show=1') ?>" target="_blank"><img src="<?= base_url('printjobs/download_file/' . $file->id . '?show=1') ?>" alt="<?= esc($file->file_name, 'attr') ?>" style="height:110px;width:100%;object-fit:cover;"></a>
                        <?php } else { ?>
                            <a href="<?= base_url('printjobs/download_file/' . $file->id . '?show=1') ?>" target="_blank" class="text-center" style="display:block;height:110px;line-height:110px;" title="Open <?= esc($file->file_name, 'attr') ?>"><i class="glyphicon glyphicon-file" style="font-size:2.5em;"></i></a>
                        <?php } ?>
                    </div>
                    <div style="font-size:0.85em;word-break:break-word;" title="<?= esc($file->file_name, 'attr') ?>"><?= esc(mb_strimwidth($file->file_name, 0, 28, '…')) ?></div>
                    <?php if ($file->file_path !== '') { ?><a href="<?= base_url('printjobs/download_file/' . $file->id) ?>" class="btn btn-xs btn-default" title="Download" aria-label="Download"><i class="glyphicon glyphicon-download-alt"></i></a><?php } ?>
                    <?= form_open('printjobs/delete_file/' . $file->id, ['style' => 'display:inline;', 'onsubmit' => "return confirm('Remove this file?');"]) ?>
                        <button type="submit" class="btn btn-xs btn-danger" title="Remove" aria-label="Remove"><i class="glyphicon glyphicon-trash"></i></button>
                    <?= form_close() ?>
                </div>
            <?php } ?>
        </div>
        <?php } ?>
        <?= form_open_multipart('printjobs/upload_file/' . $job->id, ['class' => 'form-inline']) ?>
            <input type="hidden" name="kind" value="<?= $kind ?>">
            <input type="file" name="attachments[]" multiple data-job-files accept="<?= Printjobfile::ACCEPT ?>" aria-label="<?= $heading ?>" required>
            <button type="submit" class="btn btn-sm btn-<?= $kind === Printjobfile::READY ? 'success' : 'primary' ?>"><i class="glyphicon glyphicon-upload"></i> Add</button>
        <?= form_close() ?>
    </div>
</div>
<?php } ?>
<p class="text-muted">Pictures (PNG, JPG, GIF, WebP) or PDF, up to <?= Printjobfile::MAX_MB ?> MB each.</p>
<?= view('printjobs/file_check') ?>
