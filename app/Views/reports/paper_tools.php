<?php
/**
 * Buttons above a printable report. They are left off the paper.
 *
 * @var string|null $chart_url the same report as a chart
 * @var string|null $table_url the same report as a table to search, sort and export
 * @var bool|null   $has_cost  the report has cost and profit, hidden until asked for
 */
?>
<div class="paper-tools print_hide clearfix">
    <a class="btn btn-default btn-sm" href="<?= site_url('reports') ?>"><span class="glyphicon glyphicon-arrow-left"></span> <?= lang('Module.reports') ?></a>
    <?php if (! empty($chart_url)) { ?>
        <a class="btn btn-default btn-sm" href="<?= esc($chart_url, 'attr') ?>"><span class="glyphicon glyphicon-stats"></span> <?= lang('Reports.chart') ?></a>
    <?php } ?>
    <?php if (! empty($table_url)) { ?>
        <a class="btn btn-default btn-sm" href="<?= esc($table_url, 'attr') ?>"><span class="glyphicon glyphicon-list-alt"></span> <?= lang('Reports.table_view') ?></a>
    <?php } ?>
    <?php if (! empty($has_cost)) { ?>
        <button type="button" class="btn btn-default btn-sm" id="paper_cost"><?= lang('Reports.toggle_cost_and_profit') ?></button>
    <?php } ?>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</div>
<?php if (! empty($has_cost)) { ?>
<script type="text/javascript">
    $(function () {
        // The same choice as on the table and chart pages, so it is remembered between them.
        var shown = false;
        try { shown = (JSON.parse(localStorage.getItem('summaryVisibility')) || {}).cost === true; } catch (e) { }
        $('.paper').toggleClass('show-cost', shown);
        $('#paper_cost').on('click', function () {
            shown = !shown;
            $('.paper').toggleClass('show-cost', shown);
            try { localStorage.setItem('summaryVisibility', JSON.stringify({cost: shown, profit: shown})); } catch (e) { }
        });
    });
</script>
<?php } ?>
