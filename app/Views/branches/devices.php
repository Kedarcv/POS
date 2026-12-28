<?php
/**
 * At the server: computers asking to connect.
 *
 * @var list<object>             $devices
 * @var array<int, list<object>> $places     branches each one may work as
 * @var string                   $free_code
 * @var int                      $open_until
 * @var list<object>             $branches
 */
$shops = array_filter($branches, static fn (object $b): bool => $b->status === 'active');
?>
<div class="panel panel-<?= $devices === [] ? 'default' : 'primary' ?>">
    <div class="panel-heading">New computers</div>
    <div class="panel-body">
        <?php if ($open_until > 0) { ?>
            <p class="text-warning"><strong>New computers join by themselves until <?= esc(date('H:i', $open_until)) ?>.</strong> Anyone who has the address can join until then, so close this when you have finished installing.</p>
            <?= form_open('branches/devices/door') ?><input type="hidden" name="hours" value="0"><button class="btn btn-warning btn-sm">Close now</button><?= form_close() ?>
        <?php } else { ?>
            <?= form_open('branches/devices/door', ['class' => 'form-inline']) ?>
                <span>Install the app on a computer and it asks to connect by itself. Approve it here, or let new ones in without asking for</span>
                <select class="form-control input-sm" name="hours" aria-label="How long"><option value="1">1 hour</option><option value="8">8 hours</option></select>
                <button class="btn btn-default btn-sm">Start</button>
            <?= form_close() ?>
        <?php } ?>
    </div>
    <?php foreach ($devices as $d) {
        $id = (int) $d->id; ?>
        <div class="panel-body" style="border-top:1px solid #ddd;">
            <p><strong><?= esc($d->name) ?></strong> wants to connect. Check code <strong style="font-family:monospace;font-size:18px;"><?= esc($d->check) ?></strong>
                <br><small class="text-muted">From <?= esc($d->ip_address) ?>, asked <?= esc(to_datetime(strtotime($d->created_at))) ?>. Approve it only if the same code is shown on your computer.</small></p>
            <?= form_open('branches/devices/' . $id) ?>
                <div class="row">
                    <?php if ($places[$id] !== []) { ?>
                    <div class="col-sm-3 form-group"><label for="place_<?= $id ?>">This is</label>
                        <select class="form-control device_place" id="place_<?= $id ?>" name="branch_id">
                            <option value="0">A new branch or computer</option>
                            <?php foreach ($places[$id] as $b) { ?><option value="<?= (int) $b->id ?>" <?= (int) $b->id === $d->branch ? 'selected' : '' ?>><?= esc($b->name) ?></option><?php } ?>
                        </select></div>
                    <?php } ?>
                    <div class="device_new">
                        <div class="col-sm-3 form-group"><label for="name_<?= $id ?>">Name</label><input class="form-control" id="name_<?= $id ?>" name="name" maxlength="120" value="<?= esc($d->name, 'attr') ?>"></div>
                        <div class="col-sm-2 form-group"><label for="code_<?= $id ?>">Short code</label><input class="form-control" id="code_<?= $id ?>" name="code" maxlength="8" value="<?= esc($d->wanted_code === '' ? $free_code : $d->wanted_code, 'attr') ?>" <?= $d->wanted_code === '' ? '' : 'readonly title="It is part of this computer\'s job numbers"' ?>></div>
                        <div class="col-sm-2 form-group"><label for="shop_<?= $id ?>">Stock</label>
                            <select class="form-control" id="shop_<?= $id ?>" name="shop_code"><option value="">Has its own</option>
                                <?php foreach ($shops as $b) {
                                    if ($b->shop_code === '') { ?><option value="<?= esc($b->code, 'attr') ?>">Same shop as <?= esc($b->name) ?></option><?php }
                                    } ?></select></div>
                        <div class="col-sm-2 form-group"><label for="print_<?= $id ?>">Print jobs made at</label>
                            <select class="form-control" id="print_<?= $id ?>" name="print_code"><option value="">This computer</option>
                                <?php foreach ($shops as $b) { ?><option value="<?= esc($b->code, 'attr') ?>"><?= esc($b->name) ?></option><?php } ?></select></div>
                    </div>
                </div>
                <button class="btn btn-primary" name="answer" value="approve">Approve</button>
                <button class="btn btn-default" name="answer" value="refuse">Refuse</button>
            <?= form_close() ?>
        </div>
    <?php } ?>
</div>
<script>
$(function () {
    $('.device_place').on('change', function () { $(this).closest('form').find('.device_new').toggle(this.value === '0'); }).trigger('change');
});
</script>
