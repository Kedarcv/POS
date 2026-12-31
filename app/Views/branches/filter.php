<?php
/**
 * Period and branch, shared by the report pages.
 *
 * @var string       $from
 * @var string       $to
 * @var int|null     $branch_id
 * @var list<object> $branches
 */
?>
<label for="from">From</label> <input type="date" id="from" name="from" class="form-control input-sm" value="<?= esc($from, 'attr') ?>">
<label for="to">to</label> <input type="date" id="to" name="to" class="form-control input-sm" value="<?= esc($to, 'attr') ?>">
<select name="branch" class="form-control input-sm" aria-label="Branch">
    <option value="">All branches</option>
    <?php foreach ($branches as $b) { ?><option value="<?= $b->id ?>" <?= (int) $b->id === $branch_id ? 'selected' : '' ?>><?= esc($b->name) ?></option><?php } ?>
</select>
