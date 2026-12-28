<?php
/**
 * @var string      $title
 * @var object|null $branch
 */
$value = static fn (string $field): string => (string) old($field, $branch->{$field} ?? '', false);
$text  = static function (string $field, string $label, int $max, string $type = 'text', string $hint = '', bool $required = false) use ($value): void { ?>
    <div class="form-group">
        <label for="<?= $field ?>"><?= $label ?></label>
        <input class="form-control" type="<?= $type ?>" id="<?= $field ?>" name="<?= $field ?>" maxlength="<?= $max ?>" value="<?= esc($value($field), 'attr') ?>" <?= $required ? 'required' : '' ?>>
        <?php if ($hint !== '') { ?><span class="help-block"><?= $hint ?></span><?php } ?>
    </div>
<?php };
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<h3 style="margin-top:0;"><?= esc($title) ?></h3>
<?= form_open('branches/save' . ($branch === null ? '' : '/' . $branch->id), ['style' => 'max-width:860px;']) ?>
    <div class="row">
        <div class="col-sm-8"><?php $text('name', 'Name', 120, 'text', '', true); ?></div>
        <div class="col-sm-4">
            <?php if ($branch === null) {
                $text('code', 'Short code', 8, 'text', 'Used in job and transfer numbers, for example BYO. It cannot be changed later.', true);
            } else { ?>
                <label>Short code</label><p class="form-control-static"><?= esc($branch->code) ?></p>
            <?php } ?>
        </div>
    </div>
    <div class="row">
        <div class="col-sm-8"><?php $text('address', 'Address', 255); ?></div>
        <div class="col-sm-4"><?php $text('city', 'City or town', 100); ?></div>
    </div>
    <div class="row">
        <div class="col-sm-4"><?php $text('manager', 'Manager', 120); ?></div>
        <div class="col-sm-4"><?php $text('phone', 'Phone', 40, 'tel'); ?></div>
        <div class="col-sm-4"><?php $text('email', 'Email', 150, 'email'); ?></div>
    </div>
    <div class="row">
        <div class="col-sm-8"><?php $text('opening_hours', 'Opening hours', 150); ?></div>
        <div class="col-sm-4">
            <div class="form-group">
                <label for="status">Status</label>
                <select class="form-control" id="status" name="status">
                    <option value="active">Open</option>
                    <option value="closed" <?= $value('status') === 'closed' ? 'selected' : '' ?>>Closed</option>
                </select>
                <span class="help-block">A closed branch can no longer sync. Its figures stay in the reports.</span>
            </div>
        </div>
    </div>
    <div class="form-group">
        <label for="notes">Notes</label>
        <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="2000"><?= esc($value('notes')) ?></textarea>
    </div>
    <button class="btn btn-primary">Save branch</button>
    <a class="btn btn-default" href="<?= base_url('branches' . ($branch === null ? '' : '/view/' . $branch->id)) ?>">Cancel</a>
<?= form_close() ?>
<?= view('partial/footer') ?>
