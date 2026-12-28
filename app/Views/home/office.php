<?php
/**
 * @var array $menu
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<h3 class="text-center"><?= lang('Common.welcome_message') ?></h3>

<div id="office_module_list">
    <?php foreach (array_merge(...array_column($menu, 'items')) as $page) { ?>
        <div class="module_item" title="<?= lang("Module.{$page}_desc") ?>">
            <a href="<?= base_url($page) ?>"><img src="<?= base_url("images/menubar/{$page}.svg") ?>" style="border-width: 0; height: 64px; max-width: 64px;" alt=""></a>
            <a href="<?= base_url($page) ?>"><?= lang("Module.{$page}") ?></a>
        </div>
    <?php } ?>
</div>

<?= view('partial/footer') ?>
