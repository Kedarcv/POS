<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Layby_lib;
use App\Libraries\Print_prices;
use App\Libraries\Print_shop;
use App\Libraries\Print_till;
use App\Libraries\Sale_lib;
use App\Libraries\Sync\Catalogue;
use App\Libraries\Sync\Sync_settings;
use App\Models\Appconfig;
use App\Models\Branch;
use App\Models\Item;
use App\Models\Laybyinstallment;
use App\Models\Laybypayment;
use App\Models\Printjob;
use App\Models\Reports\Profit_loss;
use App\Models\Reports\Stock_account;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * Prices from the list, paying by reference, design fees, shop stock used for
 * printing, layby payments, and the accountant's figures.
 *
 * @internal
 */
final class JobBillingTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale', 'tax']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $this->db->table('print_pricing')->emptyTable();
        session()->set('person_id', 1);
        (new Sale_lib())->clear_all();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testPrintPricesAreInWholeDollarsUntilItIsTurnedOff(): void
    {
        $this->price(['name' => 'PVC', 'job_type' => 'large_format', 'material' => 'PVC Print', 'price_per_unit' => 8, 'price_basis' => 'm2']);
        $this->price(['name' => 'Copy', 'job_type' => 'xerox', 'price_per_unit' => 0.15]);
        $prices = new Print_prices();
        $quote  = $prices->quote('large_format', 'PVC Print', 1500.0, 600.0, 1);
        $this->assertSame([7.0, 7.0], [$quote['total'], $quote['unit']]);
        $this->assertStringContainsString('rounded from 7.20', $quote['note']);
        $this->assertSame([8.0, 7.0, 7.0, 8.0], array_map(Print_prices::rounded(...), [7.5, 7.49, 7.4, 8.0]));
        $this->assertSame([1.0, 0.45], [$prices->quote('xerox', null, null, null, 4)['total'], $prices->quote('xerox', null, null, null, 3)['total']], 'Nothing becomes free.');

        // A price somebody types is theirs.
        $job = (new Print_shop())->create(['job_type' => 'large_format', 'quantity' => 1, 'total_cost' => 7.2], 1);
        $this->assertSame('7.20', $job->total_cost);

        model(Appconfig::class)->save([Print_prices::ROUND_SETTING => '0']);
        $this->assertSame(7.2, $prices->quote('large_format', 'PVC Print', 1500.0, 600.0, 1)['total']);
        model(Appconfig::class)->save([Print_prices::ROUND_SETTING => '1']);
        $this->assertSame(7.0, $prices->quote('large_format', 'PVC Print', 1500.0, 600.0, 1)['total']);
    }

    #[DataProvider('providePriceComesFromSizeMaterialAndQuantity')]
    public function testPriceComesFromSizeMaterialAndQuantity(array $job, float $total): void
    {
        $this->price(['name' => 'Banner', 'price_per_unit' => 10, 'price_basis' => 'm2', 'min_charge' => 5]);
        $this->price(['name' => 'Banner vinyl', 'material' => 'Vinyl', 'price_per_unit' => 12, 'price_basis' => 'm2', 'setup_fee' => 3]);
        $this->price(['name' => 'Banner vinyl bulk', 'material' => 'Vinyl', 'price_per_unit' => 8, 'price_basis' => 'm2', 'min_quantity' => 10]);
        $this->price(['name' => 'Sticker', 'job_type' => 'sticker', 'price_per_unit' => 0.5]);

        $this->assertEqualsWithDelta($total, (new Print_prices())->quote(...$job)['total'], 0.001);
    }

    public static function providePriceComesFromSizeMaterialAndQuantity(): iterable
    {
        yield 'by area' => [['banner', '', 2000.0, 1000.0, 1], 20.0];

        yield 'its own material first' => [['banner', ' vinyl ', 2000.0, 1000.0, 1], 27.0];

        yield 'cheaper in bulk' => [['banner', 'Vinyl', 1000.0, 1000.0, 10], 80.0];

        yield 'minimum charge' => [['banner', 'Paper', 100.0, 100.0, 1], 5.0];

        yield 'size missing' => [['banner', '', null, null, 1], 0.0];

        yield 'per piece needs no size' => [['sticker', '', null, null, 4], 2.0];

        yield 'not on the list' => [['tshirt', '', 100.0, 100.0, 1], 0.0];
    }

    public function testDtfIsSoldByItsLengthWhateverTheWidth(): void
    {
        $this->price(['name' => 'DTF Print', 'job_type' => 'dtf', 'material' => 'DTF Print', 'price_per_unit' => 8, 'price_basis' => 'metre']);
        $prices = new Print_prices();

        foreach ([null, 550.0, 1000.0] as $width) {
            $this->assertSame([16.0, 4.0], [$prices->quote('dtf', 'DTF Print', $width, 2000.0, 1)['total'], $prices->quote('dtf', 'DTF Print', $width, 500.0, 1)['total']]);
        }
        $this->assertSame([0.0, 'Enter the length in the height box to get the price.'], array_values(array_intersect_key($prices->quote('dtf', 'DTF Print', 550.0, null, 1), ['total' => 1, 'problem' => 1])));
    }

    public function testThePriceDependsOnHowItIsPrinted(): void
    {
        $this->price(['name' => 'Vinyl Print, Ecosolvent', 'job_type' => 'large_format', 'material' => 'Vinyl Print', 'print_method' => 'Ecosolvent', 'machine' => 'Eco', 'price_per_unit' => 8, 'price_basis' => 'm2']);
        $this->price(['name' => 'Vinyl Print, UV', 'job_type' => 'large_format', 'material' => 'Vinyl Print', 'print_method' => 'UV', 'machine' => 'Roll', 'price_per_unit' => 10, 'price_basis' => 'm2']);
        $this->price(['name' => 'Fasson', 'job_type' => 'xerox', 'material' => 'A4 Fasson', 'print_method' => 'Colour', 'price_per_unit' => 0.4]);
        $this->price(['name' => 'Pens', 'job_type' => 'uv_flatbed', 'material' => 'Pens', 'min_quantity' => 20, 'price_per_unit' => 2]);
        $prices = new Print_prices();

        $open = $prices->quote('large_format', 'vinyl print', 1000.0, 2000.0, 1);
        $this->assertSame([0.0, ['Ecosolvent', 'UV'], ''], [$open['total'], $open['methods'], $open['method']]);
        $uv = $prices->quote('large_format', 'vinyl print', 1000.0, 2000.0, 1, 'uv');
        $this->assertSame([20.0, 'UV', 'Roll'], [$uv['total'], $uv['method'], $uv['machine']]);
        $this->assertSame([1.0, 'Colour'], [$prices->quote('xerox', 'A4 Fasson', null, null, 2)['total'], $prices->quote('xerox', 'A4 Fasson', null, null, 2)['method']], 'Only one way: nobody has to choose.');
        $this->assertSame('The smallest order is 20.', $prices->quote('uv_flatbed', 'Pens', null, null, 5)['problem']);
        $this->assertStringContainsString('not on the price list', $prices->quote('xerox', 'Gold leaf', null, null, 5)['problem']);

        $job = (new Print_shop())->create(['job_type' => 'large_format', 'material' => 'Vinyl Print', 'print_method' => 'UV', 'width_mm' => 1000, 'height_mm' => 1000], 1);
        $this->assertSame(['10.00', 'Roll', '1 × Vinyl Print (UV)'], [$job->total_cost, $job->machine, (new Print_shop())->describe($job)]);
    }

    public function testThePriceListTravelsToTheOtherComputers(): void
    {
        $this->price(['name' => 'Old', 'price_per_unit' => 1]);
        $catalogue = new Catalogue($this->db);
        $before    = $catalogue->fingerprint();
        $prices    = [['name' => 'New', 'job_type' => 'dtf', 'material' => 'Film', 'price_per_unit' => 2, 'min_quantity' => 1, 'is_active' => 1, 'print_method' => '', 'evil' => 'x']];
        $catalogue->applyPrintShop($prices, [['name' => 'DTF 60', 'machine_type' => 'other']]);
        $catalogue->applyPrintShop($prices, [['name' => 'DTF 60', 'machine_type' => 'other']]);
        $this->assertNotSame($before, $catalogue->fingerprint());
        $this->assertSame(['New'], array_column($catalogue->prices(), 'name'));
        $this->assertSame(1, $this->db->table('print_machines')->where('name', 'DTF 60')->countAllResults());
        $catalogue->applyPrintShop([], []);
        $this->assertCount(1, $catalogue->prices(), 'An empty server list does not wipe this one.');
    }

    public function testAJobIsPaidWithItsReferenceExactlyOnce(): void
    {
        $this->price(['name' => 'Banner', 'price_per_unit' => 10, 'price_basis' => 'm2']);
        $shop = new Print_shop();
        $till = new Print_till();
        $cart = new Sale_lib();
        $job  = $shop->create(['job_type' => 'banner', 'width_mm' => 2000, 'height_mm' => 1500, 'quantity' => 1], 1);
        $this->assertSame(['30.00', 'list'], [$job->total_cost, $job->price_source]);

        $till->addToCart($cart, $job, 1);
        $line = array_values($cart->get_cart())[0];
        $this->assertSame($job->job_number, $line['serialnumber']);
        $this->assertEqualsWithDelta(30.0, (float) $line['price'], 0.001);
        $this->assertNull($till->problem($cart->get_cart()));

        $sale = $this->sale();
        $till->settle($cart->get_cart(), $sale, 1);
        $this->assertSame(0.0, Printjob::owed($this->job($job)));
        $this->assertStringContainsString('already paid', (string) $till->problem($cart->get_cart()));

        $this->line($sale, $till->itemId(), 1, 30, 0, $job->job_number);
        $till->undo([$sale], 1);
        $this->assertSame(30.0, Printjob::owed($this->job($job)));
    }

    public function testTheTillApprovesTheDesignFeeNotThePrintShop(): void
    {
        $this->price(['name' => 'Sticker', 'job_type' => 'sticker', 'price_per_unit' => 5]);
        $shop = new Print_shop();
        $till = new Print_till();
        $job  = $shop->create(['job_type' => 'sticker', 'quantity' => 2], 1);
        $shop->askForDesign((int) $job->id, 'The logo is blurred', 1);
        $this->refuses(fn () => $till->addToCart(new Sale_lib(), $this->job($job), 1), 'needs design work');

        $job = $shop->answerDesign((int) $job->id, true, 7.5, 1);
        $this->assertSame(['17.50', '7.50', 'approved'], [$job->total_cost, $job->design_fee, $job->design_answer]);
        $this->refuses(static fn () => $shop->answerDesign((int) $job->id, true, 5, 1), 'No design work');

        // Changing the size later keeps the fee.
        model(Printjob::class)->update($job->id, ['quantity' => 4]);
        $shop->reprice((int) $job->id);
        $this->assertSame('27.50', $this->job($job)->total_cost);
    }

    public function testInkTakenFromStockIsAnExpenseOnce(): void
    {
        $ink  = $this->item('Black ink', 20, 5);
        $shop = new Print_shop();
        $shop->takeFromStock($ink, 1, 2, 2000, ['id' => 0, 'name' => 'Ink black', 'unit' => 'ml', 'category' => 'ink'], 1);

        $material = $this->db->table('print_materials')->where('name', 'Ink black')->get()->getRow();
        $this->assertEqualsWithDelta(2000.0, (float) $material->current_stock, 0.001);
        $this->assertEqualsWithDelta(0.02, (float) $material->unit_cost, 0.00001);
        $this->assertEqualsWithDelta(3.0, (float) $this->db->table('item_quantities')->where(['item_id' => $ink, 'location_id' => 1])->get()->getRow()->quantity, 0.001);
        $this->assertEqualsWithDelta(40.0, $this->spent(), 0.001);

        $job = $shop->create(['job_type' => 'banner'], 1);
        $shop->useMaterial((int) $job->id, (int) $material->id, 500, false, 1);
        $this->assertEqualsWithDelta(40.0, $this->spent(), 0.001, 'It was already an expense when it left the shelf.');
        $this->refuses(static fn () => $shop->takeFromStock($ink, 1, 4, 4000, ['id' => (int) $material->id, 'name' => '', 'unit' => '', 'category' => ''], 1), 'only 3');
        $this->assertEqualsWithDelta(40.0, $this->spent(), 0.001);
    }

    public function testEveryLaybyPaymentIsKept(): void
    {
        $customer = $this->customer();
        $layby    = new Layby_lib();
        $id       = $layby->savePlan(['customer_id' => $customer, 'total_amount' => 100, 'deposit_amount' => 20, 'installment_count' => 2, 'employee_id' => 1]);
        $layby->savePlan(['customer_id' => $customer, 'total_amount' => 100, 'deposit_amount' => 30, 'installment_count' => 2, 'employee_id' => 1], $id);
        $first = model(Laybyinstallment::class)->where('layby_id', $id)->orderBy('installment_number')->first();
        $layby->pay((int) $first->id, 15, 'ecocash', 'REF1', 1);
        $layby->pay((int) $first->id, 5, 'cash', null, 1);

        $rows = model(Laybypayment::class)->forCustomer($customer);
        $this->assertSame([['deposit', '30.00'], ['payment', '15.00'], ['payment', '5.00']], array_map(static fn (object $r): array => [$r->kind, $r->amount], $rows));
        $this->assertSame('REF1', $rows[1]->reference);
    }

    public function testProfitAndLossAddsUp(): void
    {
        $item = $this->item('Mug', 4, 0);
        $sale = $this->sale('2031-05-10 10:00:00');
        $this->line($sale, $item, 3, 10, 4);
        // 15% VAT inside the price.
        $this->db->table('sales_items_taxes')->insert(['sale_id' => $sale, 'item_id' => $item, 'line' => 1, 'name' => 'VAT', 'percent' => 15, 'tax_type' => 0, 'item_tax_amount' => 3.91]);
        $return = $this->sale('2031-05-11 10:00:00', SALE_TYPE_RETURN);
        $this->line($return, $item, -1, 10, 4, null, 0);
        $quote = $this->sale('2031-05-12 10:00:00', SALE_TYPE_QUOTE);
        $this->line($quote, $item, 50, 10, 4);
        (new Print_shop())->bookMaterialExpense(2.5, 'Ink', 1);
        $this->db->table('expenses')->where('description', 'Ink')->update(['date' => '2031-05-10 09:00:00']);
        $this->db->table('branches')->insert(['code' => 'ZZZ', 'name' => 'Bulawayo', 'is_self' => 0]);
        $branch = $this->db->insertID();
        $this->db->table('branch_sales')->insert(['branch_id' => $branch, 'sale_id' => 1, 'sale_time' => '2031-05-10 12:00:00', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS, 'total' => 100, 'tax' => 10, 'cost' => 50]);

        $report = (new Profit_loss())->getData('2031-05-01', '2031-05-31');
        $this->assertSame([130.0, -10.0, 13.91, 106.09], [$report['sales'], $report['returns'], $report['vat'], $report['net']]);
        // Three mugs sold, one came back broken: it is not on the shelf, so all three are gone.
        $this->assertSame([58.0, 4.0, 44.09], [$report['cost'], $report['damaged'], $report['gross']]);
        $this->assertSame([2.5, 41.59], [$report['spent'], $report['profit']]);
    }

    public function testStockOpensPlusMovementsCloses(): void
    {
        $item = $this->item('Pen', 2, 0);

        foreach ([['2031-04-30 10:00:00', 'RECV 1', 10], ['2031-05-02 10:00:00', 'RECV 2', 5], ['2031-05-03 10:00:00', 'POS 7 (Till two)', -4], ['2031-05-04 10:00:00', 'Print shop: Pens', -1], ['2031-05-05 10:00:00', 'Counted', 2], ['2031-06-01 10:00:00', 'POS 8', -3]] as [$date, $comment, $quantity]) {
            $this->db->table('inventory')->insert(['trans_items' => $item, 'trans_user' => 1, 'trans_date' => $date, 'trans_comment' => $comment, 'trans_location' => 1, 'trans_inventory' => $quantity]);
        }
        $report = (new Stock_account())->getData('2031-05-01', '2031-05-31', true, 1);
        $line   = array_values(array_filter($report['rows'], static fn (array $row): bool => $row['name'] === 'Pen'))[0];
        $this->assertSame([10.0, 5.0, -4.0, -1.0, 2.0, 12.0], [$line['opening_qty'], $line['received_qty'], $line['sold_qty'], $line['printing_qty'], $line['adjusted_qty'], $line['closing_qty']]);
        $this->assertSame(24.0, $line['closing']);
    }

    public function testATillElsewhereCanTakeTheMoneyForAJobMadeHere(): void
    {
        $this->price(['name' => 'Sticker', 'job_type' => 'sticker', 'price_per_unit' => 5]);
        model(Branch::class)->insert(['code' => 'PC9', 'name' => 'Front till']);
        (new Sync_settings($this->db))->set(['sync_role' => Sync_settings::HQ]);
        $job   = (new Print_shop())->create(['job_type' => 'sticker', 'quantity' => 2], 1);
        $till  = new Print_till();
        $offer = $till->offer($job->job_number);
        $this->assertSame([$job->job_number, 10.0], [$offer['number'], $offer['owed']]);

        $till->paidElsewhere('PC9', ['reference' => $job->job_number, 'amount' => 10, 'sale' => 44]);
        $saved = $this->job($job);
        $this->assertSame([0.0, null], [Printjob::owed($saved), $saved->sale_id], 'Sale 44 is another computer\'s number.');
        $this->refuses(static fn () => $till->offer($job->job_number), 'already paid');
    }

    private function refuses(callable $task, string $why): void
    {
        try {
            $task();
        } catch (DomainException $e) {
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }
        $this->fail("Nothing refused it: {$why}");
    }

    private function price(array $row): void
    {
        $this->db->table('print_pricing')->insert($row + ['job_type' => 'banner', 'material' => '', 'min_quantity' => 1, 'setup_fee' => 0, 'is_active' => 1]);
    }

    private function job(object $job): object
    {
        return model(Printjob::class)->find($job->id);
    }

    private function spent(): float
    {
        return (float) $this->db->table('expenses')->selectSum('amount', 'total')->where('deleted', 0)->get()->getRow()->total;
    }

    private function sale(string $time = '2031-01-01 10:00:00', int $type = SALE_TYPE_POS): int
    {
        $this->db->table('sales')->insert(['sale_time' => $time, 'employee_id' => 1, 'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => $type]);

        return $this->db->insertID();
    }

    private function line(int $sale, int $item, float $quantity, float $price, float $cost, ?string $serial = null, int $restock = 1): void
    {
        $this->db->table('sales_items')->insert(['sale_id' => $sale, 'item_id' => $item, 'line' => 1, 'quantity_purchased' => $quantity, 'item_unit_price' => $price, 'item_cost_price' => $cost, 'serialnumber' => $serial, 'item_location' => 1, 'restock' => $restock]);
    }

    private function item(string $name, float $cost, float $quantity): int
    {
        $data = ['name' => $name, 'category' => 'C', 'item_number' => null, 'description' => '', 'cost_price' => $cost, 'unit_price' => $cost * 2, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'stock_type' => HAS_STOCK];
        model(Item::class)->save_value($data);
        $this->db->table('item_quantities')->replace(['item_id' => $data['item_id'], 'location_id' => 1, 'quantity' => $quantity]);

        return (int) $data['item_id'];
    }

    private function customer(): int
    {
        $this->db->table('people')->insert(['first_name' => 'Lay', 'last_name' => 'By', 'email' => '', 'phone_number' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $id = $this->db->insertID();
        $this->db->table('customers')->insert(['person_id' => $id, 'taxable' => 1, 'employee_id' => 1, 'consent' => 0]);

        return $id;
    }
}
