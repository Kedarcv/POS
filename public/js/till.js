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
            } else if (is('ecocash')) {
                label = L.ecocash_record + ' ' + money(received);
            } else if (is('tab')) {
                label = L.add_to_tab + (received === 0 ? '' : ' ' + money(received));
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
                const typed = $.trim($('#ecocash_code').val());
                if (typed) {
                    if (/^\+?[\d\s-]+$/.test(typed) && /^(?:00)?(?:263|0)?7[1378]\d{7}$/.test(typed.replace(/\D/g, ''))) {
                        status(L.ecocash_phone_not_code, true);
                        $('#ecocash_code').trigger('focus').trigger('select');
                        return;
                    }
                    if (!$('#ecocash_seen').prop('checked')) {
                        status(L.ecocash_not_seen, true);
                        $('#ecocash_seen').trigger('focus');
                        return;
                    }
                    // EcoCash writes its codes with dots in them.
                    $('#reference_code').val(typed.replace(/[^A-Za-z0-9]/g, ''));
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
        $('#ecocash_by_code').on('click', function () {
            const open = $('#ecocash_manual').prop('hidden');
            $('#ecocash_manual').prop('hidden', !open);
            $(this).attr('aria-expanded', String(open));
            if (open) {
                $('#ecocash_code').trigger('focus');
            } else {
                $('#ecocash_code').val('');
                $('#ecocash_seen').prop('checked', false);
                refresh();
            }
        });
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
            const field = (label) => $('<input type="text" inputmode="decimal" class="form-control input-sm">').attr({'aria-label': label, placeholder: label});
            if (job.design !== null) {
                const $ask = $('<div class="till-job-design">').appendTo($row);
                $('<strong>').text(L.print_design_needed).appendTo($ask);
                $('<div>').text(job.design).appendTo($ask);
                if (job.here) {
                    const $fee = field(L.print_design_fee).appendTo($ask);
                    const answer = (value) => () => $.post({url: T.urls.printDesign + job.id, data: {answer: value, fee: $fee.val()}, dataType: 'json'}).done((res) => {
                        if (!res.success) {
                            $.notify({message: res.message}, {type: 'danger'});
                        }
                        load(true);
                    });
                    $('<button type="button" class="btn btn-success btn-sm">').text(L.print_design_approve).on('click', answer('approved')).appendTo($ask);
                    $('<button type="button" class="btn btn-default btn-sm">').text(L.print_design_decline).on('click', answer('declined')).appendTo($ask);
                }
            } else if (job.here) {
                const $pay = $('<div class="till-job-pay">').appendTo($row);
                $('<div>').addClass(job.priced && !job.owed ? 'text-success' : 'text-danger').text(!job.priced ? L.print_no_price : (job.owed ? L.print_not_paid + ' ' + job.owed : L.print_paid)).appendTo($pay);
                if (!job.priced || job.owed) {
                    const $price = job.priced ? null : field(L.amount_due).appendTo($pay);
                    $('<button type="button" class="btn btn-primary btn-sm">').text(L.print_take_payment).on('click', function () {
                        if ($price && !$price.val().trim()) {
                            $price.trigger('focus');
                            return;
                        }
                        $('#print_reference').val(job.number);
                        $('#print_pay_price').val($price ? $price.val() : '');
                        $('#print_pay_form').trigger('submit');
                    }).appendTo($pay);
                }
            }
            if (job.here) {
                const $score = $('<select class="form-control input-sm till-job-score">').attr('aria-label', L.print_difficulty).attr('title', L.print_difficulty);
                if (job.score === null) {
                    $score.append($('<option value="">').text(L.print_not_scored));
                }
                for (let i = 1; i <= 10; i++) {
                    $score.append($('<option>').val(i).text(i + ' / 10'));
                }
                $score.val(job.score === null ? '' : job.score).toggleClass('is-missing', job.score === null).on('change', function () {
                    $.post({url: T.urls.printDifficulty + job.id, data: {difficulty: this.value}, dataType: 'json'}).done((res) => {
                        if (!res.success) {
                            $.notify({message: res.message}, {type: 'danger'});
                        }
                        load(true);
                    });
                }).appendTo($row);
            }
            if (job.stage === 'ready') {
                $('<button type="button" class="btn btn-success btn-sm">').text(L.print_hand_over).on('click', function () {
                    if (job.here && (job.owed || !job.priced) && !window.confirm(L.print_hand_over_unpaid)) {
                        return;
                    }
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

        function load(always) {
            return $.getJSON(T.urls.printQueue).done((data) => {
                const parts = [['sent', L.print_sent], ['working', L.print_working], ['ready', L.print_ready]];
                if (data.counts.design) {
                    parts.push(['design', L.print_design_needed]);
                }
                $badges.empty().append(parts.map((p) => $('<span class="till-count">').addClass('is-' + p[0]).toggleClass('is-zero', !data.counts[p[0]]).text(data.counts[p[0]] + ' ' + p[1])));
                if (ready !== null && data.counts.ready > ready) {
                    $('#print_strip').addClass('is-new');
                    setTimeout(() => $('#print_strip').removeClass('is-new'), 6000);
                }
                ready = data.counts.ready;
                // Do not wipe an amount somebody is typing.
                if (always !== true && $('#print_queue_list').find('input, select').filter((i, box) => (box.tagName === 'INPUT' && box.value !== '') || box === document.activeElement).length) {
                    return;
                }
                $('#print_queue_list').empty().append(data.jobs.length ? data.jobs.map(row) : $('<p class="text-muted">').text(L.print_none_open));
            });
        }

        $('#send_to_printing_form').on('submit', function (e) {
            e.preventDefault();
            const $form = $(this);
            const $submit = $form.find('[type="submit"]').prop('disabled', true);
            const fail = (message) => $('#send_to_printing_error').prop('hidden', false).text(message);
            $('#send_to_printing_error').prop('hidden', true);
            const files = $form.find('input[type="file"]').get().flatMap((box) => [...box.files]);
            const limits = $form.find('input[type="file"]').data() || {};
            const big = files.find((file) => file.size > limits.max * 1048576);
            if (big || files.reduce((sum, file) => sum + file.size, 0) > limits.maxTotal * 1048576) {
                fail(big ? big.name + ' is larger than ' + limits.max + ' MB.' : 'These files are more than ' + limits.maxTotal + ' MB together. Send the job with fewer, and add the rest on its page.');
                $submit.prop('disabled', false);
                return;
            }
            $.ajax({url: $form.attr('action'), method: 'POST', data: new FormData($form[0]), processData: false, contentType: false, dataType: 'json'}).done((res) => {
                if (!res.success) {
                    fail(res.message);
                    return;
                }
                const made = isNew;
                $('#send_to_printing_modal').modal('hide');
                $form[0].reset();
                $.notify({message: res.message}, {type: 'success'});
                if (res.problems) {
                    $.notify({message: res.problems}, {type: 'danger'});
                }
                if (made) {
                    // Ready to be paid straight away.
                    $('#print_reference').val(res.job_number);
                    $('#send_to_printing_modal').one('hidden.bs.modal', () => $('#print_queue_modal').modal('show'));
                }
                load();
            }).fail(() => fail('Could not reach the server. The job was not sent.')).always(() => $submit.prop('disabled', false));
        });
        $('#print_queue_modal').on('show.bs.modal', () => load(true));

        // A job of its own, not about what is in the sale.
        let isNew = false;
        const $title = $('#send_to_printing_title');
        const sendTitle = $title.text();
        const $client = $('#print_client');
        $('#print_new_job').on('click', () => {
            $('#print_queue_modal').one('hidden.bs.modal', () => {
                isNew = true;
                $title.text($title.data('new'));
                $('#print_details').val('');
                $('#print_in_sale').prop('checked', false).closest('label').hide();
                $('#send_to_printing_modal').modal('show');
            }).modal('hide');
        });
        $('#send_to_printing_modal').on('hidden.bs.modal', () => {
            if (isNew) {
                isNew = false;
                $title.text(sendTitle);
                $('#send_to_printing_form')[0].reset();
                $('#print_in_sale').closest('label').show();
            }
            $('#print_client_id').val($('#print_client_id').data('first'));
            $client.val($client.prop('defaultValue'));
            $('#send_to_printing_error').prop('hidden', true);
        });
        if ($client.length && $.fn.autocomplete) {
            $client.autocomplete({
                source: $client.data('source'), minLength: 1, delay: 200, appendTo: '#send_to_printing_modal',
                focus: () => false,
                select: (e, ui) => { $client.val(ui.item.label); $('#print_client_id').val(ui.item.value); return false; }
            }).on('input', () => $('#print_client_id').val(0));
        }

        // The price list answers while the job is filled in.
        const $order = $('#send_to_printing_form');
        const productList = JSON.parse($('#print_products').text() || '{"listed":{},"store":[]}');
        const field = (name) => $order.find('[name="' + name + '"]');
        let quoteTimer, quoteNumber = 0, listMachine = null, listBlack = false;
        const quotePrint = () => {
            clearTimeout(quoteTimer);
            quoteTimer = setTimeout(() => {
                const mine = ++quoteNumber;
                const data = {};
                ['job_type', 'material', 'width_mm', 'height_mm', 'quantity', 'print_method'].forEach((name) => { data[name] = field(name).val() || ''; });
                $.getJSON(T.urls.printQuote, data).done((quote) => {
                    if (mine !== quoteNumber) {
                        return;
                    }
                    const $method = field('print_method').empty();
                    if (quote.methods.length > 1) {
                        $method.append($('<option value="">').text('-'));
                    }
                    quote.methods.forEach((name) => $method.append($('<option>').val(name).text(name)));
                    $method.val(quote.method);
                    $('#print_method_field').toggle(quote.methods.length > 0);
                    // The price list knows the usual machine and black printing, until somebody chooses.
                    const $machine = field('machine');
                    if (quote.machine && (!$machine.val() || $machine.val() === listMachine)) {
                        $machine.val(quote.machine);
                        listMachine = $machine.val();
                        if (listMachine === null) {
                            $machine.val('');
                        }
                    }
                    if (/^black/i.test(quote.method) !== listBlack) {
                        listBlack = !listBlack;
                        field('colors').val(listBlack ? 'bw' : 'full_color');
                    }
                    $('#print_quote_note').text(quote.price ? quote.price + ' · ' + quote.note : quote.problem);
                });
            }, 250);
        };
        window.printProducts({$material: field('material'), $type: field('job_type'), products: productList.listed, store: () => productList.store, changed: quotePrint, appendTo: '#send_to_printing_modal'});
        $order.on('input change', '[name="job_type"], [name="material"], [name="width_mm"], [name="height_mm"], [name="quantity"], [name="print_method"]', quotePrint);
        $('#send_to_printing_modal').on('show.bs.modal', quotePrint);

        // Every print operator and how busy they are at this moment.
        const $workers = $('#print_workers');
        $('#send_to_printing_modal').on('show.bs.modal', () => {
            listMachine = null;
            listBlack = field('colors').val() === 'bw';
            $.getJSON($workers.data('source')).done((data) => {
                const choice = (id, name, about, state) => $('<label class="till-worker">').addClass('is-' + state)
                    .append($('<input type="radio" name="assigned_to">').val(id).prop('checked', id === 0), $('<strong>').text(name), $('<span class="till-worker-state">').text(about));
                $('#print_worker_list').empty().append(choice(0, $workers.data('anyone'), '', 'anyone'), data.people.map((person) => {
                    const $row = choice(person.id, person.name, person.about, person.state);
                    return person.suggested ? $row.append($('<span class="label label-primary">').text($workers.data('suggested'))) : $row;
                }));
                $workers.prop('hidden', data.people.length === 0);
            }).fail(() => $workers.prop('hidden', true));
        });

        if ($badges.length) {
            load();
            setInterval(() => { if (!document.hidden) { load(); } }, 5000);
            if (/[?&]print_queue=1/.test(window.location.search)) {
                $('#print_queue_modal').modal('show');
            }
        }
    }

    /* ---------- Barcode reader ---------- */

    // A reader types a whole code in a blink and presses Enter. Catch that
    // wherever the cursor is, so nobody has to click in the item box first.
    function barcodeReader() {
        const $item = $('#item');
        const $form = $('#add_item_form');
        if (!$item.length || !$form.length) {
            return;
        }
        const GAP = 50;
        let code = '';
        let last = 0;
        let box = null;
        let before = '';
        let timer = null;
        let sent = false;

        const add = () => {
            clearTimeout(timer);
            if (sent) {
                return;
            }
            sent = true;
            if (box && box !== $item[0]) {
                box.value = before;
            }
            $item.val(code);
            $form[0].submit();
        };

        document.addEventListener('keydown', (e) => {
            if ($('.modal.in').length || e.ctrlKey || e.metaKey || e.altKey || e.repeat) {
                code = '';
                clearTimeout(timer);
                return;
            }
            const now = e.timeStamp;
            if (e.key === 'Enter' || e.key === 'Tab') {
                if (code.length >= 4 && now - last < GAP * 2) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    add();
                }
                code = '';
                return;
            }
            if (e.key.length !== 1) {
                return;
            }
            clearTimeout(timer);
            if (code === '' || now - last > GAP) {
                code = '';
                box = /^(INPUT|TEXTAREA)$/.test(e.target.tagName) ? e.target : null;
                before = box ? box.value : '';
            }
            code += e.key;
            last = now;
            // Some readers do not press Enter after the code.
            if (/^\d{8,14}$/.test(code)) {
                timer = setTimeout(add, 250);
            }
        }, true);

        // Coming back with the browser's own Back button keeps the page as it was.
        window.addEventListener('pageshow', () => { sent = false; });
        $('#scan_button').on('click', () => $item.val('').trigger('focus'));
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
        barcodeReader();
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
