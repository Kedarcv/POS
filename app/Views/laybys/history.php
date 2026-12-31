<?php
/**
 * Everything one customer ever put on layby and paid for it, on paper.
 *
 * @var object       $customer
 * @var list<object> $laybys   with items
 * @var list<object> $payments
 * @var array        $config
 */
use App\Models\Laybypayment;

$symbol = esc($config['currency_symbol']);
$money  = static fn ($amount): string => to_currency_no_money((string) round((float) $amount, 2));
$name   = trim($customer->first_name . ' ' . $customer->last_name) ?: (string) $customer->company_name;
$live   = array_filter($laybys, static fn (object $l): bool => $l->status !== 'cancelled');
$total  = array_sum(array_column($live, 'total_with_interest'));
$owed   = array_sum(array_column($live, 'balance'));
$old    = array_filter($payments, static fn (object $p): bool => $p->kind === Laybypayment::OLD);
$kinds  = [Laybypayment::DEPOSIT => 'Deposit', Laybypayment::PAYMENT => 'Payment', Laybypayment::OLD => 'Old till'];
$date   = static fn (?string $day): string => empty($day) ? '-' : to_date(strtotime($day));
?>
<?= view('partial/header') ?>
<?= view('reports/paper_style') ?>
<div class="paper-tools print_hide clearfix">
    <a class="btn btn-default btn-sm" href="<?= base_url('laybys') ?>"><span class="glyphicon glyphicon-arrow-left"></span> <?= lang('Laybys.title') ?></a>
    <button type="button" class="btn btn-primary btn-sm pull-right" onclick="window.print()"><span class="glyphicon glyphicon-print"></span> <?= lang('Common.print') ?></button>
</div>
<div class="paper">
    <?= view('reports/paper_head', ['title' => 'Layby history', 'lines' => [$name, trim((string) $customer->phone_number)]]) ?>
    <h2>Laybys</h2>
    <table class="lines">
        <thead><tr><th class="first">Layby</th><th>Started</th><th>Due</th><th>Status</th><th class="num">Total <?= $symbol ?></th><th class="num">Paid <?= $symbol ?></th><th class="num last">Balance <?= $symbol ?></th></tr></thead>
        <?php foreach ($laybys as $layby) { ?>
        <tbody class="group">
            <tr class="sale">
                <td><a href="<?= base_url('laybys/view/' . (int) $layby->id) ?>"><?= esc($layby->layby_number) ?></a></td><td><?= $date($layby->start_date) ?></td><td><?= $date($layby->end_date) ?></td><td><?= lang('Laybys.' . $layby->status) ?></td>
                <td class="num"><?= $money($layby->total_with_interest) ?></td><td class="num"><?= $money((float) $layby->total_with_interest - (float) $layby->balance) ?></td><td class="num"><?= $money($layby->balance) ?></td>
            </tr>
            <?php foreach ($layby->items as $item) { ?><tr class="line"><td colspan="7"><?= esc($item) ?></td></tr><?php } ?>
        </tbody>
        <?php } ?>
        <?php if ($laybys === []) { ?><tbody><tr><td colspan="7">No laybys.</td></tr></tbody><?php } ?>
    </table>
    <h2>Payments</h2>
    <table class="lines">
        <thead><tr><th class="first">Date</th><th>For</th><th>Kind</th><th>Method</th><th>Reference</th><th>Taken by</th><th class="num last">Amount <?= $symbol ?></th></tr></thead>
        <tbody>
        <?php foreach ($payments as $payment) { ?>
            <tr class="line">
                <td><a href="<?= base_url('laybys/voucher/' . (int) $payment->id) ?>" title="Receipt voucher"><?= $date($payment->paid_at) ?></a></td><td><?= esc($payment->layby_number ?? 'Account') ?></td><td><?= $kinds[$payment->kind] ?? esc($payment->kind) ?></td>
                <td><?= esc(ucfirst(str_replace('_', ' ', (string) $payment->method))) ?></td><td><?= esc((string) $payment->reference) ?></td><td><?= esc((string) $payment->taken_by) ?></td><td class="num"><?= $money($payment->amount) ?></td>
            </tr>
        <?php } ?>
        <?php if ($payments === []) { ?><tr><td colspan="7">No payments recorded.</td></tr><?php } ?>
        </tbody>
    </table>
    <?php if ($old !== []) { ?><p>The old till kept one account for each customer, so its payments are not split by layby. They are already counted in the balances above.</p><?php } ?>
    <div class="paper-totals"><div class="top">
        <div class="counts"><p>Laybys: <?= count($live) ?></p><p>Payments: <?= count($payments) ?></p></div>
        <table>
            <tr><td class="num">Total of laybys <?= $symbol ?></td><td class="num"><?= $money($total) ?></td></tr>
            <tr><td class="num">Paid <?= $symbol ?></td><td class="num"><?= $money($total - $owed) ?></td></tr>
            <tr><td class="num"><strong>Still owed <?= $symbol ?></strong></td><td class="num"><strong><?= $money($owed) ?></strong></td></tr>
        </table>
    </div></div>
</div>
<?= view('partial/footer') ?>
