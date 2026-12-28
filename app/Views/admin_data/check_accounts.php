<?php
/**
 * What loading the old till's customers and laybys would do, before anything changes.
 *
 * @var list<array<string, string>> $customers
 * @var list<array<string, mixed>>  $laybys
 * @var list<array<string, mixed>>  $accounts
 * @var array<string, list<string>> $notes
 * @var float                       $total
 */
$owing  = array_filter($laybys, static fn (array $layby): bool => $layby['balance'] > 0);
$titles = [
    'differs'  => 'Does not agree with the balance the old till shows. Check these with the customer.',
    'credit'   => 'Paid more than they owe. Not loaded: write these down.',
    'cash'     => 'On the general cash customer, so nobody can be asked to pay them. Not loaded.',
    'discount' => 'Had a standing discount. Loaded without it: set it on the customer if it still applies.',
];
?>
<?= view('partial/header') ?>

<div class="panel panel-default">
    <div class="panel-heading"><strong>Check the customers and laybys</strong></div>
    <div class="panel-body">
        <p>Nothing has changed yet.</p>
        <table class="table" style="max-width: 560px;">
            <tr><td>Customers</td><td class="text-right"><strong><?= count($customers) ?></strong></td></tr>
            <tr><td>Laybys still being paid</td><td class="text-right"><strong><?= count($owing) ?></strong></td></tr>
            <tr><td>Still owed on laybys</td><td class="text-right"><strong><?= to_currency(array_sum(array_column($owing, 'balance'))) ?></strong></td></tr>
            <tr><td>Laybys fully paid, not marked collected</td><td class="text-right"><?= count($laybys) - count($owing) ?></td></tr>
            <tr><td>Customers with unpaid account sales</td><td class="text-right"><?= count($accounts) ?></td></tr>
            <tr><td>Still owed on accounts</td><td class="text-right"><?= to_currency(array_sum(array_column($accounts, 'balance'))) ?></td></tr>
        </table>
        <p class="text-muted" style="max-width: 720px;">
            The old till keeps layby payments on the customer, not on the layby. They were set against each customer's oldest layby first.
            What a customer owes in total is right; how it is divided over their laybys can differ from your own notes.
        </p>

        <?php foreach ($titles as $key => $title) { ?>
            <?php if ($notes[$key] !== []) { ?>
                <details style="margin-bottom: 8px;">
                    <summary style="cursor: pointer;"><strong><?= count($notes[$key]) ?></strong> · <?= esc($title) ?></summary>
                    <ul><?php foreach ($notes[$key] as $note) { ?><li><?= esc($note) ?></li><?php } ?></ul>
                </details>
            <?php } ?>
        <?php } ?>
        <details style="margin-bottom: 8px;">
            <summary style="cursor: pointer;">See all <?= count($laybys) ?> laybys</summary>
            <table class="table table-condensed">
                <thead><tr><th>Number</th><th>Date</th><th>Customer</th><th>Goods</th><th class="text-right">Total</th><th class="text-right">Still owed</th></tr></thead>
                <tbody><?php foreach ($laybys as $layby) { ?>
                    <tr><td><?= esc($layby['number']) ?></td><td><?= esc($layby['date']) ?></td><td><?= esc($layby['name']) ?></td><td><?= esc(implode('; ', $layby['items'])) ?></td>
                        <td class="text-right"><?= to_currency((string) $layby['total']) ?></td><td class="text-right"><?= to_currency((string) $layby['balance']) ?></td></tr>
                <?php } ?></tbody>
            </table>
        </details>

        <hr>
        <?= form_open('admin_data/loadAccounts') ?>
        <div class="form-group" style="max-width: 360px;">
            <label for="due">Balances are due by</label>
            <input id="due" name="due" type="date" class="form-control" value="<?= date('Y-m-d', strtotime('+1 month')) ?>" required>
            <p class="help-block">The old till has no due dates. After this day unpaid laybys show as overdue.</p>
        </div>
        <?php if ($accounts !== []) { ?>
            <div class="checkbox"><label><input type="checkbox" name="accounts" value="1" checked> Also load the unpaid accounts, on the Laybys page, so payments can be recorded</label></div>
        <?php } ?>
        <button class="btn btn-primary">Load them</button>
        <a class="btn btn-default" href="<?= site_url('admin_data') ?>">Cancel</a>
        <?= form_close() ?>
    </div>
</div>

<?= view('partial/footer') ?>
