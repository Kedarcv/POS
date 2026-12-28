<?php
/**
 * @var list<array{name: string, items: int, own: int, fiscal: bool}> $categories
 */
?>
<?= view('partial/header') ?>

<h3><?= lang('Items.fiscal') ?></h3>
<?php if (session('success')) { ?><div class="alert alert-success"><?= esc(session('success')) ?></div><?php } ?>
<p><?= lang('Items.fiscal_help') ?></p>

<?= form_open('items/fiscal') ?>
<table class="table table-striped" style="max-width: 720px;">
    <thead><tr><th><?= lang('Items.fiscal_yes') ?></th><th><?= lang('Items.category') ?></th><th class="text-right"><?= lang('Items.fiscal_items') ?></th><th class="text-right"><?= lang('Items.fiscal_own') ?></th></tr></thead>
    <tbody>
        <?php foreach ($categories as $i => $category) { ?>
            <tr>
                <td><input type="checkbox" id="category_<?= $i ?>" name="categories[]" value="<?= esc($category['name'], 'attr') ?>" <?= $category['fiscal'] ? 'checked' : '' ?>></td>
                <td><label for="category_<?= $i ?>" style="font-weight: normal; margin: 0;"><?= esc($category['name'] !== '' ? $category['name'] : '-') ?></label></td>
                <td class="text-right"><?= $category['items'] ?></td>
                <td class="text-right"><?= $category['own'] ?: '' ?></td>
            </tr>
        <?php } ?>
    </tbody>
</table>
<button class="btn btn-primary"><?= lang('Common.submit') ?></button>
<a class="btn btn-default" href="<?= site_url('items') ?>"><?= lang('Common.close') ?></a>
<?= form_close() ?>

<?= view('partial/footer') ?>
