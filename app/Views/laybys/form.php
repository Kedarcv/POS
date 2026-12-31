<?php
/**
 * Layby Form — Create / Edit
 *
 * @var string $title
 * @var object|null $layby
 * @var array $customers
 * @var array $employees
 * @var array<int, string> $places       only for a new one: where the goods come from
 * @var bool               $change_price
 * @var int                $person_id
 */

use App\Libraries\Customer_tab;

$isEdit = $layby && ! empty($layby->id);
$fixed  = $isEdit && (int) $layby->sale_id > 0;
$lines  = array_values(array_filter((array) old('items', []), 'is_array'));
?>

<?= view('partial/header') ?>

<div class="row" style="margin-bottom: 10px;">
    <div class="col-xs-12">
        <a href="<?= base_url('laybys') ?>" class="btn btn-default btn-sm"><i class="glyphicon glyphicon-arrow-left"></i> Back to Laybys</a>
    </div>
</div>

<div class="row" style="margin-bottom: 12px;">
    <div class="col-xs-12">
        <h3 style="margin: 0;"><i class="glyphicon glyphicon-calendar"></i> <?= esc($title) ?></h3>
    </div>
</div>

<?php if (session()->has('error')): ?>
<div class="alert alert-danger"><?= esc(session('error')) ?></div>
<?php endif; ?>

<?php if (session()->has('message')): ?>
<div class="alert alert-success"><?= session('message') ?></div>
<?php endif; ?>

<?php if (validation_errors()): ?>
<div class="alert alert-danger"><?= validation_errors() ?></div>
<?php endif; ?>

