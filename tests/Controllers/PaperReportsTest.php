<?php

declare(strict_types=1);

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * @internal
 */
final class PaperReportsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    private const FROM = '2031-04-01';
    private const TO   = '2031-04-30';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $sale;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        // MySQL keeps these for the whole connection, so the last test's would be read again.
        $this->dropTemporaryTables();
        $this->records();
        $this->signIn(1, 'office');
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        $this->dropTemporaryTables();
        parent::tearDown();
    }

    public static function reports(): iterable
    {
        $period = self::FROM . '/' . self::TO;

        foreach (['sales', 'items', 'categories', 'employees', 'customers', 'suppliers', 'taxes'] as $name) {
            yield $name => ["reports/summary_{$name}/{$period}/complete/all/0", "reports/graphical_summary_{$name}/{$period}/complete/all/0"];
        }

        yield 'payments' => ["reports/summary_payments/{$period}/0/all/0", "reports/graphical_summary_payments/{$period}/complete/all"];
        yield 'expenses' => ["reports/summary_expenses_categories/{$period}/0/all/0", "reports/graphical_summary_expenses_categories/{$period}/0/all/0"];
        yield 'discounts' => ["reports/summary_discounts/{$period}/complete/all/0", null];
        yield 'every sale' => ["reports/detailed_sales/{$period}/complete/all/0", null];
        yield 'receivings' => ["reports/detailed_receivings/{$period}/all/all/0", null];
        yield 'one employee' => ["reports/specific_employees/{$period}/1/complete", null];
        yield 'one discount' => ["reports/specific_discounts/{$period}/0/complete/0", null];
        yield 'one supplier' => ["reports/specific_suppliers/{$period}/1/complete", null];
        yield 'low stock' => ['reports/inventory_low', null];
        yield 'stock value' => ['reports/inventory_summary/all/all', null];
        yield 'stock count' => ['reports/stock_take_sheet', null];
        yield 'end of day' => ['reports/end_of_day?date=2031-04-05', null];
        yield 'print workers' => ['printjobs/performance', null];
    }

    #[DataProvider('reports')]
    public function testEveryReportIsLaidOutForPaper(string $url, ?string $chart): void
    {
        $page = $this->page($url);

        foreach (['class="paper"', 'class="paper-head"', 'window.print()', 'counter(pages)', 'class="lines'] as $part) {
            if ($part === 'class="lines' && str_starts_with($url, 'printjobs')) {
                continue; // no jobs, no table
            }
            $this->assertStringContainsString($part, $page);
        }
        $this->assertStringNotContainsString('bootstrapTable(', $page);

        if ($chart !== null) {
            $this->assertStringContainsString($chart, $page);
            $this->assertStringContainsString('ct-chart', $this->page($chart));
        }
    }

    public function testAnItemSoldTwiceOnOneSaleIsPrintedTwice(): void
    {
        $page = $this->page('reports/detailed_sales/' . self::FROM . '/' . self::TO . '/complete/all/0');

        $this->assertSame(2, substr_count($page, '&lt;b&gt;A4&lt;/b&gt; copies'));
        $this->assertStringNotContainsString('<b>A4</b>', $page);
        $this->assertStringContainsString('POS ' . $this->sale . ' ', $page);
        $this->assertMatchesRegularExpression('/>\s*2\.50\s*</', $page);
        $this->assertStringContainsString('7.00', $page);
        $this->assertStringContainsString("sales/edit/{$this->sale}", $page);
    }

    public function testAnItemReceivedTwiceIsPrintedTwice(): void
    {
        $page = $this->page('reports/detailed_receivings/' . self::FROM . '/' . self::TO . '/all/all/0');

        $this->assertSame(2, substr_count($page, '&lt;b&gt;A4&lt;/b&gt; copies'));
    }

    public function testFiltersAreNamedOnThePaper(): void
    {
        $page = $this->page('reports/summary_sales/2031-04-05/2031-04-05/returns/all/0');

        $this->assertStringContainsString('For ' . to_date(strtotime('2031-04-05')) . '<br>' . lang('Reports.returns'), $page);
        $this->assertStringContainsString(lang('Reports.nothing_found'), $page);
    }

    public function testTheTableToSearchAndExportIsStillThere(): void
    {
        foreach (['summary_sales', 'detailed_sales'] as $report) {
            $url = "reports/{$report}/" . self::FROM . '/' . self::TO . '/complete/all/0';
            $this->assertStringContainsString("{$url}?view=table", $this->page($url));
            $table = $this->page($url . '?view=table');
            $this->assertStringContainsString('showExport', $table);
            $this->assertStringContainsString($url . '"', $table);
        }
    }

    public function testTimesInThePeriodSurviveTheLinks(): void
    {
        config(OSPOS::class)->settings['date_or_time_format'] = '1';
        $period = rawurlencode('2031-04-01 00:00:00') . '/' . rawurlencode('2031-04-30 23:59:59');
        $page   = $this->page("reports/summary_sales/{$period}/complete/all/0");
        config(OSPOS::class)->settings['date_or_time_format'] = '';

        $this->assertStringContainsString('graphical_summary_sales/2031-04-01%2000:00:00/2031-04-30%2023:59:59/complete/all/0', $page);
        $this->assertStringContainsString('7.00', $page);
    }

    public function testStockCountCanHideTheQuantities(): void
    {
        $sheet = $this->page('reports/stock_take_sheet?category=Paper');
        $this->assertStringContainsString('&lt;b&gt;A4&lt;/b&gt; copies', $sheet);
        $this->assertStringContainsString('4,321', $sheet);
        $this->assertStringNotContainsString('4,321', $this->page('reports/stock_take_sheet?category=Paper&hide_quantities=1'));
    }

    private function page(string $url): string
    {
        // Each visit has its own connection in real life; here they share one.
        $this->dropTemporaryTables();
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $parameters);
        $response = $this->get($path, $parameters);
        $response->assertStatus(200);

        return (string) $response->getBody();
    }

    private function records(): void
    {
        $db = db_connect();
        $db->table('items')->insert([
            'name' => '<b>A4</b> copies', 'item_number' => 'PAPER-1', 'category' => 'Paper', 'description' => '',
            'cost_price' => 1, 'unit_price' => 2.5, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0,
        ]);
        $item = (int) $db->insertID();
        $db->table('item_quantities')->insert(['item_id' => $item, 'location_id' => 1, 'quantity' => 4321]);

        $db->table('sales')->insert(['sale_time' => '2031-04-05 10:00:00', 'employee_id' => 1, 'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS]);
        $this->sale = (int) $db->insertID();

        foreach ([[1, 2, 2.5], [2, 1, 2]] as [$line, $quantity, $price]) {
            $db->table('sales_items')->insert([
                'sale_id' => $this->sale, 'item_id' => $item, 'line' => $line, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => $quantity,
                'item_cost_price' => 1, 'item_unit_price' => $price, 'discount' => 0, 'discount_type' => PERCENT, 'item_location' => 1, 'print_option' => 0,
            ]);
        }
        $db->table('sales_payments')->insert(['sale_id' => $this->sale, 'payment_type' => 'Cash', 'payment_amount' => 7, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 1, 'reference_code' => '']);

        $db->table('receivings')->insert(['receiving_time' => '2031-04-06 10:00:00', 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $receiving = (int) $db->insertID();

        foreach ([1, 2] as $line) {
            $db->table('receivings_items')->insert([
                'receiving_id' => $receiving, 'item_id' => $item, 'line' => $line, 'description' => '', 'serialnumber' => '', 'quantity_purchased' => $line,
                'item_cost_price' => 1, 'item_unit_price' => 1, 'discount' => 0, 'discount_type' => PERCENT, 'item_location' => 1, 'receiving_quantity' => 1,
            ]);
        }
    }

    private function dropTemporaryTables(): void
    {
        $db = db_connect();

        foreach (['sales_items_temp', 'sales_items_taxes_temp', 'sales_payments_temp', 'receivings_items_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
    }
}
