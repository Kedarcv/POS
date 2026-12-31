<?php
use App\Libraries\Shop_features;

/**
 * @var array $permission_ids
 */

// [page, name, permission, page of the same report as a chart]
$groups = [
    'sales_reports' => ['shopping-cart', [
        ['reports/end_of_day', lang('Reports.end_of_day'), 'reports_sales'],
        ['reports/summary_sales', lang('Reports.daily_totals'), 'reports_sales', 'reports/graphical_summary_sales'],
        ['reports/detailed_sales', lang('Reports.every_sale'), 'reports_sales'],
        ['reports/returned_goods', lang('Reports.returned_goods'), 'reports_sales'],
        ['reports/summary_items', lang('Reports.items'), 'reports_items', 'reports/graphical_summary_items'],
        ['reports/summary_categories', lang('Reports.categories'), 'reports_categories', 'reports/graphical_summary_categories'],
        ['reports/summary_employees', lang('Reports.employees'), 'reports_employees', 'reports/graphical_summary_employees'],
        ['reports/summary_customers', lang('Reports.customers'), 'reports_customers', 'reports/graphical_summary_customers'],
        ['reports/specific_customers', lang('Reports.one_customer'), 'reports_customers'],
    ]],
    'money_reports' => ['usd', [
        ['reports/summary_payments', lang('Reports.payments'), 'reports_payments', 'reports/graphical_summary_payments'],
        ['reports/summary_expenses_categories', lang('Reports.expenses'), 'reports_expenses_categories', 'reports/graphical_summary_expenses_categories'],
        ['reports/summary_taxes', lang('Reports.vat'), 'reports_taxes', 'reports/graphical_summary_taxes'],
    ]],
    'inventory_reports' => ['book', [
        ['reports/inventory_low', lang('Reports.inventory_low'), 'reports_inventory'],
        ['reports/inventory_summary', lang('Reports.inventory_summary'), 'reports_inventory'],
        ['reports/stock_take', lang('Reports.stock_take'), 'reports_inventory'],
        ['reports/detailed_receivings', lang('Reports.receivings'), 'reports_receivings'],
        ['reports/summary_suppliers', lang('Reports.suppliers'), 'reports_suppliers', 'reports/graphical_summary_suppliers'],
    ]],
];

array_unshift(
    $groups['money_reports'][1],
    ['reports/profit_loss', 'Profit and loss', 'reports_management'],
    ['reports/stock_account', 'Opening and closing stock', 'reports_management'],
    ['reports/fiscal_sales?kind=all', 'All sales, fiscal and non-fiscal', 'reports_management'],
    ['reports/fiscal_sales?kind=fiscal', 'Fiscal sales (ZIMRA)', 'reports_management'],
    ['reports/fiscal_sales?kind=other', 'Non-fiscal sales', 'reports_management'],
);
if (Shop_features::destinationTax()) {
    $groups['money_reports'][1][] = ['reports/summary_sales_taxes', lang('Reports.sales_taxes'), 'reports_sales_taxes'];
}

if (in_array('printjobs', $permission_ids, true)) {
    $groups['sales_reports'][1][] = ['printjobs/performance', lang('Reports.print_workers'), 'reports_employees'];
}
if (in_array('branches', $permission_ids, true)) {
    $groups['sales_reports'][1][] = ['branches/reports', lang('Reports.all_branches'), 'reports_management'];
}
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}
?>

<div class="row">
    <?php foreach ($groups as $title => [$icon, $reports]) { ?>
        <?php $reports = array_filter($reports, static fn (array $report): bool => in_array($report[2], $permission_ids, true)); ?>
        <?php if ($reports === []) {
            continue;
        } ?>
        <div class="col-md-4">
            <div class="panel panel-primary">
                <div class="panel-heading">
                    <h3 class="panel-title"><span class="glyphicon glyphicon-<?= $icon ?>">&nbsp;</span><?= lang("Reports.{$title}") ?></h3>
                </div>
                <ul class="list-group report-list">
                    <?php foreach ($reports as $report) { ?>
                        <li class="list-group-item">
                            <a href="<?= site_url($report[0]) ?>"><?= esc($report[1]) ?></a>
                            <?php if (isset($report[3])) { ?>
                                <a class="report-chart" href="<?= site_url($report[3]) ?>" title="<?= esc($report[1], 'attr') ?>"><span class="glyphicon glyphicon-stats"></span> <?= lang('Reports.chart') ?></a>
                            <?php } ?>
                        </li>
                    <?php } ?>
                </ul>
            </div>
        </div>
    <?php } ?>
</div>

<?= view('partial/footer') ?>
