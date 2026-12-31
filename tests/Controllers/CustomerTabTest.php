<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Customer_tab;
use App\Libraries\Layby_lib;
use App\Models\Laybypayment;
use App\Models\Reports\End_of_day;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use DomainException;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * Regular customers take goods now and pay later, on one running balance.
 *
 * @internal
 */
final class CustomerTabTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $cashier;
    private int $customer;
    private Customer_tab $tab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
        helper('locale');
        $this->cashier  = $this->insertEmployee(['username' => 'till'], ['home', 'sales', 'sales_Store']);
        $this->customer = $this->customer('Regular');
        $this->tab      = new Customer_tab();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testEverySaleGrowsOneTabAndPaymentsGoToTheOldest(): void
    {
        $first  = $this->sale(30);
        $second = $this->sale(20);
        $this->tab->syncSale($first);
        $this->tab->syncSale($second);
        $this->tab->syncSale($second);

        $accounts = $this->tab->accounts($this->customer);
        $this->assertCount(1, $accounts);
        $this->assertEqualsWithDelta(50.0, $accounts[0]['balance'], 0.001);

        $payment = $this->tab->pay($this->customer, $accounts[0]['id'], 35, 'cash', '', $this->cashier);
        $this->assertEqualsWithDelta(15.0, $this->owed(), 0.001);
        $lines = db_connect()->table('layby_installments')->where('layby_id', $accounts[0]['id'])->orderBy('installment_number')->get()->getResult();
        $this->assertSame(['paid', 'partial'], array_column($lines, 'status'));
        $this->assertSame('5.00', $lines[1]->amount_paid);
        $this->assertStringContainsString('Payment on tab', $this->tab->voucher($payment)['details']);

        // Paid up, and then used again.
        $this->tab->pay($this->customer, $accounts[0]['id'], 15, 'cash', '', $this->cashier);
        $this->assertSame([], $this->tab->accounts($this->customer));
        $this->tab->syncSale($this->sale(12));
        $this->assertEqualsWithDelta(12.0, $this->owed(), 0.001);
        $this->assertSame(1, db_connect()->table('layby_plans')->where('customer_id', $this->customer)->countAllResults());
    }

    public function testDeletedAndReturnedGoodsComeOffTheTab(): void
    {
        $first = $this->sale(30);
        $this->tab->syncSale($first);
        $this->tab->syncSale($this->sale(20));
        $this->tab->syncSale($this->sale(-5));
        $this->assertEqualsWithDelta(45.0, $this->owed(), 0.001);

        $this->tab->pay($this->customer, $this->tab->accounts($this->customer)[0]['id'], 25, 'cash', '', $this->cashier);
        model(Sale::class)->delete($first, false, false, $this->cashier);
        // 20 - 5 taken, 25 paid: the shop owes them 10, and the next sale uses it.
        $this->assertEqualsWithDelta(-10.0, $this->owed(), 0.001);
        $this->tab->syncSale($this->sale(18));
        $this->assertEqualsWithDelta(8.0, $this->owed(), 0.001);
    }

    public function testChangingTheSaleMovesTheTab(): void
    {
        $sale = $this->sale(30);
        $this->tab->syncSale($sale);
        $other = $this->customer('Other');
        db_connect()->table('sales')->where('sale_id', $sale)->update(['customer_id' => $other]);
        $this->tab->syncSale($sale);
        $this->assertSame(0.0, $this->owed());
        $this->assertEqualsWithDelta(30.0, $this->tab->accounts($other)[0]['balance'], 0.001);
        db_connect()->table('sales_payments')->where('sale_id', $sale)->update(['payment_type' => lang('Sales.cash')]);
        $this->tab->syncSale($sale);
        $this->assertSame([], $this->tab->accounts($other));
    }

    public function testATabIsNotEditedLikeALayby(): void
    {
        $this->tab->syncSale($this->sale(30));
        $this->expectException(DomainException::class);
        (new Layby_lib())->savePlan(['customer_id' => $this->customer, 'total_amount' => 1, 'installment_count' => 1], $this->tab->accounts($this->customer)[0]['id']);
    }

    public function testTheTillTakesMoneyForTabsAndLaybys(): void
    {
        $this->tab->syncSale($this->sale(30));
        $layby = (new Layby_lib())->savePlan(['customer_id' => $this->customer, 'total_amount' => 60, 'deposit_amount' => 10, 'installment_count' => 2, 'start_date' => date('Y-m-d')]);
        $tab   = $this->tab->accounts($this->customer)[0]['id'];
        $pay   = function (int $account, string $amount, string $method = 'cash', string $reference = ''): void {
            $this->signIn($this->cashier);
            $this->post('sales/payAccount', ['customer_id' => $this->customer, 'account_id' => $account, 'amount' => $amount, 'method' => $method, 'reference' => $reference])->assertRedirect();
        };
        $pay($tab, '10');
        $pay($layby, '25');
        $pay($tab, '99');
        $pay($tab, '5', 'ecocash');
        $pay($tab, '5', 'ecocash', 'MP123456');
        $pay($tab, '5', 'ecocash', 'MP123456');
        $pay($tab, '-5');

        $owed = array_column($this->tab->accounts($this->customer), 'balance', 'id');
        $this->assertEqualsWithDelta(15.0, $owed[$tab], 0.001);
        $this->assertEqualsWithDelta(25.0, $owed[$layby], 0.001);
        $received = model(Laybypayment::class)->received(date('Y-m-d') . ' 00:00:00', date('Y-m-d') . ' 23:59:59', $this->cashier);
        $this->assertEqualsWithDelta(35.0, $received['cash']['amount'], 0.001);
        $this->assertEqualsWithDelta(5.0, $received['ecocash']['amount'], 0.001);

        $day = (new End_of_day())->getData(date('Y-m-d'), $this->cashier);
        $this->assertEqualsWithDelta(30.0, $day['summary']['owed'], 0.001);
        $this->assertEqualsWithDelta(35.0, $day['accounts']['cash']['amount'], 0.001);

        $this->signIn($this->cashier);
        $this->get('sales/accountVoucher/' . db_connect()->table('layby_payments')->selectMax('id')->get()->getRow()->id)->assertStatus(200);
        $this->signIn($this->insertEmployee(['username' => 'office', 'email' => 'o@test.com'], ['home', 'laybys', 'reports', 'reports_sales']));
        $this->get('laybys/history/' . $this->customer)->assertSee('TAB-');
        $this->signIn((int) db_connect()->table('employees')->where('username', 'office')->get()->getRow()->person_id);
        $this->get('laybys/view/' . $tab)->assertSee('What is on the tab');
    }

    private function owed(): float
    {
        return (float) ($this->tab->accounts($this->customer)[0]['balance'] ?? 0);
    }

    private function customer(string $name): int
    {
        $db = db_connect();
        $db->table('people')->insert(['first_name' => $name, 'last_name' => 'Client', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $id = (int) $db->insertID();
        $db->table('customers')->insert(['person_id' => $id, 'taxable' => 1, 'employee_id' => $this->cashier]);

        return $id;
    }

    private function sale(float $onTab): int
    {
        $db = db_connect();
        $db->table('sales')->insert(['sale_time' => date('Y-m-d H:i:s'), 'customer_id' => $this->customer, 'employee_id' => $this->cashier, 'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS]);
        $id = (int) $db->insertID();
        $db->table('sales_payments')->insert(['sale_id' => $id, 'payment_type' => lang('Sales.tab'), 'payment_amount' => $onTab, 'employee_id' => $this->cashier]);

        return $id;
    }
}
