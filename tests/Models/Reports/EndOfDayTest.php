<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\End_of_day;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../../Controllers/SignsInTrait.php';

/**
 * @internal
 */
final class EndOfDayTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    private const DAY = '2031-03-05';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $item;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();

        db_connect()->table('items')->insert([
            'name' => 'Ethernet <b>cable</b>', 'item_number' => 'EOD-CAT6', 'category' => 'Test', 'description' => '',
            'cost_price' => 1, 'unit_price' => 10, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0,
        ]);
        $this->item = (int) db_connect()->insertID();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheDayAddsUp(): void
    {
        // $30 of goods, $2 off each, paid with $40 cash and $16 change.
        $this->sale('10:16:00', [[3, 10, 2, FIXED]], [['Cash', 40, 16]]);
        // Two kinds of money on one sale.
        $this->sale('11:00:00', [[1, 25, 0, PERCENT], [10, 0.45, 0, PERCENT]], [[lang('Sales.ecocash'), 20, 0], ['Cash', 9.5, 0]]);
        // On credit, 10% off.
        $this->sale('12:00:00', [[1, 100, 10, PERCENT]], [[lang('Sales.due'), 90, 0]]);
        $this->sale('13:00:00', [[-1, 8, 0, PERCENT]], [['Cash', -8, 0]], SALE_TYPE_RETURN);

        $report  = (new End_of_day())->getData(self::DAY);
        $summary = $report['summary'];

        $this->assertCount(4, $report['sales']);
        $this->assertEqualsWithDelta([24.0, 29.5, 90.0, -8.0], array_column($report['sales'], 'total'), 0.001);
        $this->assertEqualsWithDelta(159.5, $summary['sales'], 0.001);
        $this->assertEqualsWithDelta(-8.0, $summary['returns'], 0.001);
        $this->assertEqualsWithDelta(-16.0, $summary['discounts'], 0.001);
        $this->assertEqualsWithDelta(135.5, $summary['total'], 0.001);
        $this->assertEqualsWithDelta($summary['total'], $summary['sales'] + $summary['returns'] + $summary['discounts'] + $summary['tax_added'], 0.001);
        $this->assertEqualsWithDelta(45.5, $summary['paid'], 0.001);
        $this->assertEqualsWithDelta(90.0, $summary['owed'], 0.001);
        $this->assertSame(3, $summary['invoices']);
        $this->assertEqualsWithDelta(15.0, $summary['items'], 0.001);
        $this->assertEqualsWithDelta(143.5 / 3, $summary['average_invoice'], 0.001);
        $this->assertSame(3, $report['payments']['Cash']['count']);
        $this->assertEqualsWithDelta(25.5, $report['payments']['Cash']['amount'], 0.001);
    }

    public function testTaxOnTopIsAddedAndTaxInsideThePriceIsNot(): void
    {
        $added    = $this->sale('09:00:00', [[1, 100, 0, PERCENT]], [['Cash', 115, 0]]);
        $included = $this->sale('09:30:00', [[1, 100, 0, PERCENT]], [['Cash', 100, 0]]);
        $this->tax($added, 1, 15);
        $this->tax($included, 0, 13.04);

        $report = (new End_of_day())->getData(self::DAY);
        $this->assertEqualsWithDelta([115.0, 100.0], array_column($report['sales'], 'total'), 0.001);
        $this->assertEqualsWithDelta(15.0, $report['summary']['tax_added'], 0.001);
        $this->assertEqualsWithDelta(13.04, $report['summary']['tax_included'], 0.001);
        $this->assertEqualsWithDelta($report['summary']['total'], $report['summary']['paid'], 0.001);
    }

    public function testOnlyThatDaysCompletedSalesOfThatCashier(): void
    {
        $other = $this->insertEmployee();
        $this->sale('00:00:00', [[1, 1, 0, PERCENT]], [['Cash', 1, 0]]);
        $this->sale('23:59:59', [[1, 2, 0, PERCENT]], [['Cash', 2, 0]], SALE_TYPE_POS, COMPLETED, $other);
        $this->sale('12:00:00', [[1, 4, 0, PERCENT]], [], SALE_TYPE_QUOTE, SUSPENDED);
        $this->sale('12:00:00', [[1, 8, 0, PERCENT]], [], SALE_TYPE_POS, CANCELED);
        $this->sale('00:00:00', [[1, 16, 0, PERCENT]], [['Cash', 16, 0]], SALE_TYPE_POS, COMPLETED, 1, '2031-03-06');

        $this->assertEqualsWithDelta(3.0, (new End_of_day())->getData(self::DAY)['summary']['total'], 0.001);
        $this->assertEqualsWithDelta(2.0, (new End_of_day())->getData(self::DAY, $other)['summary']['total'], 0.001);
    }

    public function testThePageShowsTheSaleSafelyAndNeedsPermission(): void
    {
        $id = $this->sale('10:16:00', [[2, 1150, 0, PERCENT]], [['Cash', 2300, 0]]);

        $this->sale('13:00:00', [[-1, 8, 0, PERCENT]], [['Cash', -8, 0]], SALE_TYPE_RETURN);

        $this->signIn($this->insertEmployee(['username' => 'eod1'], ['home', 'reports', 'reports_items']));
        $this->assertStringContainsString('no_access/reports/reports_sales', $this->get('/reports/end_of_day')->getRedirectUrl());

        $this->signIn(1);
        $body = $this->get('/reports/end_of_day?date=' . self::DAY)->getBody();
        $this->assertStringContainsString("{$id} ", $body);
        $this->assertStringContainsString('EOD-CAT6', $body);
        $this->assertStringContainsString('2,300.00', $body);
        $this->assertStringContainsString('-8.00', $body);
        $this->assertStringNotContainsString('-0.00', $body);
        $this->assertStringNotContainsString('<b>cable</b>', $body);
        $this->assertStringContainsString(lang('Reports.eod_none'), $this->get('/reports/end_of_day?date=2031-02-31')->getBody());
    }

    /**
     * @param list<array{0: float, 1: float, 2: float, 3: int}>     $lines    quantity, price, discount, discount type
     * @param list<array{0: string, 1: float, 2: float}>            $payments type, amount, change given
     */
    private function sale(string $time, array $lines, array $payments, int $type = SALE_TYPE_POS, int $status = COMPLETED, int $employee = 1, string $day = self::DAY): int
    {
        $db = db_connect();
        $db->table('sales')->insert(['sale_time' => "{$day} {$time}", 'employee_id' => $employee, 'comment' => '', 'sale_type' => $type, 'sale_status' => $status]);
        $id = (int) $db->insertID();

        foreach ($lines as $i => [$quantity, $price, $discount, $discountType]) {
            $db->table('sales_items')->insert([
                'sale_id' => $id, 'item_id' => $this->item, 'line' => $i + 1, 'quantity_purchased' => $quantity, 'item_cost_price' => 1,
                'item_unit_price' => $price, 'discount' => $discount, 'discount_type' => $discountType, 'item_location' => 1,
            ]);
        }

        foreach ($payments as [$kind, $amount, $change]) {
            $db->table('sales_payments')->insert(['sale_id' => $id, 'payment_type' => $kind, 'payment_amount' => $amount, 'cash_refund' => $change, 'employee_id' => $employee]);
        }

        return $id;
    }

    private function tax(int $sale, int $type, float $amount): void
    {
        db_connect()->table('sales_items_taxes')->insert(['sale_id' => $sale, 'item_id' => $this->item, 'line' => 1, 'name' => 'VAT', 'percent' => 15, 'tax_type' => $type, 'item_tax_amount' => $amount]);
    }
}
