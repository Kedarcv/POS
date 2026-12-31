<?php
/**
 * @var array $printer_config
 */
?>

<?= view('partial/header') ?>

<style>[hidden] { display: none !important; }</style>
<?= form_open('config/printer/save', ['id' => 'printer_config_form', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <div class="row" style="margin-bottom: 10px;">
                <div class="col-xs-12">
                    <a href="<?= base_url('config') ?>" class="btn btn-default btn-sm"><i class="glyphicon glyphicon-arrow-left"></i> Back to Config</a>
                </div>
            </div>

            <div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
            <ul id="printer_error_message_box" class="error_message_box"></ul>

            <!-- In a browser: the cash box, connected and tested on its own. -->
            <div class="panel panel-default" id="cash_box" hidden>
                <div class="panel-heading">
                    <h4 class="panel-title"><span class="glyphicon glyphicon-inbox"></span> Cash box</h4>
                </div>
                <div class="panel-body">
                    <p class="lead" id="box_state" role="status" style="margin-bottom:10px;"></p>
                    <div class="row">
                        <div class="col-md-6">
                            <h4>1. Connect it</h4>
                            <p><strong>Its cable goes into the receipt printer:</strong> run the setup file once on this PC and choose <strong>Into the receipt printer</strong>.</p>
                            <p><a href="<?= site_url('config/printer/setup') ?>" class="btn btn-default"><span class="glyphicon glyphicon-download-alt"></span> Set up printers and cash box</a></p>
                            <p><strong>Its own cable goes into this PC:</strong> press this and choose it in the list. It should open at once.</p>
                            <p><button type="button" class="btn btn-default" id="box_connect"><span class="glyphicon glyphicon-link"></span> Connect the cash box</button></p>
                            <p class="help-block">Do this in the window you sell in, such as <strong>BeamLink Till</strong>. Each window remembers its own cash box.</p>
                        </div>
                        <div class="col-md-6">
                            <h4>2. Test it</h4>
                            <p><button type="button" class="btn btn-success btn-lg" id="box_test"><span class="glyphicon glyphicon-inbox"></span> Open the cash box</button></p>
                            <div id="box_question" hidden>
                                <p><strong>Did it open?</strong> If Chrome asks to open BeamLink, tick <strong>Always allow</strong> first.</p>
                                <button type="button" class="btn btn-primary" id="box_yes">Yes, it opened</button>
                                <button type="button" class="btn btn-default" id="box_no">No</button>
                            </div>
                            <div id="box_help" class="alert alert-warning" hidden>
                                <p>Check these, then test again:</p>
                                <ul>
                                    <li>The box is not locked with its key.</li>
                                    <li>Its cable is pushed fully into the socket on the back of the receipt printer that looks like a phone socket, not the network socket.</li>
                                    <li>The receipt printer is on and prints a test receipt.</li>
                                    <li>The setup file was run on this PC.</li>
                                    <li>If the box has its own cable into this PC, connect it with the button on the left. If it is not in that list, install the driver that came with it.</li>
                                </ul>
                            </div>
                            <button type="button" class="btn btn-link" id="box_forget" hidden style="padding-left:0;">Stop opening it from this window</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ═══════════════════════════════════════ -->
            <!-- RECEIPT PRINTER SETTINGS               -->
            <!-- ═══════════════════════════════════════ -->

            <div class="panel panel-default">
                <div class="panel-heading">
                    <h4 class="panel-title">
                        <span class="glyphicon glyphicon-print"></span>
                        Receipt Printer Settings
                    </h4>
                </div>
                <div class="panel-body">

                    <!-- In a browser. The desktop app finds printers by itself and uses the fields below. -->
                    <div id="browser_printing" hidden>
                        <p class="lead" style="margin-bottom:10px;">Set this up once on each computer that prints receipts.</p>
                        <div class="row">
                            <div class="col-md-6">
                                <div id="windows_setup" hidden>
                                    <h4>Set up this PC</h4>
                                    <ol style="padding-left:18px;">
                                        <li>Turn on the printers. Plug their cables into this PC, or connect them to the same network. Plug the cash box into the back of the receipt printer, or into this PC if it has its own USB cable.</li>
                                        <li>Press the button, then open the downloaded file. If Windows warns you, choose <strong>More info &gt; Run anyway</strong>.</li>
                                        <li>Answer its three questions: which is the receipt printer, which is the A4 printer, and where the cash box is plugged in. For a printer on the network, type <strong>N</strong>.</li>
                                    </ol>
                                    <a href="<?= site_url('config/printer/setup') ?>" class="btn btn-success btn-lg"><span class="glyphicon glyphicon-download-alt"></span> Set up printers and cash box</a>
                                    <p class="help-block">From then on, open the till with <strong>BeamLink Till</strong> on the desktop and sign in there. Receipts print straight away, with no print window. A4 invoices and reports open in their own window with the A4 printer already chosen; sign in there once. To add or change a printer, run the file again.</p>
                                    <p id="pc_state" role="status"></p>
                                    <hr>
                                </div>
                                <h4>Check the printer</h4>
                                <p>Choose the receipt printer, <strong>Margins: None</strong> and paper 80mm. The browser remembers it.</p>
                                <a href="<?= site_url('sales/testReceipt') ?>?print=1" target="_blank" class="btn btn-primary" id="windows_test"><span class="glyphicon glyphicon-print"></span> Print a test receipt</a>
                                <div style="margin-top:15px;">
                                    <label for="receipt_feed_lines">Blank lines after the receipt</label>
                                    <?= form_input(['type' => 'number', 'min' => 0, 'max' => 30, 'step' => 1, 'name' => 'receipt_feed_lines', 'id' => 'receipt_feed_lines', 'class' => 'form-control input-sm', 'style' => 'width:90px;', 'value' => (string) (int) $printer_config['receipt_feed_lines']]) ?>
                                    <p class="help-block">If the end of the receipt stays inside the printer, use a higher number. If too much paper comes out, use a lower one. Save at the bottom of this page, then print a test receipt.</p>
                                </div>
                            </div>
                            <div class="col-md-6" id="direct_printing">
                                <h4>Straight to the printer</h4>
                                <p>The browser talks to the cable itself, with no print window, and cuts the paper. <span id="direct_windows" hidden>On Windows this is only for old printers on a serial (COM) port. USB printers print through Windows.</span></p>
                                <p id="direct_state" role="status"></p>
                                <button type="button" class="btn btn-default direct-connect" data-kind="usb"><span class="glyphicon glyphicon-link"></span> Connect USB printer</button>
                                <button type="button" class="btn btn-default direct-connect" data-kind="serial">Connect serial (COM) printer</button>
                                <div id="direct_ready" hidden style="margin-top:10px;">
                                    <button type="button" class="btn btn-primary" id="direct_test"><span class="glyphicon glyphicon-print"></span> Print a test receipt</button>
                                    <button type="button" class="btn btn-link" id="direct_forget">Stop using it</button>
                                </div>
                            </div>
                        </div>
                        <hr>
                    </div>

                    <div id="desktop_printing">
                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="printer_connection">Printer Connection</label>
                        <div class="col-xs-4">
                            <?= form_dropdown(
                                'printer_connection',
                                [
                                    'usb'       => 'USB / Cable',
                                    'bluetooth' => 'Bluetooth',
                                    'network'   => 'Network / TCP',
                                    'browser'   => 'Browser Print'
                                ],
                                $printer_config['printer_connection'],
                                'id="printer_connection" class="form-control input-sm"'
                            ) ?>
                        </div>
                    </div>

                    <!-- Bluetooth fields -->
                    <div class="form-group form-group-sm printer-connection-field" data-connection="bluetooth" style="<?= $printer_config['printer_connection'] !== 'bluetooth' ? 'display: none;' : '' ?>">
                        <label class="control-label col-xs-3" for="printer_bluetooth_name">Bluetooth Printer Name</label>
                        <div class="col-xs-4">
                            <?= form_input([
                                'type'  => 'text',
                                'name'  => 'printer_bluetooth_name',
                                'id'    => 'printer_bluetooth_name',
                                'class' => 'form-control input-sm',
                                'placeholder' => 'e.g. EPSON TM-T20II',
                                'value' => $printer_config['printer_bluetooth_name']
                            ]) ?>
                        </div>
                    </div>

                    <!-- USB fields -->
                    <div class="form-group form-group-sm printer-connection-field" data-connection="usb" style="<?= $printer_config['printer_connection'] !== 'usb' ? 'display: none;' : '' ?>">
                        <label class="control-label col-xs-3" for="printer_usb_vendor_id">USB Vendor ID</label>
                        <div class="col-xs-4">
                            <?= form_input([
                                'type'  => 'text',
                                'name'  => 'printer_usb_vendor_id',
                                'id'    => 'printer_usb_vendor_id',
                                'class' => 'form-control input-sm',
                                'placeholder' => 'e.g. 0x04b8',
                                'value' => $printer_config['printer_usb_vendor_id']
                            ]) ?>
                        </div>
                    </div>

                    <!-- Network fields -->
                    <div class="form-group form-group-sm printer-connection-field" data-connection="network" style="<?= $printer_config['printer_connection'] !== 'network' ? 'display: none;' : '' ?>">
                        <label class="control-label col-xs-3" for="printer_network_ip">Network Printer IP</label>
                        <div class="col-xs-4">
                            <?= form_input([
                                'type'  => 'text',
                                'name'  => 'printer_network_ip',
                                'id'    => 'printer_network_ip',
                                'class' => 'form-control input-sm',
                                'placeholder' => 'e.g. 192.168.1.100',
                                'value' => $printer_config['printer_network_ip']
                            ]) ?>
                        </div>
                    </div>

                    <!-- Printer detection / pairing -->
                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="printer_device_name">Detected Receipt Printer</label>
                        <div class="col-xs-5">
                            <select name="printer_device_name" id="printer_device_name" class="form-control input-sm">
                                <?php if (!empty($printer_config['printer_device_name'])) { ?>
                                    <option value="<?= esc($printer_config['printer_device_name'], 'attr') ?>" selected>
                                        <?= esc($printer_config['printer_device_name']) ?>
                                    </option>
                                <?php } ?>
                            </select>
                            <p class="help-block" style="margin-bottom: 4px;">
                                Plug the printer in with its USB cable, or pair a Bluetooth printer first, then click Detect.
                                Connected printers are detected automatically and used when the selected one is offline.
                            </p>
                            <button type="button" class="btn btn-default btn-sm" id="detect_printers_button">
                                <span class="glyphicon glyphicon-search"></span> Detect Printers
                            </button>
                            <button type="button" class="btn btn-default btn-sm" id="pair_bluetooth_button">
                                <span class="glyphicon glyphicon-signal"></span> Pair Bluetooth Printer
                            </button>
                            <span id="printer_detect_status" class="text-muted" style="margin-left: 6px;"></span>
                        </div>
                    </div>

                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="paper_width">Paper Width</label>
                        <div class="col-xs-3">
                            <?= form_dropdown(
                                'paper_width',
                                [
                                    '58mm' => '58mm',
                                    '80mm' => '80mm'
                                ],
                                $printer_config['paper_width'],
                                'id="paper_width" class="form-control input-sm"'
                            ) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="auto_cut_receipt">Auto-cut Receipt</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'auto_cut_receipt',
                                'id'      => 'auto_cut_receipt',
                                'value'   => 'auto_cut_receipt',
                                'checked' => $printer_config['auto_cut_receipt'] == 1
                            ]) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="print_customer_copy">Print Customer Copy</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'print_customer_copy',
                                'id'      => 'print_customer_copy',
                                'value'   => 'print_customer_copy',
                                'checked' => $printer_config['print_customer_copy'] == 1
                            ]) ?>
                        </div>
                    </div>

                </div>
            </div>

            <!-- ═══════════════════════════════════════ -->
            <!-- PAYMENT TERMINAL SETTINGS              -->
            <!-- ═══════════════════════════════════════ -->

            <div class="panel panel-default">
                <div class="panel-heading">
                    <h4 class="panel-title">
                        <span class="glyphicon glyphicon-credit-card"></span>
                        Payment Terminal Settings
                    </h4>
                </div>
                <div class="panel-body">

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="terminal_enabled">Terminal Enabled</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'terminal_enabled',
                                'id'      => 'terminal_enabled',
                                'value'   => 'terminal_enabled',
                                'checked' => $printer_config['terminal_enabled'] == 1
                            ]) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm" id="terminal_type_group" style="<?= $printer_config['terminal_enabled'] != 1 ? 'display: none;' : '' ?>">
                        <label class="control-label col-xs-3" for="terminal_type">Terminal Type</label>
                        <div class="col-xs-4">
                            <?= form_dropdown(
                                'terminal_type',
                                [
                                    'manual'   => 'Manual Entry',
                                    'pesepay'  => 'Pesepay',
                                    'ecocash'  => 'EcoCash QR',
                                    'paynow'   => 'Paynow QR'
                                ],
                                $printer_config['terminal_type'],
                                'id="terminal_type" class="form-control input-sm"'
                            ) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm" id="auto_approve_group" style="<?= $printer_config['terminal_enabled'] != 1 ? 'display: none;' : '' ?>">
                        <label class="control-label col-xs-3" for="auto_approve_payments">Auto-approve Payments</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'auto_approve_payments',
                                'id'      => 'auto_approve_payments',
                                'value'   => 'auto_approve_payments',
                                'checked' => $printer_config['auto_approve_payments'] == 1
                            ]) ?>
                        </div>
                    </div>

                </div>
            </div>

            <!-- ═══════════════════════════════════════ -->
            <!-- RECEIPT CUSTOMIZATION                  -->
            <!-- ═══════════════════════════════════════ -->

            <div class="panel panel-default">
                <div class="panel-heading">
                    <h4 class="panel-title">
                        <span class="glyphicon glyphicon-list-alt"></span>
                        Receipt Customization
                    </h4>
                </div>
                <div class="panel-body">

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="receipt_show_logo">Show Logo on Receipt</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'receipt_show_logo',
                                'id'      => 'receipt_show_logo',
                                'value'   => 'receipt_show_logo',
                                'checked' => $printer_config['receipt_show_logo'] == 1
                            ]) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="receipt_custom_footer">Custom Footer Text</label>
                        <div class="col-xs-6">
                            <?= form_textarea([
                                'name'  => 'receipt_custom_footer',
                                'id'    => 'receipt_custom_footer',
                                'class' => 'form-control input-sm',
                                'rows'  => 3,
                                'placeholder' => 'e.g. Thank you for your purchase!',
                                'value' => $printer_config['receipt_custom_footer']
                            ]) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="receipt_show_item_codes">Show Item Codes</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'receipt_show_item_codes',
                                'id'      => 'receipt_show_item_codes',
                                'value'   => 'receipt_show_item_codes',
                                'checked' => $printer_config['receipt_show_item_codes'] == 1
                            ]) ?>
                        </div>
                    </div>

                    <div class="form-group form-group-sm">
                        <label class="control-label col-xs-3" for="receipt_show_cashier_name">Show Cashier Name</label>
                        <div class="col-xs-1">
                            <?= form_checkbox([
                                'name'    => 'receipt_show_cashier_name',
                                'id'      => 'receipt_show_cashier_name',
                                'value'   => 'receipt_show_cashier_name',
                                'checked' => $printer_config['receipt_show_cashier_name'] == 1
                            ]) ?>
                        </div>
                    </div>

                </div>
            </div>

            <?= form_submit([
                'name'  => 'submit_printer_config',
                'id'    => 'submit_printer_config',
                'value' => lang('Common.submit'),
                'class' => 'btn btn-primary btn-sm pull-right'
            ]) ?>

        </fieldset>
    </div>
