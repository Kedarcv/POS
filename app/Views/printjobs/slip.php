<?php
/**
 * The ticket a customer takes to the till. It carries the reference, not the price.
 *
 * @var object $job
 * @var string $client
 * @var string $barcode
 */
use App\Libraries\Print_ticket;
use Config\OSPOS;

$settings = config(OSPOS::class)->settings;
?>
<?= view('partial/header') ?>
<style>
    #pay_ticket { max-width: 320px; margin: 0 auto; padding: 16px; background: #fff; color: #000; border: 1px solid #ddd; text-align: center; }
    #pay_ticket .reference { font-size: 22px; font-weight: bold; margin: 6px 0; }
    #pay_ticket svg { width: 100%; height: 60px; }
    #pay_ticket table { width: 100%; margin-top: 10px; text-align: left; font-size: 13px; }
    #pay_ticket th, #pay_ticket td { padding: 2px 0; vertical-align: top; overflow-wrap: anywhere; }
    #pay_ticket th { width: 82px; font-weight: normal; }
    @media print {
        @page { margin: 0; }
        .print_hide, .topbar, .navbar, #footer, .notification-toast { display: none !important; }
        .container, .container .row { width: auto !important; margin: 0 !important; padding: 0 !important; }
        #pay_ticket { width: 72mm; max-width: 72mm; margin: 0; border: 0; padding: 2mm 1mm 12mm; }
    }
</style>
<div class="text-center print_hide" style="margin-bottom:12px;">
    <a class="btn btn-default" href="<?= base_url('printjobs/view/' . (int) $job->id) ?>">Back to the job</a>
    <button type="button" class="btn btn-primary print-ticket" data-ticket="<?= esc(json_encode(Print_ticket::text($job, $client)), 'attr') ?>"><span class="glyphicon glyphicon-print"></span> Print ticket</button>
    <p class="text-muted" id="no_ticket_printer" hidden style="margin-top:10px;">No ticket printer is connected in this window, so this opens the print window. <a href="<?= base_url('printjobs/printer') ?>">Connect your printer</a></p>
</div>
<div id="pay_ticket">
    <strong><?= esc($settings['company']) ?></strong>
    <p style="margin:8px 0 0;">Pay at the till with this ticket</p>
    <div class="reference"><?= esc($job->job_number) ?></div>
    <?= $barcode ?>
    <table>
        <?php foreach (Print_ticket::rows($job, $client) as $label => $value) { ?>
            <tr><th><?= $label ?></th><td><?= $label === 'Payment' ? '<strong>' . esc($value) . '</strong>' : esc($value) ?></td></tr>
        <?php } ?>
    </table>
</div>
<?= view('printjobs/ticket_script') ?>
<?= view('partial/footer') ?>
