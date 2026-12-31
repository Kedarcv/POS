<?php

declare(strict_types=1);

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * Goods put on layby leave the stock, and come back when it is cancelled.
 *
 * @internal
 */
final class LaybyGoodsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $item;
    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
        helper('locale');
        $db = db_connect();
        $db->table('people')->insert(['first_name' => 'Layby', 'last_name' => 'Client', 'email' => '', 'phone_number' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->customer = (int) $db->insertID();
        $db->table('customers')->insert(['person_id' => $this->customer, 'taxable' => 1, 'consent' => 1, 'employee_id' => 1]);
        $db->table('items')->insert(['name' => 'Lenovo Laptop', 'category' => 'X', 'item_number' => 'LAY1', 'description' => '', 'cost_price' => 100, 'unit_price' => 150, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $this->item = (int) $db->insertID();
        $db->table('item_quantities')->insert(['item_id' => $this->item, 'location_id' => 1, 'quantity' => 5]);
        $this->signIn(1);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheGoodsLeaveStockAndTheMoneyIsCountedOnce(): void
    {
        $this->get('laybys/new')->assertSee('Goods on this layby');
        $found = json_decode((string) $this->get('laybys/items?term=laptop lenovo')->getJSON(), true);
        $this->assertSame([$this->item], array_column($found, 'value'));
        $this->assertSame(5, $found[0]['stock'][1]);

        $layby = $this->create(['deposit_amount' => '50', 'installment_count' => '2']);
        $this->assertSame('300.00', $layby->total_amount);
        $this->assertSame('250.00', $layby->balance);
        $this->assertSame(3.0, $this->left());
        $this->assertSame('-2.000', db_connect()->table('inventory')->select('trans_inventory')->where('trans_items', $this->item)->get()->getRow()->trans_inventory);

        $paid = array_column(db_connect()->table('sales_payments')->where('sale_id', $layby->sale_id)->get()->getResultArray(), 'payment_amount', 'payment_type');
        $this->assertSame(['Cash' => '50.00', lang('Sales.layby') => '250.00'], $paid);
        $this->get('laybys/view/' . $layby->id)->assertSee('Lenovo Laptop');
        $this->get('laybys/history/' . $this->customer)->assertSee('2 x Lenovo Laptop');
    }

    public function testCancellingPutsTheGoodsBackOnce(): void
    {
        $layby = $this->create();
        $this->post('laybys/cancel/' . $layby->id);
        $this->post('laybys/cancel/' . $layby->id);
        $this->assertSame(5.0, $this->left());
        $this->assertSame('cancelled', $this->latest()->status);
        $this->assertSame(CANCELED, (int) db_connect()->table('sales')->where('sale_id', $layby->sale_id)->get()->getRow()->sale_status);
    }

    public function testOnlySomeoneWhoMayDeleteSalesCancelsGoods(): void
    {
        $layby = $this->create();
        $this->signIn($this->insertEmployee([], ['home', 'laybys', 'sales', 'sales_Store']));
        $this->post('laybys/cancel/' . $layby->id)->assertSessionHas('error');
        $this->assertSame(3.0, $this->left());
        $this->assertSame('active', $this->latest()->status);

        // Nor does the price come from the page for someone who may not change prices.
        $this->assertSame('300.00', $this->create(['items' => [['item_id' => (string) $this->item, 'quantity' => '2', 'price' => '1']]])->total_amount);
    }

    public function testNothingChangesWhenTheLaybyIsRefused(): void
    {
        $before = db_connect()->table('sales')->countAllResults();

        foreach ([['items' => []], ['deposit_amount' => '301'], ['installment_count' => '0'], ['customer_id' => '0'], ['location_id' => '99'], ['deposit_amount' => '5', 'deposit_method' => 'ecocash'], ['items' => [['item_id' => (string) $this->item, 'quantity' => '-1', 'price' => '5']]]] as $wrong) {
            $this->post('laybys/save', $wrong + $this->input())->assertSessionHas('error');
        }
        $this->assertSame($before, db_connect()->table('sales')->countAllResults());
        $this->assertSame(5.0, $this->left());
    }

    public function testAnOpenSaleAtTheTillIsLeftAlone(): void
    {
        $cart = [1 => ['item_id' => 7, 'line' => 1]];
        $this->withSession(['person_id' => 1, 'menu_group' => 'office', 'sales_cart' => $cart, 'sales_customer' => 44, 'sales_mode' => 'sale_invoice']);
        $this->post('laybys/save', $this->input())->assertSessionMissing('error');
        $this->assertSame($cart, session('sales_cart'));
        $this->assertSame(44, session('sales_customer'));
        $this->assertSame('sale_invoice', session('sales_mode'));
        $this->assertNull(session('sales_payments'));
    }

    public function testEditingCannotChangeWhatTheGoodsCost(): void
    {
        $layby = $this->create();
        $this->post('laybys/save', ['id' => (string) $layby->id, 'total_amount' => '1', 'installment_count' => '3'] + $this->input());
        $this->assertSame('300.00', $this->latest()->total_amount);
        $this->assertSame('3', (string) $this->latest()->installment_count);
    }

    private function create(array $change = []): object
    {
        $this->post('laybys/save', $change + $this->input())->assertSessionMissing('error');

        return $this->latest();
    }

    private function input(): array
    {
        return ['customer_id' => (string) $this->customer, 'employee_id' => '', 'deposit_amount' => '0', 'deposit_method' => 'cash', 'deposit_reference' => '', 'interest_rate' => '0', 'installment_count' => '1', 'frequency' => 'monthly',
            'start_date'      => date('Y-m-d'), 'document_signed' => '0', 'notes' => '', 'location_id' => '1', 'items' => [['item_id' => (string) $this->item, 'quantity' => '2', 'price' => '150']]];
    }

    private function latest(): object
    {
        return db_connect()->table('layby_plans')->where('customer_id', $this->customer)->orderBy('id', 'DESC')->get()->getRow();
    }

    private function left(): float
    {
        return (float) db_connect()->table('item_quantities')->where(['item_id' => $this->item, 'location_id' => 1])->get()->getRow()->quantity;
    }
}
