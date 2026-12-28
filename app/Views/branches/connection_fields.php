<?php
/**
 * @var string $address
 * @var bool   $catalogue
 * @var bool   $connected
 */
?>
<div class="form-group">
    <label for="address">Head office address</label>
    <input class="form-control" id="address" name="address" placeholder="https://pos.example.co.zw" value="<?= esc((string) old('address', $address, false), 'attr') ?>" required>
</div>
<div class="form-group">
    <label for="key">Connection key</label>
    <input class="form-control" id="key" name="key" type="password" autocomplete="off" <?= $connected ? 'placeholder="Leave empty to keep the current key"' : 'required' ?>>
</div>
<div class="checkbox">
    <label><input type="checkbox" name="catalogue" value="1" <?= $catalogue ? 'checked' : '' ?>> Use head office's items and prices. Items here with the same barcode are updated; quantities are never touched.</label>
</div>
