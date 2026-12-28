<?php
/**
 * A summary report on paper: every row, then the totals.
 *
 * @var string       $title
 * @var list<string> $covers
 * @var array        $summary_data
 * @var array        $headers
 * @var array        $data
 * @var array        $config
 */
use App\Libraries\Report_paper;

$symbol  = (string) $config['currency_symbol'];
$columns = [];

foreach ($headers as $header) {
    $columns[(string) key($header)] = (string) current($header);
}
$hasCost = isset($columns['cost']) || isset($columns['profit']);
$class   = static fn (string $key): string => trim((Report_paper::isText($key) ? '' : 'num') . (Report_paper::isCost($key) ? ' cost' : ''));
$visible = array_values(array_filter(array_keys($columns), static fn (string $key): bool => ! Report_paper::isCost($key)));
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style', ['landscape' => count($columns) > 9]) ?>
<?= view('reports/paper_tools', ['has_cost' => $hasCost]) ?>

<div class="paper">
    <?= view('reports/paper_head', ['lines' => $covers]) ?>
    <table class="lines">
        <thead>
            <tr>
                <?php foreach ($columns as $key => $label) { ?>
                    <th class="<?= $class($key) . ($key === $visible[0] ? ' first' : '') . ($key === end($visible) || $key === array_key_last($columns) ? ' last' : '') ?>"><?= esc($label) . (Report_paper::isMoney($key) ? ' ' . esc($symbol) : '') ?></th>
                <?php } ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($data as $row) {
                if (($row['trans_group'] ?? '') === '--') { ?>
                    <tr class="rule"><td colspan="<?= count($columns) ?>"></td></tr>
                <?php continue;
                } ?>
                <tr class="line">
                    <?php foreach (array_keys($columns) as $key) {
                        $cell = (string) ($row[$key] ?? ''); ?>
                        <td class="<?= $class($key) ?>"><?= esc(Report_paper::isMoney($key) ? Report_paper::plain($cell, $symbol) : $cell) ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
            <?php if ($data === []) { ?><tr><td colspan="<?= count($columns) ?>"><?= lang('Reports.nothing_found') ?></td></tr><?php } ?>
        </tbody>
    </table>
    <?= view('reports/paper_totals', [
        'counts' => [lang('Reports.paper_lines') => (string) count(array_filter($data, static fn (array $row): bool => ($row['trans_group'] ?? '') !== '--'))],
        'totals' => $summary_data,
    ]) ?>
</div>

<?= view('partial/footer') ?>
