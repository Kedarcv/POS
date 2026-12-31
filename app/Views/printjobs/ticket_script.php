<?php
/**
 * "Print ticket" buttons: straight to the ticket printer where one is connected, otherwise through the print window.
 */
?>
<script src="<?= base_url('js/receipt_printer.js') . '?v=' . filemtime(FCPATH . 'js/receipt_printer.js') ?>"></script>
<script>
$(function () {
    var onTicketPage = $('#pay_ticket').length > 0;
    $('#no_ticket_printer').prop('hidden', !!window.beamlinkPrint || window.tillPc.hasTickets());
    $(document).on('click', '.print-ticket', function (event) {
        var page = this.href;
        var fail = function (message) { $.notify({message: message}, {type: 'danger'}); };
        if (window.beamlinkPrint) {
            if (onTicketPage) {
                window.beamlinkPrint.printSilently('receipt_printer', '', true, []).then(function (result) { if (!result.success) { fail(result.error || 'The ticket did not print.'); } });
            }
            return;
        }
        if (!window.tillPc.hasTickets()) {
            if (onTicketPage) { window.print(); }
            return;
        }
        event.preventDefault();
        window.tillPc.printTicket($(this).data('ticket')).then(function () {
            $.notify({message: 'Ticket sent to the printer.'}, {type: 'success'});
        }, function (error) {
            fail(error.message);
            if (!onTicketPage) { setTimeout(function () { window.location.href = page; }, 2500); }
        });
    });
});
</script>
