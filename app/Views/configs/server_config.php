<?php
/**
 * @var string $server_role
 * @var string $server_address
 * @var bool   $server_catalogue
 * @var array{state:string,address:string,check:string,error:string,answered:bool}|null $server_join
 */
?>
<div style="max-width: 640px; margin-top: 20px;">
    <?php if ($server_role === 'hq') { ?>
        <h4>This install is the server</h4>
        <p>The other computers connect to <strong><?= esc(rtrim(base_url(), '/')) ?></strong>. When its address changes, enter the new one on each of them, on this same tab.</p>
        <a class="btn btn-default" href="<?= site_url('branches') ?>">Branches and keys</a>
    <?php } else { ?>
        <?php if ($server_join !== null) { ?><div class="alert alert-info">This computer is asking <?= esc($server_join['address']) ?> to let it in. <a class="alert-link" href="<?= site_url('branches/setup') ?>">See how it is going</a></div><?php } ?>
        <h4><?= $server_role === 'branch' ? 'Connected to a server' : 'Not connected to a server' ?></h4>
        <p>The server passes print jobs, stock and sales between your computers and branches. Nothing changes until the new address has answered, and nothing is lost while it is away.</p>
        <?= form_open('branches/setup') ?>
            <input type="hidden" name="role" value="branch">
            <?= view('branches/connection_fields', ['address' => $server_address, 'catalogue' => $server_catalogue, 'connected' => $server_role === 'branch']) ?>
            <button class="btn btn-primary"><?= $server_role === 'branch' ? 'Save' : 'Connect' ?></button>
            <a class="btn btn-default" href="<?= site_url('branches/setup') ?>">Connection status</a>
        <?= form_close() ?>
    <?php } ?>
</div>
