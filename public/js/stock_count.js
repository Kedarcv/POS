/* Stock taking with a barcode scanner, which types a code and presses Enter. */
(function ($) {
    'use strict';
    const page = window.stockCount;
    const lines = new Map();
    const waiting = [];
    let busy = false;
    let audio = null;
    let adding = null;

    const call = (path, data) => $.post({url: `${page.url}/${path}/${page.id}`, data: data, dataType: 'json'});
    const number = (value) => String(Math.round(Number(value) * 1000) / 1000);
    const focus = () => { if (!$('.modal.in').length) { $('#scan_text').trigger('focus'); } };

    function beep(good) {
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            const tone = audio.createOscillator();
            const volume = audio.createGain();
            tone.connect(volume);
            volume.connect(audio.destination);
            tone.frequency.value = good ? 1200 : 240;
            volume.gain.value = 0.2;
            tone.start();
            tone.stop(audio.currentTime + (good ? 0.08 : 0.4));
        } catch (e) { /* no sound on this computer */ }
    }

    function say(text, good) {
        $('#scan_message').text(text).attr('class', good ? 'text-success' : 'text-danger');
    }

    function draw(line, first) {
        lines.set(Number(line.item_id), line);
        const difference = Number(line.quantity) - Number(line.expected);
        const $row = $('<tr>').attr('data-item', line.item_id)
            .append($('<td>').text(line.name).append($('<br>'), $('<small class="text-muted">').text(line.category)))
            .append($('<td>').text(line.item_number || ''))
            .append($('<td>').append($('<input type="text" inputmode="decimal" class="form-control input-sm line-quantity">').attr('aria-label', `Quantity of ${line.name}`).val(number(line.quantity))))
            .append($('<td class="text-right">').text(number(line.expected)))
            .append($('<td class="text-right">').text(page.isCount ? (difference > 0 ? '+' : '') + number(difference) : '').toggleClass('text-danger', page.isCount && difference < 0))
            .append($('<td class="text-right">').append($('<button type="button" class="btn btn-default btn-xs remove-line">Remove</button>')));
        const $old = $(`#scan_lines tr[data-item="${Number(line.item_id)}"]`);
        if ($old.length && !first) {
            $old.replaceWith($row);
        } else {
            $old.remove();
            $('#scan_lines tbody').prepend($row);
        }
        $('#line_count').text(lines.size);
    }

    function saved(answer, first) {
        if (!answer.success) {
            beep(false);
            say(answer.message, false);
            return false;
        }
        draw(answer.line, first);
        return true;
    }

    const lost = () => { beep(false); say('Could not reach the server. That scan was not counted: scan it again.', false); };

    function add(item) {
        $('#scan_choices').prop('hidden', true);
        return call('scan', {item_id: item.item_id}).done((answer) => {
            if (saved(answer, true)) {
                beep(true);
                say(`${answer.line.name}: ${number(answer.line.quantity)}`, true);
            }
        }).fail(lost);
    }

    function choose(text, answer) {
        beep(false);
        say(answer.items.length ? (answer.exact ? 'More than one item has this barcode. Choose one:' : `"${text}" is not a barcode in the system. Did you mean:`) : `"${text}" is not in the system.${page.canAdd ? ' It is on the list below: add it when you are ready.' : ''}`, false);
        const $list = $('#scan_choices').empty().prop('hidden', !answer.items.length);
        answer.items.forEach((item) => {
            $('<button type="button" class="list-group-item">').text(`${item.name}${item.item_number ? ' · ' + item.item_number : ''} · ${number(item.on_hand)} in the system`).on('click', () => { add(item).always(focus); }).appendTo($list);
        });
        if (page.canAdd && !answer.exact && (!answer.items.length || /^\d{6,}$/.test(text))) { remember(text); }
    }

    // Kept for later: opening the form by itself would catch the next scans in its boxes.
    function remember(text) {
        const known = $('#scan_unknown button').filter(function () { return $(this).data('text') === text; });
        if (known.length) { return; }
        $('<button type="button" class="btn btn-default btn-sm" style="margin:0 6px 6px 0;">').data('text', text).text(`Add ${text}`).on('click', function () { openNew(text, $(this)); }).appendTo('#scan_unknown');
        $('#scan_unknown').prop('hidden', false);
    }

    function openNew(text, $button) {
        adding = $button || null;
        const isCode = /^[0-9A-Za-z\-.]*\d[0-9A-Za-z\-.]*$/.test(text);
        const form = $('#new_item_form')[0];
        const category = $('#ni_category').val();
        form.reset();
        $('#ni_category').val(category);
        $('#ni_number').val(isCode ? text : '');
        $('#ni_name').val(isCode ? '' : text);
        $('#new_item_error').prop('hidden', true);
        $('#new_item_modal').modal('show');
    }

    // One scan at a time, in order, however fast they come.
    function next() {
        if (busy || !waiting.length || $('.modal.in').length) { return; }
        busy = true;
        const text = waiting.shift();
        $.getJSON(`${page.url}/find/${page.id}`, {text: text}).then((answer) => {
            if (answer.exact && answer.items.length === 1) { return add(answer.items[0]); }
            choose(text, answer);
        }, lost).always(() => { busy = false; next(); });
    }

    $('#scan_form').on('submit', (e) => {
        e.preventDefault();
        const text = $('#scan_text').val().trim();
        $('#scan_text').val('');
        if (text) { waiting.push(text); next(); }
    });

    $('#scan_lines').on('change', '.line-quantity', function () {
        const item = Number($(this).closest('tr').data('item'));
        call('quantity', {item_id: item, quantity: $(this).val()}).done((answer) => {
            if (!saved(answer, false)) { draw(lines.get(item), false); }
        }).fail(() => { draw(lines.get(item), false); lost(); });
    }).on('keydown', '.line-quantity', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); $(this).trigger('blur'); focus(); }
    }).on('click', '.remove-line', function () {
        const item = Number($(this).closest('tr').data('item'));
        call('remove', {item_id: item}).done((answer) => {
            if (!answer.success) { say(answer.message, false); return; }
            lines.delete(item);
            $(`#scan_lines tr[data-item="${item}"]`).remove();
            $('#line_count').text(lines.size);
            focus();
        }).fail(lost);
    });

    $('#new_item_button').on('click', () => openNew($('#scan_text').val().trim()));
    $('#new_item_modal').on('shown.bs.modal', () => $($('#ni_name').val() ? '#ni_category' : '#ni_name').trigger('focus')).on('hidden.bs.modal', () => { focus(); next(); });
    // A scanner presses Enter after the code: go to the next box instead of saving half a form.
    $('#new_item_form').on('keydown', '#ni_number', (e) => { if (e.key === 'Enter') { e.preventDefault(); $('#ni_name').trigger('focus'); } });
    $('#new_item_form').on('submit', function (e) {
        e.preventDefault();
        const $button = $(this).find('[type=submit]').prop('disabled', true);
        const data = {};
        $(this).serializeArray().forEach((field) => { data[field.name] = field.value; });
        call('item', data).done((answer) => {
            if (!answer.success) { $('#new_item_error').prop('hidden', false).text(answer.message); return; }
            if (adding) { adding.remove(); adding = null; }
            $('#scan_unknown').prop('hidden', !$('#scan_unknown button').length);
            draw(answer.line, true);
            beep(true);
            say(`${answer.line.name} was added to the system: ${number(answer.line.quantity)}`, true);
            $('#new_item_modal').modal('hide');
        }).fail(() => $('#new_item_error').prop('hidden', false).text('Could not reach the server. Nothing was saved.')).always(() => $button.prop('disabled', false));
    });

    $('#finish_form').on('submit', () => window.confirm($('#empty_the_rest').is(':checked')
        ? 'Update stock now, and set everything that was not scanned to 0?'
        : `Update stock for ${lines.size} item${lines.size === 1 ? '' : 's'} now?`));
    $('#cancel_form').on('submit', () => window.confirm('Throw this list away? Stock will not change.'));

    page.lines.slice().reverse().forEach((line) => draw(line, true));
    focus();
})(jQuery);
