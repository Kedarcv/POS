<?php
/**
 * The printer for customers' tickets, connected and tested by the print staff themselves.
 * The choice belongs to this computer, so it is kept in the browser and not in the shop's settings.
 */
?>
<?= view('partial/header') ?>
<style>[hidden] { display: none !important; }</style>
<h3 style="margin-top:0;"><span class="glyphicon glyphicon-print"></span> Ticket printer</h3>
<p class="text-muted">Prints the ticket a customer takes to the till: the job number, a barcode to scan and the job's details. Set it up once on each computer.</p>
<p class="lead" id="ticket_state" role="status"></p>
<div class="row">
    <div class="col-md-6"><div class="panel panel-default">
        <div class="panel-heading"><h4 class="panel-title">1. Connect it</h4></div>
        <div class="panel-body">
            <div id="ticket_app" hidden>
                <label for="ticket_printer">Printer</label>
                <select class="form-control" id="ticket_printer"></select>
            </div>
            <div id="ticket_windows" hidden>
                <ol style="padding-left:18px;">
                    <li>Turn the printer on. Plug its cable into this PC, or connect it to the same network.</li>
                    <li>Press the button, then open the downloaded file. If Windows warns you, choose <strong>More info &gt; Run anyway</strong>.</li>
                    <li>Type the number of your ticket printer and press Enter. If it is on the network, type <strong>N</strong>.</li>
                </ol>
                <a href="<?= site_url('printjobs/printer/setup') ?>" class="btn btn-success btn-lg"><span class="glyphicon glyphicon-download-alt"></span> Set up my printer</a>
                <p class="help-block">Your other printers and the default printer stay as they are.</p>
            </div>
            <div id="ticket_cable" hidden>
                <p>Plug the printer in, press the button and choose it in the list.</p>
                <button type="button" class="btn btn-success btn-lg ticket-connect" data-kind="usb"><span class="glyphicon glyphicon-link"></span> Connect USB printer</button>
            </div>
            <p id="ticket_serial" style="margin-top:12px;" hidden>Old printer on a serial (COM) port? <button type="button" class="btn btn-default btn-sm ticket-connect" data-kind="serial">Connect it here</button></p>
        </div>
    </div></div>
    <div class="col-md-6"><div class="panel panel-default">
        <div class="panel-heading"><h4 class="panel-title">2. Test it</h4></div>
        <div class="panel-body">
            <button type="button" class="btn btn-primary btn-lg" id="ticket_test"><span class="glyphicon glyphicon-print"></span> Print a test ticket</button>
            <div id="ticket_question" hidden style="margin-top:12px;">
                <p><strong>Did it come out, with a barcode?</strong> If the browser asks to open BeamLink or Windows Script Host, tick <strong>Always allow</strong> first.</p>
                <button type="button" class="btn btn-success" id="ticket_yes">Yes</button>
                <button type="button" class="btn btn-default" id="ticket_no">No</button>
            </div>
            <div class="alert alert-warning" id="ticket_help" hidden style="margin-top:12px;">
                <p>Check these, then test again:</p>
                <ul>
                    <li>The printer is on, has paper, and its cover is closed.</li>
                    <li>You ran the setup file on this PC and chose this printer.</li>
                    <li>It is a receipt (till roll) printer. For an ordinary A4 printer you need no setup: press <strong>Print ticket</strong> on a job and choose it in the print window.</li>
                    <li>It is in the list in Windows under <strong>Printers &amp; scanners</strong>. If not, install the driver that came with it.</li>
                </ul>
            </div>
            <button type="button" class="btn btn-link" id="ticket_forget" hidden style="padding-left:0;">Stop using it in this window</button>
            <p class="help-block">Then open a job and press <strong>Print ticket</strong>.</p>
        </div>
    </div></div>
</div>
<script src="<?= base_url('js/receipt_printer.js') . '?v=' . filemtime(FCPATH . 'js/receipt_printer.js') ?>"></script>
<script>
$(function () {
    var pc = window.tillPc, cable = window.receiptPrinter, app = window.beamlinkPrint, windows = /Windows/.test(navigator.userAgent);
    var tell = function (text, style) { $('#ticket_state').text(text).attr('class', 'lead ' + style); };
    var show = function () {
        var direct = cable.saved();
        $('#ticket_question, #ticket_help').prop('hidden', true);
        $('#ticket_forget').prop('hidden', !!app || !pc.hasTickets());
        if (pc.hasTickets() && !app) { tell('Ready. Tickets print straight away' + (direct ? ' on: ' + direct.name : '') + '.', 'text-success'); } else if (!app) { tell('Not connected in this window yet.', 'text-muted'); }
    };
    var ask = function () { $('#ticket_help').prop('hidden', true); $('#ticket_question').prop('hidden', false); };
    var failed = function (error) {
        tell(error.name === 'NotFoundError' ? 'No printer was chosen.' : error.message, 'text-danger');
        $('#ticket_question').prop('hidden', true);
        $('#ticket_help').prop('hidden', false);
    };
    var sample = {reference: 'PRINT-TEST', head: 'TEST TICKET', body: 'Customer: Test\nJob: Banner\nQuantity: 1\nPayment: NOT PAID'};

    if (app) {
        $('#ticket_app').prop('hidden', false);
        Promise.all([app.listPrinters(), app.getSelectedPrinter('receipt_printer')]).then(function (found) {
            found[0].forEach(function (printer) { $('#ticket_printer').append($('<option>').val(printer.name).text(printer.displayName || printer.name)); });
            $('#ticket_printer').val(found[1]);
        }).catch(function () { tell('Could not list the printers.', 'text-danger'); });
        $('#ticket_printer').on('change', function () { app.setSelectedPrinter('receipt_printer', this.value); tell('Tickets print on: ' + this.value, 'text-success'); });
        $('#ticket_test').prop('disabled', true);
    } else {
        $('#ticket_windows').prop('hidden', !windows);
        $('#ticket_cable').prop('hidden', windows);
        $('#ticket_serial').prop('hidden', !cable.serial);
        $('.ticket-connect[data-kind="usb"]').prop('disabled', !cable.usb);
        if (!windows && !cable.usb) { $('#ticket_cable p').text('This browser cannot do this. Use Chrome or Edge.'); }
    }
    $('.ticket-connect').on('click', function () {
        cable.connect($(this).data('kind')).then(show, failed);
    });
    $('#ticket_test').on('click', function () { pc.printTicket(sample).then(ask, failed); });
    $('#ticket_yes').on('click', function () { pc.useTickets(true); show(); });
    $('#ticket_no').on('click', function () { $('#ticket_question').prop('hidden', true); $('#ticket_help').prop('hidden', false); });
    $('#ticket_forget').on('click', function () { cable.forget(); pc.useTickets(false); show(); });
    show();
});
</script>
<?= view('partial/footer') ?>
