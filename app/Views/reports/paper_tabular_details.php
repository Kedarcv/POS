<?php
/**
 * A detailed report on paper: each sale or delivery with its lines beneath it.
 *
 * @var string                          $title
 * @var list<string>                    $covers
 * @var array                           $overall_summary_data
 * @var array                           $details_data
 * @var array                           $headers
 * @var array                           $summary_data
 * @var array<int|string, list<string>> $line_prices unit price of each line, in the order of $details_data
 * @var float                           $item_count
 * @var string|null                     $editable
 * @var array                           $config
 */
use App\Libraries\Report_paper;

$symbol    = (string) $config['currency_symbol'];
$receiving = ($editable ?? '') === 'receivings';
// Where each figure sits in a line. Item attributes follow the last one.
$at = $receiving
    ? ['number' => 0, 'name' => 1, 'quantity' => 3, 'total' => 4, 'discount' => 5]
    : ['name' => 0, 'number' => 2, 'description' => 3, 'quantity' => 4, 'tax' => 6, 'total' => 7, 'cost' => 8, 'profit' => 9, 'discount' => 10];
$money   = static fn (mixed $amount): string => esc(Report_paper::plain((string) $amount, $symbol));
$count   = count($summary_data);
$total   = (float) ($overall_summary_data['total'] ?? 0);
$columns = $receiving ? 6 : 7;
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style') ?>
<?= view('reports/paper_tools', ['has_cost' => ! $receiving]) ?>

<div class="paper">
    <?= view('reports/paper_head', ['lines' => $covers]) ?>
    <table class="lines">
        <thead>
            <tr>
                <th class="first" style="width:16%;"><?= lang('Reports.eod_part_no') ?></th>
                <th><?= lang('Reports.eod_details') ?></th>
                <th class="num"><?= lang('Reports.eod_qty') ?></th>
                <th class="num"><?= lang('Reports.eod_amount') . ' ' . esc($symbol) ?></th>
                <th class="num"><?= lang('Reports.eod_discount') ?></th>
                <?php if (! $receiving) { ?><th class="num"><?= lang('Reports.eod_tax') . ' ' . esc($symbol) ?></th><?php } ?>
                <th class="num last"><?= lang('Reports.eod_total') . ' ' . esc($symbol) ?></th>
                <?php if (! $receiving) { ?>
                    <th class="num cost"><?= lang('Reports.cost') . ' ' . esc($symbol) ?></th>
                    <th class="num cost last"><?= lang('Reports.profit') . ' ' . esc($symbol) ?></th>
                <?php } ?>
            </tr>
        </thead>
        <?php foreach ($summary_data as $row) {
            $id    = $row['id'];
            $party = (string) ($row['customer_name'] ?? $row['supplier_name'] ?? '');
            $notes = array_filter([$row['reference'] ?? '', $row['comment'] ?? '']); ?>
            <tbody class="group">
                <tr class="sale">
                    <td colspan="<?= $columns ?>">
                        <?= esc(trim(($row['type_code'] ?? '') . ' ' . $id . ' ' . ($row['sale_time'] ?? $row['receiving_time']))) ?>&nbsp;
                        <?= esc(mb_strtoupper((string) ($row['employee_name'] ?? ''))) ?>
                        <?= trim($party) !== '' ? '&nbsp;' . esc($party) : '' ?>
                        <?= isset($editable) ? $row['edit'] : '' ?>
                    </td>
                    <?php if (! $receiving) { ?><td class="cost"></td><td class="cost"></td><?php } ?>
                </tr>
                <?php foreach ($details_data[$id] ?? [] as $index => $line) {
                    $extra = array_filter([isset($at['description']) ? (string) $line[$at['description']] : '']);

                    for ($i = $at['discount'] + 1; $i < count($line); $i++) {
                        if ((string) $line[$i] !== '') {
                            $extra[] = ($headers['details'][$i] ?? '') . ': ' . $line[$i];
                        }
                    } ?>
                    <tr class="line">
                        <td><?= esc((string) ($line[$at['number']] ?? '') !== '' ? $line[$at['number']] : '-') ?></td>
                        <td><?= esc((string) $line[$at['name']]) ?><?php if ($extra !== []) { ?><br><small><?= esc(implode(', ', $extra)) ?></small><?php } ?></td>
                        <td class="num"><?= esc((string) $line[$at['quantity']]) ?></td>
                        <td class="num"><?= $money($line_prices[$id][$index] ?? '') ?></td>
                        <td class="num"><?= $money($line[$at['discount']]) ?></td>
                        <?php if (! $receiving) { ?><td class="num"><?= $money($line[$at['tax']]) ?></td><?php } ?>
                        <td class="num"><?= $money($line[$at['total']]) ?></td>
                        <?php if (! $receiving) { ?><td class="num cost"><?= $money($line[$at['cost']]) ?></td><td class="num cost"><?= $money($line[$at['profit']]) ?></td><?php } ?>
                    </tr>
                <?php } ?>
                <?php if ($notes !== []) { ?>
                    <tr><td></td><td colspan="<?= $columns - 1 ?>"><small><?= esc(implode(' | ', $notes)) ?></small></td></tr>
                <?php } ?>
                <tr class="paid">
                    <td colspan="<?= $columns - 1 ?>"><?= esc((string) ($row['payment_type'] ?? '')) ?></td>
                    <td class="num"><?= $money($row['total']) ?></td>
                    <?php if (! $receiving) { ?><td class="num cost"><?= $money($row['cost']) ?></td><td class="num cost"><?= $money($row['profit']) ?></td><?php } ?>
                </tr>
            </tbody>
        <?php } ?>
        <?php if ($count === 0) { ?><tbody><tr><td colspan="<?= $columns ?>"><?= lang('Reports.nothing_found') ?></td></tr></tbody><?php } ?>
    </table>
    <?= view('reports/paper_totals', [
        'counts' => [
            lang($receiving ? 'Reports.paper_deliveries' : 'Reports.eod_invoices') => (string) $count,
            lang($receiving ? 'Reports.paper_average' : 'Reports.eod_average_invoice') => to_currency((string) ($count > 0 ? round($total / $count, 4) : 0)),
            lang('Reports.eod_items') => to_quantity_decimals((string) $item_count),
        ] + ($receiving ? [] : [
            lang('Reports.eod_average_item') => to_currency((string) (abs($item_count) > 0 ? round($total / $item_count, 4) : 0)),
        ]),
        'totals' => $overall_summary_data,
    ]) ?>
</div>

<?php if (isset($editable)) { ?>
<script type="text/javascript">
    // After a sale is corrected or deleted, every total on the page has changed.
    table_support.handle_submit = function (resource, response) {
        if (response.success) {
            window.location.reload();
        } else {
            $.notify(response.message, {type: 'danger'});
        }
        return false;
    };
    dialog_support.init('a.modal-dlg');
</script>
<?php } ?>

<?= view('partial/footer') ?>
