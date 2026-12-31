<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Layby_lib;
use App\Libraries\Print_shop;
use App\Models\Printjob;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * Profit, stock value and takings are for the people they are ticked for.
 *
 * @internal
 */
final class ManagementReportsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    #[DataProvider('provideOnlyThoseTickedSeeThem')]
    public function testOnlyThoseTickedSeeThem(string $page, string $text): void
    {
        $grants = ['home', 'reports', 'reports_sales', 'branches'];
        $this->signIn($this->insertEmployee(['username' => 'plain'], $grants));
        $this->get($page)->assertRedirect();

        $this->signIn($this->insertEmployee(['username' => 'boss', 'email' => 'boss@test.com'], [...$grants, 'reports_management']));
        $result = $this->get($page);
        $result->assertStatus(200);
        $result->assertSee($text);
    }

    public static function provideOnlyThoseTickedSeeThem(): iterable
    {
        yield ['reports/profit_loss', 'Gross profit'];

        yield ['reports/stock_account', 'Closing stock'];

        yield ['reports/stock_account?items=1&location=1', 'Opening stock'];

        yield ['reports/fiscal_sales', 'Fiscal'];

        yield ['branches/reports', 'Combined figures'];
    }

    public function testTheListOnlyOffersThemToThosePeople(): void
    {
        $this->signIn($this->insertEmployee(['username' => 'plain'], ['home', 'reports', 'reports_sales']));
        $this->get('reports')->assertDontSee('Profit and loss');
        $this->signIn($this->insertEmployee(['username' => 'boss', 'email' => 'boss@test.com'], ['home', 'reports', 'reports_management']));
        $this->get('reports')->assertSee('Profit and loss');
    }

    public function testLaybyPagesShowTheClientsHistory(): void
    {
        $db = db_connect();
        $db->table('people')->insert(['first_name' => 'Rudo', 'last_name' => 'Layby', 'email' => '', 'phone_number' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $customer = $db->insertID();
        $db->table('customers')->insert(['person_id' => $customer, 'taxable' => 1, 'employee_id' => 1, 'consent' => 0]);
        $layby = (new Layby_lib())->savePlan(['customer_id' => $customer, 'total_amount' => 90, 'deposit_amount' => 40, 'installment_count' => 1, 'employee_id' => 1, 'notes' => 'Blue kettle']);
        $this->signIn(1);
        $this->get('laybys')->assertSee('Rudo Layby');
        $this->get('laybys/view/' . $layby)->assertSee('Client history');
        $page = $this->get('laybys/history/' . $customer);
        $page->assertSee('Blue kettle');
        $page->assertSee('40.00');
        $page->assertSee('50.00');

        $payment = $db->table('layby_payments')->where('layby_id', $layby)->get()->getRow();
        $voucher = $this->get('laybys/voucher/' . $payment->id);
        $voucher->assertStatus(200);
        $this->assertSame(2, substr_count((string) $voucher->response()->getBody(), 'Rudo Layby'), 'One copy to give, one to keep.');
        $voucher->assertSee('Deposit on layby');
        $voucher->assertSee('40.00');
        $this->get('laybys/voucher/999999')->assertRedirect();
    }

    public function testTheInvoiceIsPlainAndTheVoucherShowsTheMoneyReceived(): void
    {
        $db   = db_connect();
        $item = $this->insertPlainItem();
        $db->table('sales')->insert(['sale_time' => date('Y-m-d H:i:s'), 'employee_id' => 1, 'comment' => '', 'sale_status' => COMPLETED]);
        $sale = $db->insertID();
        $db->table('sales_items')->insert(['sale_id' => $sale, 'item_id' => $item, 'line' => 1, 'description' => '', 'quantity_purchased' => 1, 'item_cost_price' => 1, 'item_unit_price' => 30, 'discount' => 0, 'item_location' => 1]);
        $db->table('sales_payments')->insertBatch([
            ['sale_id' => $sale, 'payment_type' => lang('Sales.cash'), 'payment_amount' => 20, 'employee_id' => 1, 'reference_code' => ''],
            ['sale_id' => $sale, 'payment_type' => lang('Sales.due'), 'payment_amount' => 10, 'employee_id' => 1, 'reference_code' => ''],
        ]);
        $this->signIn(1);
        service('renderer')->resetData();
        $invoice = (string) $this->get('sales/invoice/' . $sale)->response()->getBody();
        $paper   = substr($invoice, (int) strpos($invoice, 'id="page-wrap"'), (int) strpos($invoice, '</table>', (int) strpos($invoice, 'inv-table')) - (int) strpos($invoice, 'id="page-wrap"'));
        $this->assertStringContainsString('logo.png', $paper);
        $this->assertStringContainsString('30.00', $paper);
        $this->assertDoesNotMatchRegularExpression('/tax|\bVAT\b|slogan|terms/i', strip_tags($paper));
        $this->assertStringNotContainsString('Terms &amp; Conditions', $invoice);
        $voucher = $this->get('sales/voucher/' . $sale);
        $voucher->assertStatus(200);
        $voucher->assertSee('20.00');
        $voucher->assertDontSee('30.00');
    }

    private function insertPlainItem(): int
    {
        db_connect()->table('items')->insert(['name' => 'Voucher item', 'category' => 'T', 'supplier_id' => null, 'item_number' => null, 'description' => '', 'cost_price' => 1, 'unit_price' => 30, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'hsn_code' => '']);

        return (int) db_connect()->insertID();
    }

    public function testTheWholePathOfAJobAtTheTill(): void
    {
        $db = db_connect();
        $db->table('print_pricing')->insert(['name' => 'Banners', 'job_type' => 'banner', 'material' => '', 'min_quantity' => 1, 'price_per_unit' => 10, 'setup_fee' => 0, 'is_active' => 1, 'price_basis' => 'm2']);
        $cashier = 1;
        $as      = function (int $person): void {
            $this->signIn($person);
        };

        $order = ['job_type' => 'banner', 'quantity' => '1', 'width_mm' => '2000', 'height_mm' => '1000', 'details' => 'Two metres'];

        foreach (['', '0', '11'] as $score) {
            $as($cashier);
            $this->assertFalse($this->decode($this->post('sales/send_to_printing', $order + ['difficulty' => $score]))['success'], 'The till says how hard a job is.');
        }
        $as($cashier);
        $free = $this->insertEmployee(['username' => 'freeprinter'], ['home', 'printjobs']);
        $busy = $this->insertEmployee(['username' => 'busyprinter'], ['home', 'printjobs']);
        $db->table('print_jobs')->insert(['job_number' => 'PRINT-BUSY', 'job_type' => 'banner', 'quantity' => 1, 'status' => 'collected', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $db->table('print_jobs')->where('job_number', 'PRINT-BUSY')->update(['status' => 'printing', 'assigned_to' => $busy, 'accepted_by' => $busy, 'accepted_at' => date('Y-m-d H:i:s')]);
        $as($cashier);
        $people = array_column($this->decode($this->get('sales/print_people'))['people'], null, 'id');
        $this->assertSame(['free', 'busy', 'busy, 1 job'], [$people[$free]['state'], $people[$busy]['state'], $people[$busy]['about']]);
        $db->table('print_jobs')->where('job_number', 'PRINT-BUSY')->update(['status' => 'collected']);
        $outsider = $this->insertEmployee(['username' => 'noprinter'], ['home', 'sales']);
        $as($cashier);
        $this->assertFalse($this->decode($this->post('sales/send_to_printing', $order + ['difficulty' => '7', 'assigned_to' => (string) $outsider]))['success'], 'Someone without print jobs would never see it.');
        $as($cashier);
        $sent = $this->decode($this->post('sales/send_to_printing', $order + ['difficulty' => '7', 'assigned_to' => (string) $busy, 'finish' => 'gloss', 'colors' => 'bw', 'machine' => 'Roland']));
        $this->assertTrue($sent['success'] ?? false, json_encode($sent));
        $job = $db->table('print_jobs')->orderBy('id', 'DESC')->get()->getRow();
        $this->assertSame('20.00', $job->total_cost);
        $this->assertSame([$busy, 'gloss', 'bw', 'Roland'], [(int) $job->assigned_to, $job->finish, $job->colors, $job->machine]);
        $this->assertSame(1, $db->table('notifications')->where(['person_id' => $busy, 'type' => 'job_assigned', 'link' => '/printjobs/view/' . $job->id])->countAllResults());

        $as($this->insertEmployee(['username' => 'printer'], ['home', 'printjobs', 'machines']));
        $this->post('printjobs/design_request/' . $job->id, ['note' => 'Blurred logo'])->assertRedirect();
        $as($cashier);
        $row = $this->decode($this->get('sales/print_queue'))['jobs'][0];
        $this->assertSame([$job->job_number, 'Blurred logo', true, true, 7], [$row['number'], $row['design'], $row['here'], $row['priced'], $row['score']]);
        $as($cashier);
        $this->assertTrue($this->decode($this->post('sales/print_difficulty/' . $job->id, ['difficulty' => '8']))['success']);
        $as($cashier);
        $this->assertFalse($this->decode($this->post('sales/print_difficulty/' . $job->id, ['difficulty' => '12']))['success']);
        $this->assertSame([8, $cashier], array_map('intval', array_values($db->table('print_jobs')->select('difficulty, difficulty_by')->where('id', $job->id)->get()->getRowArray())));
        $this->assertStringContainsString('20.00', $row['owed']);

        $as($cashier);
        $this->assertTrue($this->decode($this->post('sales/print_design/' . $job->id, ['answer' => 'approved', 'fee' => '5']))['success']);
        $as($cashier);
        $row = $this->decode($this->get('sales/print_queue'))['jobs'][0];
        $this->assertNull($row['design']);
        $this->assertStringContainsString('25.00', $row['owed']);

        $as($cashier);
        service('renderer')->resetData(); // Pages of earlier requests leave their variables behind.
        $page = $this->post('sales/print_pay', ['reference' => $job->job_number]);
        $page->assertSee($job->job_number);
        $page->assertSee('25.00');
    }

    public function testMachinesMaterialsAndStockFromThePrintShop(): void
    {
        $db       = db_connect();
        $operator = $this->insertEmployee(['username' => 'printer'], ['home', 'printjobs', 'machines']);
        $db->table('items')->insert(['name' => 'Ink bottle', 'category' => 'INK', 'item_number' => 'INKB', 'description' => '', 'cost_price' => 18, 'unit_price' => 30, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => HAS_STOCK, 'item_type' => ITEM, 'deleted' => 0]);
        $item = $db->insertID();
        $db->table('item_quantities')->insert(['item_id' => $item, 'location_id' => 1, 'quantity' => 6]);

        $this->signIn($operator);
        $this->assertSame('Roland', $this->decode($this->post('printjobs/quick_add/machine', ['name' => 'Roland', 'machine_type' => 'large_format']))['name'] ?? null);
        $this->signIn($operator);
        $this->assertArrayHasKey('id', $this->decode($this->post('printjobs/quick_add/material', ['name' => 'Canvas', 'category' => 'substrate', 'unit' => 'm2'])));
        $this->signIn($operator);
        $found = $this->decode($this->get('printjobs/stock_search?term=ink'));
        $this->assertStringContainsString('Ink bottle', $found[0]['label']);
        $this->assertEqualsWithDelta(6.0, $found[0]['stock'][1], 0.001);

        foreach (['term=bottle+ink' => 1, 'term=INKB' => 1, 'term=NKB' => 1, 'term=ink+xyzzy' => 0, 'item=' . $item => 1, 'term=' => 1] as $query => $hits) {
            $this->signIn($operator);
            $this->assertCount($hits, array_filter($this->decode($this->get('printjobs/stock_search?' . $query)), static fn (array $row): bool => $row['value'] === (int) $item), $query);
        }
        $this->signIn($operator);
        $this->post('printjobs/take_stock', ['item_id' => $item, 'location_id' => 1, 'items' => '1', 'gives' => '1000', 'material_id' => '0', 'name' => 'Cyan', 'unit' => 'ml', 'category' => 'ink'])->assertRedirect();
        $this->assertEqualsWithDelta(5.0, (float) $db->table('item_quantities')->where(['item_id' => $item, 'location_id' => 1])->get()->getRow()->quantity, 0.001);
        $this->assertSame(1, $db->table('expenses')->where('amount', 18)->countAllResults());

        foreach (['printjobs/materials', 'printjobs/clients'] as $page) {
            $this->signIn($operator);
            $this->get($page)->assertStatus(200);
        }
    }

    private function decode(TestResponse $result): array
    {
        $data = json_decode((string) $result->response()->getBody(), true);
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : ['body' => substr((string) $result->response()->getBody(), 0, 500)];
    }

    public function testOperatorsSeeAReferenceAndNoAmounts(): void
    {
        db_connect()->table('print_pricing')->insert(['name' => 'Stickers', 'job_type' => 'sticker', 'material' => '', 'min_quantity' => 1, 'price_per_unit' => 4321.00, 'setup_fee' => 0, 'is_active' => 1]);
        $operator = $this->insertEmployee(['username' => 'printer'], ['home', 'printjobs', 'machines']);
        $this->signIn($operator);
        $job = (new Print_shop())->create(['job_type' => 'sticker', 'quantity' => 1, 'assigned_to' => $operator], $operator);
        $this->assertSame('4321.00', $job->total_cost);

        foreach (['printjobs', 'printjobs/view/' . $job->id, 'printjobs/slip/' . $job->id, 'printjobs/mine', 'printjobs/mine/' . $job->id, 'printjobs/myjobs', 'printjobs/quote?job_type=sticker&quantity=1'] as $page) {
            $result = $this->get($page);
            $result->assertStatus(200);
            $result->assertDontSee('4321.00');
        }
        $this->get('printjobs/slip/' . $job->id)->assertSee($job->job_number);

        (new Print_shop())->askForDesign((int) $job->id, 'Fix the logo', $operator);
        $this->post('printjobs/design_answer/' . $job->id, ['answer' => 'approved', 'fee' => '99'])->assertRedirect();
        $this->assertSame('4321.00', model(Printjob::class)->find($job->id)->total_cost);
    }
}