<div class="row">
    <div class="col-xs-12">
        <?= form_open('laybys/save', ['id' => 'layby_form', 'class' => 'form-horizontal']) ?>

        <?php if ($isEdit): ?>
            <input type="hidden" name="id" value="<?= $layby->id ?>" />
        <?php endif; ?>

        <!-- Customer + Salesperson -->
        <div class="form-group">
            <div class="col-xs-6">
                <label class="control-label">Customer <span style="color:red;">*</span></label>
                <select name="customer_id" id="customer_id" class="form-control selectpicker" data-live-search="true" data-size="10" data-style="" data-style-base="form-control" <?= $fixed ? 'disabled' : 'required' ?>>
                    <option value="">-- Select Customer --</option>
                    <?php foreach ($customers as $c): ?>
                    <option value="<?= $c->person_id ?>" <?= ((int) ($isEdit ? $layby->customer_id : old('customer_id')) === (int) $c->person_id) ? 'selected' : '' ?>>
                        <?= esc($c->first_name . ' ' . $c->last_name) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-xs-6">
                <label class="control-label">Salesperson</label>
                <select name="employee_id" class="form-control">
                    <option value="">-- Select Salesperson --</option>
                    <?php foreach ($employees as $e): ?>
                    <option value="<?= $e->person_id ?>" <?= ((int) ($isEdit ? $layby->employee_id : old('employee_id', $person_id)) === (int) $e->person_id) ? 'selected' : '' ?>>
                        <?= esc($e->first_name . ' ' . $e->last_name) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <?php if (! $isEdit): ?>
        <!-- What is put on layby -->
        <div class="panel panel-primary" id="layby_goods">
            <div class="panel-heading"><strong><i class="glyphicon glyphicon-shopping-cart"></i> Goods on this layby</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-8">
                        <label for="layby_item">Add an item</label>
                        <input type="text" id="layby_item" class="form-control input-lg" autocomplete="off" placeholder="Type a name or number, or scan the barcode">
                        <small class="text-danger" id="layby_item_problem" role="alert"></small>
                    </div>
                    <div class="col-sm-4">
                        <label for="location_id">Take the goods from</label>
                        <select name="location_id" id="location_id" class="form-control input-lg">
                            <?php foreach ($places as $place => $name): ?><option value="<?= (int) $place ?>" <?= (int) old('location_id') === (int) $place ? 'selected' : '' ?>><?= esc($name) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
            <table class="table" style="margin-bottom:0;">
                <thead><tr><th>Item</th><th style="width:130px;">How many</th><th style="width:150px;">Price each</th><th class="text-right" style="width:120px;">Total</th><th style="width:50px;"></th></tr></thead>
                <tbody id="layby_lines"></tbody>
            </table>
            <div class="panel-footer">The goods leave stock when you create the layby. Cancelling the layby puts them back.</div>
        </div>
        <?php endif; ?>

        <!-- Total Amount + Deposit -->
        <div class="form-group">
            <div class="col-xs-4">
                <label class="control-label">Total Amount (<?= esc($config['currency_symbol']) ?>) <span style="color:red;">*</span></label>
                <input type="number" step="0.01" name="total_amount" id="total_amount" class="form-control"
                       value="<?= $isEdit ? $layby->total_amount : '0.00' ?>" <?= ! $isEdit || $fixed ? 'readonly' : 'required' ?> />
                <?php if ($fixed): ?><small class="text-muted">Set by the goods on it.</small><?php elseif (! $isEdit): ?><small class="text-muted">Added up from the goods.</small><?php endif; ?>
            </div>
            <div class="col-xs-4">
                <label class="control-label">Deposit Amount (<?= esc($config['currency_symbol']) ?>)</label>
                <input type="number" step="0.01" min="0" name="deposit_amount" id="deposit_amount" class="form-control" <?= $fixed ? 'readonly' : '' ?>
                       value="<?= $isEdit ? $layby->deposit_amount : set_value('deposit_amount', '0.00') ?>" />
            </div>
            <div class="col-xs-4">
                <label class="control-label">Interest Rate (%)</label>
                <input type="number" step="0.01" name="interest_rate" id="interest_rate" class="form-control"
                       value="<?= $isEdit ? $layby->interest_rate : set_value('interest_rate', '0.00') ?>" />
            </div>
        </div>

        <?php if (! $isEdit): ?>
        <div class="form-group" id="deposit_how" hidden>
            <div class="col-xs-4">
                <label class="control-label" for="deposit_method">Deposit paid by</label>
                <select name="deposit_method" id="deposit_method" class="form-control">
                    <?php foreach (Customer_tab::METHODS as $method): ?><option value="<?= $method ?>" <?= old('deposit_method') === $method ? 'selected' : '' ?>><?= esc(lang('Sales.' . $method)) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-xs-4" id="deposit_reference_field" hidden>
                <label class="control-label" for="deposit_reference">Payment reference</label>
                <input type="text" name="deposit_reference" id="deposit_reference" class="form-control" maxlength="40" value="<?= esc((string) old('deposit_reference'), 'attr') ?>">
            </div>
        </div>
        <?php endif; ?>

        <!-- Installments + Frequency + Dates -->
        <div class="form-group">
            <div class="col-xs-3">
                <label class="control-label">Installments <span style="color:red;">*</span></label>
                <input type="number" min="1" name="installment_count" id="installment_count" class="form-control"
                       value="<?= $isEdit ? $layby->installment_count : set_value('installment_count', '1') ?>" required />
            </div>
            <div class="col-xs-3">
                <label class="control-label">Frequency <span style="color:red;">*</span></label>
                <select name="frequency" id="frequency" class="form-control" required>
                    <option value="weekly" <?= (($isEdit ? $layby->frequency : old('frequency')) === 'weekly') ? 'selected' : '' ?>>Weekly</option>
                    <option value="biweekly" <?= (($isEdit ? $layby->frequency : old('frequency')) === 'biweekly') ? 'selected' : '' ?>>Bi-weekly</option>
                    <option value="monthly" <?= (($isEdit ? $layby->frequency : old('frequency', 'monthly')) === 'monthly') ? 'selected' : '' ?>>Monthly</option>
                </select>
            </div>
            <div class="col-xs-3">
                <label class="control-label">Start Date <span style="color:red;">*</span></label>
                <input type="date" name="start_date" id="start_date" class="form-control"
                       value="<?= $isEdit ? $layby->start_date : set_value('start_date', date('Y-m-d')) ?>" required />
            </div>
            <div class="col-xs-3">
                <label class="control-label">Document Signed</label>
                <select name="document_signed" class="form-control">
                    <option value="0" <?= ($isEdit && ! $layby->document_signed) ? 'selected' : '' ?>>No</option>
                    <option value="1" <?= ($isEdit ? $layby->document_signed : old('document_signed')) ? 'selected' : '' ?>>Yes</option>
                </select>
            </div>
        </div>

        <!-- Calculated Summary -->
        <div class="panel panel-default" style="margin: 15px 0;">
            <div class="panel-heading"><strong>Payment Summary</strong></div>
            <div class="panel-body" style="padding: 10px 15px;">
                <div class="row">
                    <div class="col-xs-3"><strong>Interest Amount:</strong> <span id="calc_interest"></span></div>
                    <div class="col-xs-3"><strong>Total with Interest:</strong> <span id="calc_total"></span></div>
                    <div class="col-xs-3"><strong>Balance:</strong> <span id="calc_balance"></span></div>
                    <div class="col-xs-3"><strong>Per Installment:</strong> <span id="calc_per_installment"></span></div>
                </div>
            </div>
        </div>

        <!-- Notes -->
        <div class="form-group">
            <div class="col-xs-12">
                <label class="control-label">Notes</label>
                <textarea name="notes" class="form-control" rows="3" placeholder="Optional notes about this layby"><?= esc((string) ($isEdit ? $layby->notes : old('notes'))) ?></textarea>
            </div>
        </div>

        <div class="form-group">
            <div class="col-xs-12">
                <button type="submit" class="btn btn-success"><i class="glyphicon glyphicon-ok"></i> <?= $isEdit ? 'Update Layby' : 'Create Layby' ?></button>
                <a href="<?= base_url('laybys') ?>" class="btn btn-default">Cancel</a>
            </div>
        </div>

        <?= form_close() ?>
    </div>
