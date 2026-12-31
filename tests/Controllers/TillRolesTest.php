<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Fiscal_choice;
use App\Libraries\Stock_counter;
use App\Libraries\Sync\Mirror;
use App\Libraries\Sync\Snapshot;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Reports\End_of_day;
use App\Models\Reports\Fiscal_sales;
use App\Models\Role;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * The fiscal till, the non-fiscal till, and the reports about both.
 *
 * @internal
 */
final class TillRolesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $taxable;
    private int $exempt;
    private int $store;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale', 'tax']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $this->store   = (int) db_connect()->table('stock_locations')->where('location_name', 'Store')->get()->getRow()->location_id;
        $counter       = new Stock_counter();
        $this->taxable = $counter->createItem(['name' => 'Fiscal mug', 'category' => 'Mugs', 'item_number' => '6000000000017', 'cost_price' => 4, 'unit_price' => 10]);
        $this->exempt  = $counter->createItem(['name' => 'Exempt book', 'category' => 'Books', 'item_number' => '6000000000024', 'cost_price' => 1, 'unit_price' => 3]);
        db_connect()->table('items')->where('item_id', $this->exempt)->update(['fiscal' => 0]);

        foreach ([$this->taxable, $this->exempt] as $item) {
            model(Item_quantity::class)->change_quantity($item, $this->store, 10);
        }
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testBothRolesComeWithTheWholePointOfSale(): void
    {
        foreach (['Fiscal till' => 'fiscal', 'Non-fiscal till' => 'exempt'] as $name => $rule) {
            $role = db_connect()->table('roles')->where('name', $name)->get()->getRow();
            $this->assertSame($rule, $role->till_rule);
            $permissions = model(Role::class)->getPermissionIds((int) $role->role_id);
            $this->assertContains('sales', $permissions);
            $this->assertContains('sales_Store', $permissions);
            $this->assertNotContains('items', $permissions);
            $this->assertNotContains('reports', $permissions);
        }
    }

    public function testEverySaleOnTheFiscalTillIsFiscal(): void
    {
        $this->signInAs('Fiscal till', 'fiscaltill');
        $this->add($this->taxable);
        $this->add($this->exempt)->assertSee('Fiscal till.');
        $this->keep($this->post('sales/setFiscal/1', ['fiscal' => '0']));
        $sale  = $this->pay(13);
        $lines = array_column(db_connect()->table('sales_items')->where('sale_id', $sale)->get()->getResultArray(), 'fiscal');
        $this->assertSame(['1', '1'], array_map('strval', $lines));
        $this->assertSame([9.0, 9.0], [$this->onHand($this->taxable), $this->onHand($this->exempt)]);
    }

    public function testTheOtherTillOnlySellsWhatNeedsNoReceipt(): void
    {
        $this->signInAs('Non-fiscal till', 'othertill');
        $this->add($this->taxable)->assertSee('Fiscal mug needs a ZIMRA fiscal receipt');
        $this->assertSame([], $_SESSION['sales_cart'] ?? []);
        $this->add($this->exempt);
        $sale = $this->pay(3);
        $this->assertSame(0, (int) db_connect()->table('sales_items')->where('sale_id', $sale)->get()->getRow()->fiscal);
        $this->assertSame([10.0, 9.0], [$this->onHand($this->taxable), $this->onHand($this->exempt)], 'It still comes out of stock');
    }

    public function testAFiscalItemSuspendedElsewhereCannotBeFinishedThere(): void
    {
        $this->signInAs('Fiscal till', 'first');
        $this->add($this->taxable);
        $cart   = $_SESSION['sales_cart'];
        $person = $this->signInAs('Non-fiscal till', 'second');
        $this->withSession(['person_id' => $person, 'menu_group' => 'home', 'sales_cart' => $cart]);
        $before = db_connect()->table('sales')->countAllResults();
        $this->keep($this->post('sales/addPayment', ['payment_type' => lang('Sales.cash'), 'amount_tendered' => '10']))->assertSee('needs a ZIMRA fiscal receipt');
        $this->keep($this->post('sales/complete'))->assertSee('needs a ZIMRA fiscal receipt');
        $this->assertSame($before, db_connect()->table('sales')->countAllResults());
    }

    public function testTheTwoReportsAddUpToTheWholeDay(): void
    {
        $day    = '2031-05-06';
        $first  = $this->insertSale($day, [[$this->taxable, 2, 10, 1], [$this->exempt, 1, 3, 0]]);
        $second = $this->insertSale($day, [[$this->exempt, 5, 3, 0]]);
        $third  = $this->insertSale($day, [[$this->taxable, 1, 10, 1]]);
        db_connect()->table('zimra_receipts')->insert(['sale_id' => $first, 'sale_total' => 20, 'status' => 'SUBMITTED', 'fiscal_day_no' => 1, 'receipt_counter' => 1, 'receipt_global_no' => 41, 'device_id' => 5, 'currency' => 'USD', 'receipt_type' => 'FiscalInvoice', 'created_at' => $day, 'updated_at' => $day]);

        $report = new Fiscal_sales();
        $all    = $report->getData($day, $day);
        $this->assertSame([3, 30.0, 20.0, 10.0, 18.0, 48.0], [$all['count'], $all['fiscal'], $all['receipted'], $all['missing'], $all['other'], $all['total']]);
        $this->assertSame(round((new End_of_day())->getData($day)['summary']['total'], 2), $all['total']);

        $fiscal = $report->getData($day, $day, Fiscal_sales::FISCAL);
        $other  = $report->getData($day, $day, Fiscal_sales::OTHER);
        $this->assertSame([$first, $third], array_map(static fn (object $sale): int => (int) $sale->sale_id, $fiscal['sales']));
        $this->assertSame([$first, $second], array_map(static fn (object $sale): int => (int) $sale->sale_id, $other['sales']));
        $this->assertSame($all['total'], $fiscal['fiscal'] + $other['other']);

        // The same sale as another branch would report it.
        db_connect()->table('branches')->insert(['code' => 'TR1', 'name' => 'Till branch', 'is_self' => 0, 'is_hq' => 0, 'status' => 'active']);
        $branch = (int) db_connect()->insertID();
        (new Mirror(db_connect()))->apply($branch, 'sale', 900, 0, (new Snapshot(db_connect()))->build('sale', $first));
        $all = $report->getData($day, $day);
        $this->assertSame([4, 50.0, 40.0, 21.0, 71.0, true], [$all['count'], $all['fiscal'], $all['receipted'], $all['other'], $all['total'], $all['branches']]);
    }

    public function testOnlyAdministratorsSeeTheReports(): void
    {
        $this->signIn(1);
        $this->get('reports/fiscal_sales?kind=all')->assertSee('All sales, fiscal and non-fiscal');
        $this->get('reports/fiscal_sales?kind=other&from=2031-05-06&to=2031-05-06')->assertSee('Non-fiscal sales');
        $this->get('reports')->assertSee('Fiscal sales (ZIMRA)');
        $this->signIn($this->insertEmployee(['username' => 'viewer'], ['home', 'reports', 'reports_sales']));
        $this->get('reports')->assertDontSee('Fiscal sales (ZIMRA)');
        $this->assertStringContainsString('no_access', $this->get('reports/fiscal_sales')->getRedirectUrl());
    }

    public function testARoleKeepsItsTillRuleWhenSaved(): void
    {
        $this->signIn(1);
        $role = (int) db_connect()->table('roles')->where('name', 'Cashier')->get()->getRow()->role_id;

        foreach (['exempt' => 'exempt', 'nonsense' => ''] as $sent => $kept) {
            $this->post("roles/save/{$role}", ['name' => 'Cashier', 'description' => '', 'till_rule' => $sent, 'grant_home' => 'home', 'grant_sales' => 'sales']);
            $this->assertSame($kept, db_connect()->table('roles')->where('role_id', $role)->get()->getRow()->till_rule);
        }
        $this->assertSame('', (new Fiscal_choice())->tillRule(1));
    }

    public function testAScannedCodeFindsTheItemWithOrWithoutItsZero(): void
    {
        db_connect()->table('items')->where('item_id', $this->taxable)->update(['item_number' => '0600000000017']);

        foreach (['0600000000017', '600000000017'] as $code) {
            $this->assertSame($this->taxable, (int) model(Item::class)->get_info_by_id_or_number($code, false)->item_id);
        }
        $this->signIn($this->insertEmployee(['username' => 'scan'], ['home', 'sales', 'sales_Store']));
        $this->get('sales')->assertDontSee('Test the barcode scanner');
    }

    private function signInAs(string $role, string $username): int
    {
        $person = $this->insertEmployee(['username' => $username], []);
        model(Role::class)->applyToEmployee((int) db_connect()->table('roles')->where('name', $role)->get()->getRow()->role_id, $person);
        $_SESSION = [];
        $this->signIn($person, 'home');

        return $person;
    }

    private function add(int $item): object
    {
        return $this->keep($this->post('sales/add', ['item' => (string) $item]));
    }

    private function pay(float $amount): int
    {
        $before = (int) (db_connect()->table('sales')->selectMax('sale_id', 'id')->get()->getRow()->id ?? 0);
        $this->keep($this->post('sales/addPayment', ['payment_type' => lang('Sales.cash'), 'amount_tendered' => (string) $amount]));
        $this->keep($this->post('sales/complete'));
        $sale = (int) db_connect()->table('sales')->selectMax('sale_id', 'id')->get()->getRow()->id;
        $this->assertGreaterThan($before, $sale, 'The sale was saved');

        return $sale;
    }

    /**
     * Carry the till on to the next request.
     */
    private function keep(object $response): object
    {
        $this->withSession($_SESSION);

        return $response;
    }

    /**
     * @param list<array{0: int, 1: float, 2: float, 3: int}> $lines item, quantity, price, fiscal
     */
    private function insertSale(string $day, array $lines): int
    {
        $db = db_connect();
        $db->table('sales')->insert(['sale_time' => $day . ' 10:00:00', 'employee_id' => 1, 'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS]);
        $sale = (int) $db->insertID();

        foreach ($lines as $i => [$item, $quantity, $price, $fiscal]) {
            $db->table('sales_items')->insert(['sale_id' => $sale, 'item_id' => $item, 'line' => $i + 1, 'quantity_purchased' => $quantity, 'item_cost_price' => 1, 'item_unit_price' => $price, 'item_location' => $this->store, 'fiscal' => $fiscal]);
        }

        return $sale;
    }

    private function onHand(int $item): float
    {
        return (float) model(Item_quantity::class)->get_item_quantity($item, $this->store)->quantity;
    }
}