<?= form_close() ?>

<script src="<?= base_url('js/receipt_printer.js') . '?v=' . filemtime(FCPATH . 'js/receipt_printer.js') ?>"></script>
<script type="text/javascript">
    $(document).ready(function() {
        // Toggle connection-specific fields
        $('#printer_connection').change(function() {
            var connection = $(this).val();
            $('.printer-connection-field').hide();
            $('.printer-connection-field[data-connection="' + connection + '"]').show();
        });

        function setPrinterStatus(message, isError) {
            $('#printer_detect_status')
                .text(message)
                .toggleClass('text-danger', !!isError)
                .toggleClass('text-muted', !isError);
        }

        // Lists the printers the operating system already knows about —
        // that covers USB/cable printers and Bluetooth printers paired
        // through the OS Bluetooth settings. Printers the OS reports as
        // offline are labelled, and the first connected printer is selected
        // automatically.
        function printerName(printer) {
            return printer.displayName || printer.name;
        }

        function isReceiptPrinter(printer) {
            return /(receipt|thermal|epson|star|bixolon|xprinter|rongta|zywell|gprinter|hoin|snbc|pos[- _]?[58])/i.test(printerName(printer));
        }

        function detectPrinters() {
            if (!window.beamlinkPrint) {
                setPrinterStatus('Printer detection is only available in the desktop app.', true);
                return;
            }

            setPrinterStatus('Detecting…');
            window.beamlinkPrint.listPrinters().then(function(printers) {
                var $select = $('#printer_device_name');
                var current = $select.val();

                $select.empty();
                if (!printers || printers.length === 0) {
                    setPrinterStatus('No printers found. Check the cable / pairing and try again.', true);
                    return;
                }

                printers.forEach(function(printer) {
                    var label = printerName(printer);

                    if (printer.virtual) {
                        label += ' (virtual)';
                    }
                    if (printer.available === false) {
                        label += ' (offline)';
                    }

                    $select.append($('<option>', {
                        value: printer.name
                    }).text(label));
                });

                var currentPrinter = current ? printers.find(function(printer) { return printer.name === current; }) : null;
                var nonVirtual = printers.filter(function(printer) {
                    return !printer.virtual;
                });
                var best = nonVirtual.find(isReceiptPrinter) || nonVirtual[0] || printers[0];
                var selection = current;

                if (!currentPrinter) {
                    selection = best ? best.name : (printers[0] ? printers[0].name : '');
                }

                if (selection) {
                    $select.val(selection);
                    window.beamlinkPrint.setSelectedPrinter('receipt_printer', selection);
                }

                if (selection) {
                    setPrinterStatus(printers.length + ' printer(s) detected. Selected: ' + selection + '.');
                } else {
                    setPrinterStatus('No printer found. Check the cable / pairing and try again.', true);
                }
            }).catch(function() {
                setPrinterStatus('Could not list printers.', true);
            });
        }

        $('#detect_printers_button').click(detectPrinters);

        $('#printer_device_name').change(function() {
            if (window.beamlinkPrint && $(this).val()) {
                window.beamlinkPrint.setSelectedPrinter('receipt_printer', $(this).val());
            }
        });

        $('#pair_bluetooth_button').click(function() {
            if (!window.beamlinkPrint) {
                setPrinterStatus('Bluetooth pairing is only available in the desktop app.', true);
                return;
            }
            window.beamlinkPrint.openBluetoothSettings();
            setPrinterStatus('Pair the printer in the Bluetooth settings, then click Detect Printers.');
        });

        // In a browser there is no list of printers to read: print through
        // Windows, or let the person connect one to this browser.
        if (!window.beamlinkPrint) {
            var direct = window.receiptPrinter;
            var tell = function(text, style) { $('#direct_state').text(text).attr('class', style || 'text-muted'); };
            var showDirect = function() {
                var printer = direct.saved();
                $('#direct_ready').prop('hidden', !printer);
                if (printer) {
                    tell('Receipts on this computer go straight to: ' + printer.name, 'text-success');
                } else {
                    tell(direct.usb || direct.serial ? '' : 'This browser cannot do this. Use Chrome or Edge.', 'text-danger');
                }
            };
            // Windows never lets a browser take over a USB printer, so it is not offered there.
            if (/Windows/.test(navigator.userAgent)) {
                $('.direct-connect[data-kind="usb"]').hide();
                $('#direct_windows, #windows_setup').prop('hidden', false);
            }
            $('#desktop_printing').hide();
            $('#browser_printing').prop('hidden', false);
            $('.direct-connect').each(function() { $(this).prop('disabled', !direct[$(this).data('kind')]); }).on('click', function() {
                tell('Choose the printer in the list…');
                direct.connect($(this).data('kind')).then(showDirect, function(error) {
                    tell(error.name === 'NotFoundError' ? 'No printer was chosen.' : error.message, 'text-danger');
                });
            });
            $('#direct_forget').on('click', function() { direct.forget(); showDirect(); });
            $('#direct_test').on('click', function() {
                tell('Printing…');
                direct.print('BeamLink POS\n\nThis printer works.\n' + '-'.repeat(48) + '\n' + new Date().toLocaleString(), [], true)
                    .then(function() { tell('Sent. The receipt should be out now.', 'text-success'); }, function(error) { tell(error.message, 'text-danger'); });
            });
            showDirect();
            $('#pc_state').text(window.tillPc.a4 ? 'On this PC: A4 printer ready.' : '');

            var till = window.tillPc;
            var box = window.cashBox;
            var boxFailed = function(error) {
                $('#box_state').text(error.name === 'NotFoundError' ? 'No cash box was chosen.' : 'The cash box did not open: ' + error.message).attr('class', 'lead text-danger');
                $('#box_question').prop('hidden', true);
                $('#box_help').prop('hidden', false);
            };
            var showBox = function() {
                var ready = till.hasDrawer();
                $('#box_state').text(ready ? 'Ready. It opens after every cash sale in this window.' : 'Not connected in this window yet.').attr('class', 'lead ' + (ready ? 'text-success' : 'text-muted'));
                $('#box_question, #box_help').prop('hidden', true);
                $('#box_forget').prop('hidden', !ready);
            };
            var askBox = function() {
                $('#box_help').prop('hidden', true);
                $('#box_question').prop('hidden', false);
            };
            $('#cash_box').prop('hidden', false);
            $('#box_connect').prop('disabled', !box.possible).on('click', function() {
                box.connect().then(function() { showBox(); askBox(); }, boxFailed);
            });
            $('#box_test').on('click', function() { till.openDrawer(true).then(askBox, boxFailed); });
            $('#box_yes').on('click', function() { till.useDrawer(true); showBox(); });
            $('#box_no').on('click', function() { $('#box_question').prop('hidden', true); $('#box_help').prop('hidden', false); });
            $('#box_forget').on('click', function() { box.forget(); till.useDrawer(false); showBox(); });
            showBox();
            if (location.hash === '#cash_box') { document.getElementById('cash_box').scrollIntoView(); }
        }

        // On load, refresh the printer list so an offline saved printer is
        // replaced by a connected one (settings.json lives on the desktop,
        // the app config in the database — keep them in sync).
        if (window.beamlinkPrint) {
            detectPrinters();
        }

        // Toggle terminal fields
        $('#terminal_enabled').change(function() {
            if ($(this).is(':checked')) {
                $('#terminal_type_group, #auto_approve_group').show();
            } else {
                $('#terminal_type_group, #auto_approve_group').hide();
            }
        });

        // Form submission
        $('#printer_config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        });
                    },
                    dataType: 'json'
                });
            },
            errorLabelContainer: "#printer_error_message_box"
        }));
    });
</script>

<?= view('partial/footer') ?>
