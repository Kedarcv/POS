<?php
/**
 * @var string $address
 * @var bool   $catalogue
 * @var bool   $connected
 */
?>
<div class="form-group">
    <label for="address">Server address</label>
    <div class="input-group">
        <input class="form-control" id="address" name="address" placeholder="https://pos.example.co.zw" value="<?= esc((string) old('address', $address, false), 'attr') ?>" required>
        <span class="input-group-btn"><button type="button" class="btn btn-default" id="test_server">Test</button></span>
    </div>
    <p class="help-block" id="test_server_result" role="status"></p>
</div>
<div class="form-group">
    <label for="key">Connection key</label>
    <input class="form-control" id="key" name="key" type="password" autocomplete="off" placeholder="Leave empty">
    <p class="help-block"><?= $connected ? 'This computer shows its key to the new address by itself. A new server has to approve it first; until then the current one stays in use.' : 'This computer makes its own key and shows it to the server. Fill this in only if you were given a key.' ?></p>
</div>
<div class="checkbox">
    <label><input type="checkbox" name="catalogue" value="1" <?= $catalogue ? 'checked' : '' ?>> Use the server's items and prices. Items here with the same barcode are updated; quantities are never touched.</label>
</div>
<script>
$(function () {
    $('#test_server').on('click', function () {
        var $result = $('#test_server_result').removeClass('text-success text-danger').text('Looking…');
        $.post({url: <?= json_encode(site_url('branches/test_server')) ?>, data: {address: $('#address').val()}, dataType: 'json'})
            .done(function (r) { $result.addClass(r.success ? 'text-success' : 'text-danger').text(r.message); })
            .fail(function () { $result.addClass('text-danger').text('The test did not work. Reload the page and try again.'); });
    });
});
</script>
