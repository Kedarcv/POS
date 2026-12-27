<?php
/**
 * @var list<object>       $targets
 * @var array<int, string> $locations
 */
?>
<?= view('partial/header') ?>
<?= view('branches/nav') ?>

<h3 style="margin-top:0;">Send stock to a branch</h3>
<?php if ($targets === []) { ?>
    <div class="alert alert-info">There is no other open branch to send to yet.</div>
<?php } else { ?>
<?= form_open('branches/transfers/send', ['id' => 'transfer_form', 'style' => 'max-width:860px;']) ?>
    <div class="row">
        <div class="col-sm-6 form-group">
            <label for="to">To</label>
            <select class="form-control" id="to" name="to" required>
                <option value="">Choose a branch</option>
                <?php foreach ($targets as $b) { ?><option value="<?= esc($b->code, 'attr') ?>" <?= old('to') === $b->code ? 'selected' : '' ?>><?= esc($b->name) ?></option><?php } ?>
            </select>
        </div>
        <div class="col-sm-6 form-group">
            <label for="location">Take from</label>
            <select class="form-control" id="location" name="location"><?php foreach ($locations as $id => $name) { ?><option value="<?= $id ?>" <?= (string) old('location') === (string) $id ? 'selected' : '' ?>><?= esc($name) ?></option><?php } ?></select>
        </div>
    </div>
    <div class="form-group" style="position:relative;">
        <label for="find">Add an item</label>
        <input class="form-control" id="find" autocomplete="off" placeholder="Scan a barcode or type a name">
        <div id="found" class="list-group" style="position:absolute;left:0;right:0;z-index:20;max-height:280px;overflow:auto;"></div>
    </div>
    <div class="panel panel-default">
        <table class="table" style="margin:0;">
            <thead><tr><th>Item</th><th class="text-right">In stock</th><th style="width:150px;">Send</th><th></th></tr></thead>
            <tbody id="lines"><tr id="empty"><td colspan="4" class="text-muted">No items added yet.</td></tr></tbody>
        </table>
    </div>
    <div class="form-group"><label for="note">Note</label><input class="form-control" id="note" name="note" maxlength="255" value="<?= esc((string) old('note', '', false), 'attr') ?>"></div>
    <button class="btn btn-primary" id="send" disabled>Send stock</button>
    <a class="btn btn-default" href="<?= base_url('branches/transfers') ?>">Cancel</a>
<?= form_close() ?>
<script>
    $(function() {
        var timer, latest = 0, items = [];
        var $found = $('#found'), $lines = $('#lines');

        function refresh() {
            var any = $lines.find('tr.line').length > 0;
            $('#empty').toggle(!any);
            $('#send').prop('disabled', !any);
        }
        function add(item) {
            var $row = $lines.find('tr.line[data-id="' + item.id + '"]');
            if ($row.length) {
                var $q = $row.find('input');
                $q.val((parseFloat($q.val()) || 0) + 1);
            } else {
                $row = $('<tr class="line">').attr('data-id', item.id);
                $('<td>').text(item.name + ' ').append($('<span class="text-muted">').text(item.number)).appendTo($row);
                $('<td class="text-right">').text(item.quantity).appendTo($row);
                $('<td>').append($('<input class="form-control text-right" inputmode="decimal" required>').attr({name: 'quantity[' + item.id + ']', 'aria-label': 'Send ' + item.name}).val(1)).appendTo($row);
                $('<td class="text-right">').append($('<button type="button" class="btn btn-default btn-sm">Remove</button>').click(function() { $row.remove(); refresh(); })).appendTo($row);
                $lines.append($row);
            }
            $('#find').val('').focus();
            $found.empty();
            items = [];
            refresh();
            $row.find('input').select();
        }
        function search(then) {
            var id = ++latest, term = $.trim($('#find').val());
            if (term === '') { $found.empty(); items = []; return; }
            $.getJSON('<?= base_url('branches/transfers/items') ?>', {q: term, location: $('#location').val()}, function(result) {
                if (id !== latest) return;
                items = result;
                $found.empty();
                if (then && result.length === 1) { add(result[0]); return; }
                if (!result.length) $('<div class="list-group-item text-muted">').text('Nothing in stock matches "' + term + '".').appendTo($found);
                $.each(result, function(i, item) {
                    $('<a href="#" class="list-group-item">').text(item.name + '  ' + item.number + '  (' + item.quantity + ' in stock)').click(function(e) { e.preventDefault(); add(item); }).appendTo($found);
                });
            });
        }
        $('#find').on('input', function() { clearTimeout(timer); timer = setTimeout(search, 200); }).on('keydown', function(e) {
            if (e.which === 13) { e.preventDefault(); clearTimeout(timer); search(true); }
        });
        // Quantities belong to one location.
        $('#location').change(function() { $lines.find('tr.line').remove(); $found.empty(); refresh(); });
        $('#transfer_form').submit(function() { $('#send').prop('disabled', true); });
    });
</script>
<?php } ?>
<?= view('partial/footer') ?>
