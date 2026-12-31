<?php
/**
 * Who a job can be given to, with how busy each person is.
 *
 * @var list<array<string, mixed>> $workers  Print_workload::people()
 * @var int                        $selected 0 when nobody has the job yet
 */

use App\Libraries\Print_workload;

$groups = ['Print staff' => array_filter($workers, static fn (array $w): bool => $w['is_printer']), 'Other staff' => array_filter($workers, static fn (array $w): bool => ! $w['is_printer'])];
?>
<option value="0">-- Nobody yet --</option>
<?php foreach ($groups as $label => $people): ?>
    <?php if ($people !== []): ?>
        <optgroup label="<?= $label ?>">
            <?php foreach ($people as $worker): ?>
                <option value="<?= $worker['id'] ?>" <?= $worker['id'] === $selected ? 'selected' : '' ?>><?= esc($worker['name']) ?> (<?= Print_workload::describe($worker) ?>)<?= $worker['suggested'] ? ' ★ suggested' : '' ?></option>
            <?php endforeach; ?>
        </optgroup>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($selected > 0 && ! in_array($selected, array_column($workers, 'id'), true)): ?>
    <option value="<?= $selected ?>" selected>Someone who no longer has access to print jobs</option>
<?php endif; ?>
