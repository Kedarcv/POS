<?php
/**
 * The boxed totals at the foot of a report.
 *
 * @var array<string, string>     $counts label => formatted figure, on the left
 * @var array<string, mixed>|null $totals Reports.* key => amount, on the right
 * @var array                     $config
 */
use App\Libraries\Report_paper;

$symbol = (string) $config['currency_symbol'];
?>
<div class="paper-totals">
    <div class="top">
        <div class="counts">
            <?php foreach ($counts as $label => $figure) { ?><p><?= esc($label) ?>: <?= esc($figure) ?></p><?php } ?>
            <?php foreach ($totals ?? [] as $name => $value) {
                if (Report_paper::isQuantity($name)) { ?><p><?= lang("Reports.{$name}") ?>: <?= to_quantity_decimals((string) ($value ?? 0)) ?></p><?php }
                } ?>
        </div>
        <table>
            <?php foreach ($totals ?? [] as $name => $value) {
                if (! Report_paper::isQuantity($name)) { ?>
                <tr class="<?= Report_paper::isCost($name) ? 'cost' : '' ?>">
                    <td class="num"><?= lang("Reports.{$name}") . ' ' . esc($symbol) ?></td>
                    <td class="num"><?= esc(Report_paper::plain(to_currency((string) ($value ?? 0)), $symbol)) ?></td>
                </tr>
            <?php }
                } ?>
        </table>
    </div>
</div>
