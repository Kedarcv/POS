<?php
/**
 * What loading the old till's stock would do, before anything changes.
 *
 * @var list<array<string, mixed>>  $items
 * @var array<string, list<string>> $notes
 * @var int                         $current
 */
$selling = array_filter($items, static fn (array $item): bool => ! $item['retired']);
$retired = count($items) - count($selling);
$sum     = static fn (string $column): float => array_sum(array_map(static fn (array $item): float => $item[$column] * $item['quantity'], $selling));
$titles  = [
    'negative'    => 'Less than nothing in stock: loaded as 0. Count these.',
    'no_price'    => 'No selling price',
    'below_cost'  => 'Sold for less than they cost',
    'shared_code' => 'Same barcode as another item: loaded without a barcode',
    'no_category' => 'No category: loaded under UNCATEGORISED',
];
?>
<?= view('partial/header') ?>

<div class="panel panel-default">
    <div class="panel-heading"><strong>Check the new stock</strong></div>
    <div class="panel-body">
        <p>Nothing has changed yet.</p>
        <table class="table" style="max-width: 520px;">
            <tr><td>Items on sale now, to be replaced</td><td class="text-right"><strong><?= $current ?></strong></td></tr>
            <tr><td>Items to load</td><td class="text-right"><strong><?= count($selling) ?></strong></td></tr>
            <tr><td>Categories</td><td class="text-right"><?= count(array_unique(array_column($selling, 'category'))) ?></td></tr>
            <tr><td>Stock at cost</td><td class="text-right"><?= to_currency($sum('cost')) ?></td></tr>
            <tr><td>Stock at selling price</td><td class="text-right"><?= to_currency($sum('price')) ?></td></tr>
        </table>

        <?php foreach ($titles as $key => $title) { ?>
            <?php if ($notes[$key] !== []) { ?>
                <details style="margin-bottom: 8px;">
                    <summary style="cursor: pointer;"><strong><?= count($notes[$key]) ?></strong> · <?= esc($title) ?></summary>
                    <ul><?php foreach ($notes[$key] as $note) { ?><li><?= esc($note) ?></li><?php } ?></ul>
                </details>
            <?php } ?>
        <?php } ?>

        <hr>
        <?= form_open('admin_data/replaceStock') ?>
        <div class="form-group" style="max-width: 360px;">
            <label for="vat">VAT already inside every price (%)</label>
            <input id="vat" name="vat" class="form-control" inputmode="decimal" value="15.5">
            <p class="help-block">Prices stay the same; the POS works out the VAT inside them. Leave it empty if the shop does not charge VAT.</p>
        </div>
        <?php if ($retired > 0) { ?>
            <div class="checkbox"><label><input type="checkbox" name="retired" value="1"> Also load the <?= $retired ?> items the old till marked "~" as no longer sold</label></div>
        <?php } ?>
        <div class="form-group" style="max-width: 360px;">
            <label for="confirmation">Type REPLACE STOCK</label>
            <input id="confirmation" name="confirmation" class="form-control" autocomplete="off" required>
        </div>
        <button class="btn btn-danger">Replace the stock</button>
        <a class="btn btn-default" href="<?= site_url('admin_data') ?>">Cancel</a>
        <?= form_close() ?>
    </div>
</div>

<?= view('partial/footer') ?>
