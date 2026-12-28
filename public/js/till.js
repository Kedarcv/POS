/* The sales register: taking payment, change, EcoCash, and the print shop. */
(function ($) {
    'use strict';

    const T = window.TILL;
    const L = T.labels;
    const scale = Math.pow(10, T.decimals);
    const round = (n) => Math.round((n + Number.EPSILON * Math.sign(n)) * scale) / scale;

    // "1,234.50" and "1.234,50" both become 1234.5, depending on the shop's locale.
    function parseAmount(text) {
        const normal = String(text || '').split('').filter((c) => /[0-9-]/.test(c) || c === T.decimalPoint).join('').replace(T.decimalPoint, '.');
        const value = parseFloat(normal);
        return isNaN(value) ? 0 : round(value);
    }

    const toInput = (n) => round(n).toFixed(T.decimals).replace('.', T.decimalPoint);

    // T.money is 1234.5 as the server prints it; reuse its symbol and side.
    const symbol = T.money.match(/^([^0-9-]*).*?([^0-9]*)$/);
    function money(n) {
        const text = Math.abs(round(n)).toFixed(T.decimals).split('.');
        const thousands = /[0-9][^0-9][0-9]{3}/.test(T.money) ? (T.decimalPoint === ',' ? '.' : ',') : '';
        const whole = text[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousands);
        return (n < 0 ? '-' : '') + symbol[1] + whole + (text[1] ? T.decimalPoint + text[1] : '') + symbol[2];
    }

    /* ---------- Payment panel ---------- */

    function paymentPanel() {
        const $form = $('#add_payment_form');
        $('.delete_payment_button').on('click', function () {
            $.post(T.urls.deletePayment + $(this).data('payment-id'), () => { window.location.href = T.urls.sales; });
        });
        $('#finish_sale_button').on('click', function () {
            $(this).prop('disabled', true);
            $('#buttons_form').attr('action', T.urls.complete).trigger('submit');
        });
        if (!$form.length) {
            return;
        }

        const $amount = $('#amount_tendered');
        const $button = $('#add_payment_button');
        let sending = false;
        let poll = null;

        const type = () => $('#payment_types').val();
        const is = (name) => type() === T.types[name];
        const due = () => (is('cash') && T.cashMode ? T.cashDue : T.due);
        const refund = T.due < 0;
        const covers = () => (refund ? parseAmount($amount.val()) <= due() : parseAmount($amount.val()) >= due());

        function choose(name, focus) {
            stopPolling();
            $('#payment_types').val(name);
            $('.till-method').each(function () {
                $(this).attr('aria-checked', String($(this).data('type') === name));
            });

            const byCode = T.referenceTypes.indexOf(name) !== -1 && !is('ecocash');
            const optionalCode = is('bank');
            const byCard = is('giftcard');
            const byPoints = is('rewards');

            $('#reference_field').prop('hidden', !(byCode || optionalCode));
            $('#reference_optional').prop('hidden', !optionalCode);
            $('#reference_code').prop('disabled', !(byCode || optionalCode || is('ecocash'))).val('');
            $('#layby_field').prop('hidden', !is('layby')).find('input, select').prop('disabled', !is('layby'));
            $('#ecocash_field').prop('hidden', !is('ecocash'));
            $('#amount_field').prop('hidden', byPoints);
            $('#amount_tendered_label').text(byCard ? L.giftcard_number : due() < 0 ? L.return_amount : is('cash') ? L.amount_received : L.amount_due);
            $amount.val(byCard ? '' : toInput(due())).prop('readonly', is('layby') || byPoints);
            $('#sale_amount_due').text(money(due()));

            showTender();
            refresh();
            if (focus) {
                const $next = is('ecocash') ? $('#ecocash_phone, #ecocash_code').first() : byCode ? $('#reference_code') : is('layby') ? $('#layby_installment_count') : $amount;
                $next.trigger('focus').trigger('select');
            }
        }

        // One tap for the exact amount or the notes the customer is likely to hand over.
        function showTender() {
            const $row = $('#quick_tender').empty();
            if (!is('cash') || refund) {
                return;
            }
            const amounts = [1, 5, 10, 20, 50, 100].map((note) => Math.ceil(due() / note) * note).filter((n) => n > due());
            const unique = Array.from(new Set(amounts)).sort((a, b) => a - b).slice(0, 5);
            [due()].concat(unique).forEach((n, i) => {
                $('<button type="button" class="btn btn-default">').text(i === 0 ? L.exact_amount : money(n).replace(new RegExp('\\' + T.decimalPoint + '0+(?=\\D*$)'), ''))
                    .on('click', () => { $amount.val(toInput(n)); refresh(); $button.trigger('focus'); }).appendTo($row);
            });
        }

        function refresh() {
            const received = parseAmount($amount.val());
            const left = round(received - due());
            const noAmount = is('giftcard') || is('rewards');

            $('#change_row').prop('hidden', noAmount || refund || received <= 0 || left === 0 || is('layby'))
                .toggleClass('is-short', left < 0);
            $('#change_due_label').text(left < 0 ? L.still_to_pay : L.change_to_give);
            $('#change_due_amount').text(money(Math.abs(left)));

            let label = L.take_payment + (noAmount || received === 0 ? '' : ' ' + money(received));
            if (refund) {
                label = L.return + ' ' + money(Math.abs(received));
            } else if (is('ecocash') && $('#ecocash_phone').length && !$('#ecocash_code').val()) {
                label = L.ecocash_send_prompt;
            } else if (is('layby')) {
                label = L.setup_layby;
                const count = parseInt($('#layby_installment_count').val(), 10) || 0;
                $('#layby_summary').text(count > 0 ? count + ' × ' + money(due() / count) : '');
            }
            $('#payment_action_label').text(label);
        }

        function submit() {
            if (sending) {
                return;
            }
            sending = true;
            $button.prop('disabled', true);
            const finish = is('giftcard') || is('rewards') ? T.posMode : covers() && (T.posMode || T.hasCustomer);
            $form.find('[name="complete_after_payment"]').val(finish ? '1' : '0');
            $form[0].submit();
        }

        function pay() {
            if (is('ecocash')) {
                const code = $.trim($('#ecocash_code').val());
                if (code) {
                    $('#reference_code').val(code);
                    submit();
                } else if ($('#ecocash_phone').length) {
                    sendPrompt();
                } else {
                    status(L.must_enter_reference_code, true);
                    $('#ecocash_code').trigger('focus');
                }
                return;
            }
            if (T.referenceTypes.indexOf(type()) !== -1 && !$.trim($('#reference_code').val())) {
                $('#reference_code').trigger('focus');
                $.notify({message: L.must_enter_reference_code}, {type: 'danger'});
                return;
            }
            submit();
        }

        /* EcoCash: prompt the phone, then wait until the customer has really paid. */

        function status(text, failed) {
            $('#ecocash_status').prop('hidden', !text).text(text || '').toggleClass('is-failed', !!failed).toggleClass('is-waiting', !failed);
        }

        function stopPolling() {
            clearTimeout(poll && poll.timer);
            poll = null;
            lock(false);
            status('');
            $('#ecocash_check').prop('hidden', true);
        }

        function lock(on) {
            $button.prop('disabled', on);
            $('#ecocash_phone, #ecocash_code').prop('disabled', on);
            $amount.prop('readonly', on);
        }

        function sendPrompt() {
            lock(true);
            status(L.ecocash_send_prompt + '…');
            $.post({url: T.urls.ecocash, data: {phone: $('#ecocash_phone').val(), amount: $amount.val()}, dataType: 'json'})
                .done((res) => {
                    if (res.success) {
                        watch(res.reference);
                    } else {
                        stopPolling();
                        status(res.message || L.ecocash_failed, true);
                    }
                })
                .fail(() => { stopPolling(); status(L.ecocash_failed, true); });
        }

        function watch(reference) {
            const mine = {reference: reference, until: Date.now() + 120000, timer: null};
            poll = mine;
            lock(true);
            status(L.ecocash_waiting);
            $('#ecocash_check').prop('hidden', true);

            const ask = () => {
                $.getJSON(T.urls.ecocashStatus + encodeURIComponent(reference)).done((res) => {
                    if (poll !== mine) {
                        return;
                    }
                    if (res.status === 'completed') {
                        $('#reference_code').val(reference);
                        submit();
                    } else if (res.status !== 'pending') {
                        stopPolling();
                        status(res.message || L.ecocash_failed, true);
                    } else {
                        again();
                    }
                }).fail(() => { if (poll === mine) { again(); } });
            };
            const again = () => {
                if (Date.now() < mine.until) {
                    mine.timer = setTimeout(ask, 3000);
                    return;
                }
                lock(false);
                status(L.ecocash_timeout, true);
                $('#ecocash_check').prop('hidden', false).off('click').on('click', () => watch(reference));
            };
            ask();
        }

        $('.till-method').on('click', function () { choose($(this).data('type'), true); });
        $('#more_methods').on('click', function () { $('.till-methods').removeClass('is-collapsed'); $(this).remove(); });
        $('.use-ecocash').on('click', function () {
            $amount.val($(this).data('amount'));
            $('#reference_code').val($(this).data('reference'));
            submit();
        });
        $amount.on('input', refresh).on('focus', function () { this.select(); });
        $('#ecocash_code, #layby_installment_count').on('input', refresh);
        $form.on('submit', (e) => { e.preventDefault(); if (!$button.prop('disabled')) { pay(); } });
        $form.on('keydown', 'input', (e) => { if (e.key === 'Enter') { e.preventDefault(); $form.trigger('submit'); } });
        $button.on('click', () => $form.trigger('submit'));

        $('#keypad_toggle').on('click', function () {
            const open = $('#keypad').prop('hidden');
            $('#keypad').prop('hidden', !open);
            $(this).attr('aria-expanded', String(open));
            localStorage.setItem('till_keypad', open ? '1' : '');
        });
        if (localStorage.getItem('till_keypad') || (localStorage.getItem('till_keypad') === null && window.matchMedia('(pointer: coarse)').matches)) {
            $('#keypad_toggle').trigger('click');
        }
        let fresh = true; // The first key replaces the amount that was filled in.
        $('.till-method, #quick_tender').on('click', () => { fresh = true; });
        $('#keypad').on('click', 'button', function () {
            const key = String($(this).data('key'));
            let text = fresh ? '' : $amount.val();
            text = key === 'back' ? text.slice(0, -1) : text + (key === '.' ? T.decimalPoint : key);
            fresh = false;
            $amount.val(text);
            refresh();
        });

        if ($.fn.autocomplete && T.giftcardSearch) {
            $amount.autocomplete({
                source: (request, reply) => { if (is('giftcard')) { $.getJSON(T.giftcardSearch, {term: request.term}, reply); } else { reply([]); } },
                minLength: 1
            });
        }
        choose(type(), false);
    }

    /* ---------- Print shop ---------- */

    function printShop() {
        const $badges = $('#print_strip_counts');
        let ready = null;

        function row(job) {
            const $row = $('<div class="till-job">').addClass('is-' + job.stage);
            const $text = $('<div>').appendTo($row);
            $('<strong>').text(job.number).appendTo($text);
            if (job.urgent) {
                $('<span class="label label-danger">').text(L.print_urgent).appendTo($text.append(' '));
            }
            $('<div>').text([job.title, job.customer].filter(Boolean).join(' · ')).appendTo($text);
            const $state = $('<div class="till-job-state">').appendTo($row);
            $('<strong>').text(job.label).appendTo($state);
            $('<div>').toggleClass('text-danger', job.late).text([job.by, job.deadline].filter(Boolean).join(' · ')).appendTo($state);
            if (job.stage === 'ready') {
                $('<button type="button" class="btn btn-success btn-sm">').text(L.print_hand_over).on('click', function () {
                    $(this).prop('disabled', true);
                    $.post({url: T.urls.printCollected + job.id, dataType: 'json'}).done((res) => {
                        if (!res.success) {
                            $.notify({message: res.message}, {type: 'danger'});
                        }
                        load();
                    });
                }).appendTo($row);
            }
            return $row;
        }

        function load() {
            return $.getJSON(T.urls.printQueue).done((data) => {
                const parts = [['sent', L.print_sent], ['working', L.print_working], ['ready', L.print_ready]];
                $badges.empty().append(parts.map((p) => $('<span class="till-count">').addClass('is-' + p[0]).toggleClass('is-zero', !data.counts[p[0]]).text(data.counts[p[0]] + ' ' + p[1])));
                if (ready !== null && data.counts.ready > ready) {
                    $('#print_strip').addClass('is-new');
                    setTimeout(() => $('#print_strip').removeClass('is-new'), 6000);
                }
                ready = data.counts.ready;
                $('#print_queue_list').empty().append(data.jobs.length ? data.jobs.map(row) : $('<p class="text-muted">').text(L.print_none_open));
            });
        }

        $('#send_to_printing_form').on('submit', function (e) {
            e.preventDefault();
            const $form = $(this);
            const $submit = $form.find('[type="submit"]').prop('disabled', true);
            const fail = (message) => $('#send_to_printing_error').prop('hidden', false).text(message);
            $('#send_to_printing_error').prop('hidden', true);
            $.post({url: $form.attr('action'), data: $form.serialize(), dataType: 'json'}).done((res) => {
                if (!res.success) {
                    fail(res.message);
                    return;
                }
                $('#send_to_printing_modal').modal('hide');
                $form[0].reset();
                $.notify({message: res.message}, {type: 'success'});
                load();
            }).fail(() => fail('Could not reach the server. The job was not sent.')).always(() => $submit.prop('disabled', false));
        });
        $('#print_queue_modal').on('show.bs.modal', load);

        if ($badges.length) {
            load();
            setInterval(() => { if (!document.hidden) { load(); } }, 15000);
            if (/[?&]print_queue=1/.test(window.location.search)) {
                $('#print_queue_modal').modal('show');
            }
        }
    }

    /* ---------- Full screen ---------- */

    // Gives the sale the whole width and hides the browser's own bars. The menu
    // stays on every page.
    function fullScreen() {
        const $toggle = $('#full_screen_button');
        const root = document.documentElement;
        const show = (on) => {
            $('body').toggleClass('till-fullscreen', on);
            $toggle.attr('aria-pressed', String(on));
        };
        show(!!$toggle.length && localStorage.getItem('till_fullscreen') === '1');
        $toggle.on('click', () => {
            const on = !$('body').hasClass('till-fullscreen');
            localStorage.setItem('till_fullscreen', on ? '1' : '');
            show(on);
            const change = on ? root.requestFullscreen?.() : (document.fullscreenElement ? document.exitFullscreen() : null);
            change?.catch(() => {});
        });
    }

    $(function () {
        paymentPanel();
        printShop();
        fullScreen();
        $('.till-step').on('click', function () {
            const $quantity = $(this).closest('td').find('[name="quantity"]');
            const next = parseAmount($quantity.val()) + Number($(this).data('step'));
            if (next !== 0) {
                $quantity.val(String(round(next)).replace('.', T.decimalPoint)).trigger('change');
            }
        });
    });
})(jQuery);
