<?php
/**
 * This computer is asking the server to let it in.
 *
 * @var array{state:string,address:string,check:string,error:string,answered:bool} $join
 */
$refused = $join['state'] === 'refused';
?>
<div class="alert alert-<?= $refused ? 'danger' : 'info' ?>">
    <?php if ($refused) { ?>
        <strong>The server refused this computer.</strong> Ask whoever looks after <?= esc($join['address']) ?>, then connect again below.
    <?php } elseif ($join['error'] !== '') { ?>
        <strong>Trying to connect to <?= esc($join['address']) ?>.</strong> <?= esc($join['error']) ?> It tries again every minute, and the till works as usual meanwhile.
    <?php } elseif (! $join['answered']) { ?>
        <strong>Connecting to <?= esc($join['address']) ?>&hellip;</strong> This takes a few seconds while the background worker is running.
    <?php } else { ?>
        <strong>Waiting to be let in.</strong> On the server, open <strong>Branches</strong> and approve the computer with check code
        <strong style="font-family:monospace;font-size:18px;"><?= esc($join['check']) ?></strong>. This computer then connects by itself.
    <?php } ?>
    <?= form_open('branches/setup', ['style' => 'display:inline-block;margin-left:8px;']) ?>
        <input type="hidden" name="role" value="cancel"><button class="btn btn-default btn-sm"><?= $refused ? 'Close' : 'Stop asking' ?></button>
    <?= form_close() ?>
</div>
<?php if (! $refused) { ?><script>setTimeout(function () { if (!$('input:focus').length) { location.reload(); } }, 10000);</script><?php } ?>
