<?php
/**
 * @var string $title
 * @var string $subtitle
 * @var string $location_name
 * @var array $inputs
 * @var array $selected_fields
 * @var array $available_fields
 * @var array $columns
 * @var array $data
 * @var bool $hide_quantities
 * @var array $config
 */
?>

<?= view('partial/header') ?>

<?= view('reports/paper_style', ['landscape' => count($selected_fields) > 7]) ?>
<style>
    .paper .write-in { min-width: 80px; border-bottom: 1px solid #444 !important; }
    .paper .stock-count td { padding-top: 6px; padding-bottom: 6px; }
    .paper .signatures { display: flex; gap: 24px; margin: 0 0 14px; font: 12px "Courier New", Courier, monospace; }
    .paper .signatures div { flex: 1; border-bottom: 1px solid #444; padding-bottom: 2px; }
    .paper .notes { border: 2px solid #333; margin-top: 12px; padding: 8px 10px; height: 90px; break-inside: avoid; font: 13px "Courier New", Courier, monospace; }
</style>

<div class="paper-tools print_hide clearfix">
    <div class="pull-right">
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print();">
            <span class="glyphicon glyphicon-print">&nbsp;</span><?= lang('Common.print') ?>
        </button>
        <?php
        $exportParams = http_build_query([
            'location_id'     => $inputs['location_id'] ?? 'all',
            'category'        => $inputs['category'] ?? 'all',
            'item_count'      => $inputs['item_count'] ?? 'all',
            'sort_by'         => $inputs['sort_by'] ?? 'name',
            'hide_quantities' => $hide_quantities ? '1' : '0',
            'fields'          => $selected_fields,
        ]);
        ?>
        <a href="<?= site_url('reports/stock_take_export?' . $exportParams) ?>" class="btn btn-success btn-sm">
            <span class="glyphicon glyphicon-download-alt">&nbsp;</span><?= lang('Reports.stock_take_export_csv') ?>
        </a>
        <a href="<?= site_url('reports/stock_take') ?>" class="btn btn-default btn-sm">
            <span class="glyphicon glyphicon-cog">&nbsp;</span><?= lang('Reports.stock_take_configure') ?>
        </a>
    </div>

</div>

<?php
$text   = ['item_name', 'item_number', 'category', 'location_name', 'description'];
$fields = array_values(array_filter($selected_fields, static fn ($field): bool => is_string($field) && isset($available_fields[$field])));
$covers = [
    lang('Reports.as_at', [to_datetime(time())]),
    implode(', ', array_filter([lang('Reports.stock_location') . ': ' . $location_name, in_array($inputs['category'] ?? 'all', ['', 'all'], true) ? '' : $inputs['category']])),
];
?>
<div class="paper">
    <?= view('reports/paper_head', ['lines' => $covers]) ?>
    <div class="signatures"><div>Counted By:</div><div>Verified By:</div><div>Date &amp; Sign:</div></div>
    <table class="lines stock-count">
        <thead>
            <tr>
                <th class="num first" style="width:35px;">#</th>
                <?php foreach ($fields as $field) { ?>
                    <th class="<?= in_array($field, $text, true) ? '' : 'num' ?><?= $field === end($fields) ? ' last' : '' ?>"><?= esc($available_fields[$field]['label']) ?></th>
                <?php } ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach (array_values($data) as $index => $row) { ?>
                <tr class="line">
                    <td class="num"><?= $index + 1 ?></td>
                    <?php foreach ($fields as $field) {
                        $value = match ($field) {
                            'physical_count', 'variance' => '',
                            'item_name'     => (string) ($row['name'] ?? ''),
                            'quantity'      => $hide_quantities ? '' : to_quantity_decimals($row['quantity'] ?? '0'),
                            'reorder_level' => to_quantity_decimals($row['reorder_level'] ?? '0'),
                            'qty_per_pack'  => to_quantity_decimals($row['qty_per_pack'] ?? '1'),
                            'cost_price', 'unit_price' => to_currency($row[$field] ?? '0'),
                            default => (string) ($row[$field] ?? ''),
                        };
                        $writeIn = in_array($field, ['physical_count', 'variance'], true) || ($field === 'quantity' && $hide_quantities); ?>
                        <td class="<?= in_array($field, $text, true) ? '' : 'num' ?><?= $writeIn ? ' write-in' : '' ?>"><?= esc($value) ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
            <?php if ($data === []) { ?><tr><td colspan="<?= count($fields) + 1 ?>">No items matched your selected stock location and filter criteria.</td></tr><?php } ?>
        </tbody>
    </table>
    <?= view('reports/paper_totals', ['counts' => [lang('Reports.stock_take_total_items') => (string) count($data)], 'totals' => []]) ?>
    <div class="notes">Notes / Discrepancies:</div>
</div>

<?= view('partial/footer') ?>
