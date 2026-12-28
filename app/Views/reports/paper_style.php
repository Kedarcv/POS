<?php
/**
 * The A4 layout every report is printed in.
 *
 * @var bool|null $landscape for reports with too many columns for an upright page
 */
$landscape ??= false;
$width = $landscape ? '1120px' : '800px';
?>
<style>
    .paper, .paper-tools { max-width: <?= $width ?>; margin: 0 auto 12px; }
    .paper { margin-bottom: 30px; padding: 28px 32px; background: #fff; color: #000; border: 1px solid #ddd; font-family: Arial, Helvetica, sans-serif; overflow-x: auto; }
    .paper-head { position: relative; text-align: center; margin-bottom: 14px; line-height: 1.35; }
    .paper-head .company { font-size: 16px; font-weight: bold; }
    .paper-head .branch { font-size: 13px; font-weight: bold; text-transform: uppercase; }
    .paper-head .address { font-size: 11px; color: #444; }
    .paper-head .printed { position: absolute; top: 0; right: 0; font-size: 12px; text-align: right; }
    .paper-head h1 { margin: 14px 0 0; font: bold 15px/1.4 Arial, Helvetica, sans-serif; color: #000; }
    .paper h2 { margin: 20px 0 6px; font: bold 13px Arial, Helvetica, sans-serif; color: #000; break-after: avoid; }
    .paper table { width: 100%; border-collapse: collapse; font-family: "Courier New", Courier, monospace; font-size: 12px; }
    .paper td, .paper th { padding: 2px 4px; text-align: left; vertical-align: top; font-weight: normal; }
    .paper tbody th, .paper tfoot th { font-weight: bold; }
    .paper td { overflow-wrap: anywhere; }
    .paper .num { text-align: right; }
    .paper td.num { white-space: nowrap; }
    .paper .lines thead { display: table-header-group; }
    .paper .lines thead th { border-top: 2px solid #444; border-bottom: 4px solid #777; padding: 6px 4px; vertical-align: bottom; }
    .paper .lines thead th.first { border-left: 2px solid #444; }
    .paper .lines thead th.last { border-right: 4px solid #777; }
    .paper.show-cost .lines thead th.last:not(.cost) { border-right: 0; }
    .paper .section td { padding-top: 10px; font-weight: bold; text-decoration: underline; }
    .paper .sale td { padding-top: 6px; font-weight: bold; text-decoration: underline; }
    .paper .line td, .paper .line th { border-bottom: 1px dotted #aaa; }
    .paper .text-muted { color: #555; }
    .paper .num + td:not(.num), .paper .num + th:not(.num) { padding-left: 14px; }
    .paper .rule td { border-bottom: 2px solid #444; padding: 4px 0; }
    .paper .paid td { font-weight: bold; }
    .paper tr, .paper tbody.group { break-inside: avoid; }
    .paper:not(.show-cost) .cost { display: none; }
    .paper-totals { border: 2px solid #333; margin-top: 12px; break-inside: avoid; font: 13px "Courier New", Courier, monospace; }
    .paper-totals .top { display: flex; justify-content: space-between; padding: 8px 10px; }
    .paper-totals .counts p { margin: 0 0 6px; }
    .paper-totals .top table { width: auto; font-size: 13px; }
    .paper-totals .top td.num { padding-left: 28px; }
    .paper-totals .by-type { border-top: 1px solid #333; padding: 6px 10px; }
    .paper-totals .by-type table { width: auto; font-size: 13px; }
    .paper-totals .by-type td.num { padding-left: 20px; }

    @page {
        size: A4<?= $landscape ? ' landscape' : '' ?>;
        margin: 16mm 14mm;
        @top-right { content: "Page " counter(page) " / " counter(pages); font: 11px Arial, sans-serif; }
        @bottom-left { content: "<?= date('d/m/Y H:i:s') ?>"; font: 10px Arial, sans-serif; }
    }
    @media print {
        body { background: #fff !important; }
        .print_hide, .topbar, .navbar, .nav-tabs, .alert, #footer, .notification-toast { display: none !important; }
        .container, .container-fluid, .row { width: auto !important; margin: 0 !important; padding: 0 !important; }
        .paper { max-width: none; margin: 0; padding: 0; border: 0; overflow: visible; }
        .paper a { color: #000; text-decoration: inherit; }
        .paper a[href]::after { content: none !important; }
    }
</style>
