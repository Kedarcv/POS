<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\BeamlinkSync;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * Items the system thinks are finished can still be sold, with a warning.
 * Nothing here loads the stock classes first: a cashier's request does not either.
 *
 * @internal
 */
final class SellWithoutStockTest extends CIUnitTestCase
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
        helper(['locale', 'tax']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheTillWarnsAndSaysWhereTheRestIs(): void
    {
        $db     = db_connect();
        $places = array_column($db->table('stock_locations')->where('deleted', 0)->get()->getResultArray(), 'location_id', 'location_name');
        $db->table('items')->insert(['name' => 'Last mug', 'category' => 'Mugs', 'description' => '', 'item_number' => '6000000000099', 'cost_price' => 4, 'unit_price' => 10, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $item = (int) $db->insertID();
        $db->table('item_quantities')->insert(['item_id' => $item, 'location_id' => $places['Store'], 'quantity' => 0]);
        $db->table('item_quantities')->insert(['item_id' => $item, 'location_id' => $places['Warehouse'], 'quantity' => 7]);

        $this->signIn(1);
        $added = $this->post('sales/add', ['item' => (string) $item]);
        $added->assertStatus(200);
        $added->assertSee('Last mug');
        $added->assertSee('Warehouse: 7');

        $this->withSession($_SESSION);
        $changed = $this->post('sales/editItem/1', ['price' => '10', 'quantity' => '3', 'discount' => '0', 'discount_type' => '0', 'location' => (string) $places['Store']]);
        $changed->assertStatus(200);
        $changed->assertSee('Warehouse: 7');
    }

    /**
     * Some older libraries live in "app\Libraries", so classes in "App\Libraries" must be imported by name.
     */
    public function testOlderLibrariesImportTheNewerOnes(): void
    {
        foreach (glob(APPPATH . 'Libraries/*.php') as $file) {
            $code = (string) file_get_contents($file);
            if (! str_contains($code, "\nnamespace app\\Libraries;")) {
                continue;
            }
            preg_match_all('/(?<![\\\\\w$>:])([A-Z]\w+)::|\bnew ([A-Z]\w+)/', $code, $found);

            foreach (array_unique(array_filter([...$found[1], ...$found[2]])) as $class) {
                $other = APPPATH . "Libraries/{$class}.php";
                if (is_file($other) && str_contains((string) file_get_contents($other), "\nnamespace App\\Libraries;")) {
                    $this->assertStringContainsString("use App\\Libraries\\{$class};", $code, basename($file));
                }
            }
        }
    }

    public function testTheErpButtonIsOnlyThereWhenAnErpIsConnected(): void
    {
        $this->assertFalse(BeamlinkSync::isConfigured());
        $this->signIn(1);
        $this->get('printjobs')->assertDontSee('Sync from ERP');
        $this->signIn(1);
        $this->get('printjobs/sync')->assertRedirect();
        $this->assertStringContainsString('appear here by themselves', (string) session()->getFlashdata('message'));
    }
}