</div>

<script type="text/javascript">
$(document).ready(function() {
    const currencySymbol = <?= json_encode($config['currency_symbol']) ?>;

    function recalculate() {
        var total = parseFloat($('#total_amount').val()) || 0;
        var deposit = parseFloat($('#deposit_amount').val()) || 0;
        var rate = parseFloat($('#interest_rate').val()) || 0;
        var count = parseInt($('#installment_count').val()) || 1;

        var interestAmt = total * (rate / 100);
        var totalWithInterest = total + interestAmt;
        var balance = totalWithInterest - deposit;
        var perInstallment = count > 0 ? balance / count : balance;

        $('#calc_interest').text(currencySymbol +  interestAmt.toFixed(2));
        $('#calc_total').text(currencySymbol +  totalWithInterest.toFixed(2));
        $('#calc_balance').text(currencySymbol +  Math.max(0, balance).toFixed(2));
        $('#calc_per_installment').text(currencySymbol +  perInstallment.toFixed(2));
    }

    $('#total_amount, #deposit_amount, #interest_rate, #installment_count').on('input change', recalculate);
    recalculate();
<?php if (! $isEdit): ?>

    /* The goods. */
    const mayPrice = <?= $change_price ? 'true' : 'false' ?>, searchUrl = <?= json_encode(site_url('laybys/items')) ?>;
    const $lines = $('#layby_lines'), $search = $('#layby_item');
    let count = 0;
    const number = function (value) { return Math.round((parseFloat(value) || 0) * 1000) / 1000; };

    function addUp() {
        let total = 0;
        $lines.find('tr.good').each(function () {
            const $row = $(this), many = number($row.find('.many').val()), sum = Math.round(many * number($row.find('.price').val()) * 100) / 100;
            const stock = $row.data('stock'), here = stock ? number(stock[$('#location_id').val()]) : null;
            total += sum;
            $row.find('.sum').text(currencySymbol + sum.toFixed(2));
            $row.find('.left').attr('class', 'left ' + (here !== null && many > here ? 'text-danger' : 'text-muted'))
                .text(here === null ? '' : many > here ? 'The system only has ' + here + ' there. Check before you go on.' : here + ' there now, ' + number(here - many) + ' left after this.');
        });
        $lines.find('.none').toggle($lines.find('tr.good').length === 0);
        $('#total_amount').val(total.toFixed(2));
        $('#deposit_how').prop('hidden', number($('#deposit_amount').val()) <= 0);
        $('#deposit_reference_field').prop('hidden', $('#deposit_method').val() === 'cash');
        recalculate();
    }
    function addItem(item, quantity, price) {
        const $same = $lines.find('tr.good').filter(function () { return $(this).data('item') === item.value; }).first();
        if ($same.length) {
            const $many = $same.find('.many');
            $many.val(number(number($many.val()) + number(quantity || 1)));
            addUp();
            return;
        }
        const name = 'items[' + (count++) + ']';
        const hidden = function (key, value) { return $('<input type="hidden">').attr('name', name + '[' + key + ']').val(value); };
        $('<tr class="good">').data({item: item.value, stock: item.stock}).append(
            $('<td>').append($('<strong>').text(item.label), '<br>', $('<small class="left">'), hidden('item_id', item.value), hidden('label', item.label), hidden('stock', JSON.stringify(item.stock))),
            $('<td>').append($('<input type="number" class="form-control many" min="0.001" step="0.001" required aria-label="How many">').attr('name', name + '[quantity]').val(quantity || 1)),
            $('<td>').append($('<input type="number" class="form-control price" min="0" step="0.01" required aria-label="Price each">').attr('name', name + '[price]').prop('readonly', !mayPrice).val(number(price === undefined ? item.price : price).toFixed(2))),
            $('<td class="text-right sum" style="vertical-align:middle;">'),
            $('<td>').append($('<button type="button" class="btn btn-default remove" title="Remove" aria-label="Remove"><span class="glyphicon glyphicon-trash"></span></button>'))
        ).appendTo($lines);
        addUp();
    }
    $lines.append('<tr class="none"><td colspan="5" class="text-center text-muted">Nothing added yet.</td></tr>');
    $lines.on('input change', 'input', addUp).on('click', '.remove', function () { $(this).closest('tr').remove(); addUp(); });
    $('#location_id, #deposit_method').on('change', addUp);
    $('#deposit_amount').on('input change', addUp);

    function choose(item) { $search.val(''); $('#layby_item_problem').text(''); addItem(item); }
    $search.autocomplete({
        source: searchUrl, minLength: 0, delay: 200,
        focus: function () { return false; },
        response: function (event, ui) { $('#layby_item_problem').text(ui.content.length ? '' : 'No item matches that.'); },
        select: function (event, ui) { choose(ui.item); return false; }
    }).on('focus click', function () { if (this.value === '') { $(this).autocomplete('search', ''); } });
    $search.autocomplete('instance')._renderItem = function (list, item) {
        const here = item.stock ? number(item.stock[$('#location_id').val()]) + ' in ' + $('#location_id option:selected').text() : 'Service';
        return $('<li>').append($('<div>').text(item.label).append($('<small style="display:block;opacity:.8;">').text(currencySymbol + item.price.toFixed(2) + ' · ' + here))).appendTo(list);
    };
    /* The barcode reader presses Enter before the list is there. */
    $search.on('keydown', function (event) {
        if (event.key !== 'Enter') { return; }
        event.preventDefault();
        const term = this.value.trim();
        if (term === '' || $search.autocomplete('widget').find('.ui-state-active').length) { return; }
        $search.autocomplete('close');
        $.getJSON(searchUrl, {term: term}).done(function (found) {
            if ($search.val().trim() !== term) { return; }
            const exact = found.filter(function (row) { return row.number === term; });
            if (exact.length === 1 || found.length === 1) { choose(exact[0] || found[0]); $search.autocomplete('close'); return; }
            $('#layby_item_problem').text(found.length ? '' : 'No item matches that.');
        });
    });
    $('#layby_form').on('submit', function (event) {
        if ($lines.find('tr.good').length === 0) {
            event.preventDefault();
            $('#layby_item_problem').text('Add the goods the customer is putting on layby.');
            $search.trigger('focus');
            return;
        }
        $(this).find('button[type=submit]').prop('disabled', true);
    });
    <?php foreach ($lines as $line): $stock = json_decode((string) ($line['stock'] ?? 'null'), true); ?>
    addItem(<?= json_encode(['value' => (int) ($line['item_id'] ?? 0), 'label' => (string) ($line['label'] ?? ''), 'price' => (float) ($line['price'] ?? 0), 'stock' => $stock === null ? null : (object) $stock], JSON_HEX_TAG | JSON_HEX_AMP | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>, <?= (float) ($line['quantity'] ?? 1) ?>);
    <?php endforeach; ?>
    addUp();
<?php endif; ?>
});
</script>

<?= view('partial/footer') ?>
