<?php
/**
 * @var string $selected_printer
 * @var bool $print_after_sale
 * @var array $config
 */
?>

<script src="<?= base_url('js/receipt_printer.js') . '?v=' . filemtime(FCPATH . 'js/receipt_printer.js') ?>"></script>
<script type="text/javascript">
    function printdoc(preferredPrinter) {
        var role = '<?= esc($selected_printer, 'js') ?>';
        var configuredDevice = preferredPrinter || '<?= esc($config[$selected_printer] ?? $config['printer_device_name'] ?? '', 'js') ?>';

        // The Electron app's native bridge (see electron/preload.cjs) — sends
        // straight to the configured physical printer for this role
        // (receipt/invoice/takings can each be their own printer), no OS
        // print dialog involved.
        var autoCut = <?= !empty($config['auto_cut_receipt']) || !isset($config['auto_cut_receipt']) ? 'true' : 'false' ?>;

        if (window.beamlinkPrint) {
            var qrMatrix = window.receiptQrMatrix || [];
            return window.beamlinkPrint.printSilently(role, configuredDevice, autoCut, qrMatrix).then(function(result) {
                if (!result.success && result.error) {
                    console.error('Print failed:', result.error);
                }
                return result;
            });
        } else if (role === 'receipt_printer' && window.receiptPrinter.saved()) {
            // This computer's browser prints straight to the cable printer.
            var text = document.getElementById('receipt_text').textContent;
            return window.receiptPrinter.print(text, window.receiptQrMatrix, autoCut).then(function() {
                return {success: true};
            }, function(error) {
                // The customer still gets a receipt: the print window opens instead.
                console.error('Print failed:', error);
                window.print();
                return {success: true};
            });
        } else if (window.jsPrintSetup) {
            // Set top margins in millimeters
            jsPrintSetup.setOption('marginTop', '<?= $config['print_top_margin'] ?>');
            jsPrintSetup.setOption('marginLeft', '<?= $config['print_left_margin'] ?>');
            jsPrintSetup.setOption('marginBottom', '<?= $config['print_bottom_margin'] ?>');
            jsPrintSetup.setOption('marginRight', '<?= $config['print_right_margin'] ?>');

            <?php if (!$config['print_header']) { ?>
                // Set page header
                jsPrintSetup.setOption('headerStrLeft', '');
                jsPrintSetup.setOption('headerStrCenter', '');
                jsPrintSetup.setOption('headerStrRight', '');
            <?php } ?>
            <?php if (!$config['print_footer']) { ?>
                // Set empty page footer
                jsPrintSetup.setOption('footerStrLeft', '');
                jsPrintSetup.setOption('footerStrCenter', '');
                jsPrintSetup.setOption('footerStrRight', '');
            <?php } ?>

            var printers = jsPrintSetup.getPrintersList().split(',');
            // Get right printer here..
            for (var index in printers) {
                var default_ticket_printer = window.localStorage && localStorage['<?= esc($selected_printer, 'js') ?>'];
                var selected_printer = printers[index];
                if (selected_printer == default_ticket_printer) {
                    // Select Epson label printer
                    jsPrintSetup.setPrinter(selected_printer);
                    // Clears user preferences always silent print value
                    // to enable using 'printSilent' option
                    jsPrintSetup.clearSilentPrint();
                    <?php if (!$config['print_silently']) { ?>
                        // Suppress print dialog (for this context only)
                        jsPrintSetup.setOption('printSilent', 1);
                    <?php } ?>
                    // Do Print
                    // When print is submitted it is executed asynchronous and
                    // script flow continues after print independently of completetion of print process!
                    jsPrintSetup.print();
                }
            }

            return Promise.resolve({success: true});
        } else {
            window.print();
            return Promise.resolve({success: true});
        }
    }

    <?php if ($print_after_sale) { ?>
        $(window).on('load', (function() {
            // Executes when complete page is fully loaded, including all frames, objects and images
            // and, once the receipt is sent, return to the sales view.
            printdoc().then(function() {
                setTimeout(function() {
                    window.location.href = "<?= site_url('sales') ?>";
                }, <?= $config['print_delay_autoreturn'] * 1000 ?>);
            });
        }));

    <?php } ?>
</script>
