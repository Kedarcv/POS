<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Stock_counter;
use App\Models\Item_quantity;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * Counting, adding and moving stock with a scanner.
 *
 * @internal
 */
final class StockCounterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private Stock_counter $counter;
    private int $store;
    private int $warehouse;
    private int $pen;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $this->counter   = new Stock_counter();
        $places          = array_column(db_connect()->table('stock_locations')->where('deleted', 0)->get()->getResultArray(), 'location_id', 'location_name');
        $this->store     = (int) $places['Store'];
        $this->warehouse = (int) $places['Warehouse'];
        $this->pen       = $this->counter->createItem(['name' => 'Counter pen', 'category' => 'Pens', 'item_number' => '0012345678905', 'cost_price' => 2, 'unit_price' => 5]);
        $this->put($this->pen, $this->store, 10);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheWarehouseIsReadyButTillsCannotSellFromIt(): void
    {
        $permissions = array_column(db_connect()->table('permissions')->where('location_id IS NOT NULL')->get()->getResultArray(), 'permission_id');
        sort($permissions);
        $this->assertSame(['items_Store', 'items_Warehouse', 'receivings_Store', 'receivings_Warehouse', 'sales_Store'], $permissions);
        $granted = array_column(db_connect()->table('grants')->where('person_id', 1)->like('permission_id', '_Warehouse', 'before')->get()->getResultArray(), 'permission_id');
        $this->assertCount(2, $granted);
    }

    public function testACountCorrectsStockButKeepsLaterSales(): void
    {
        $id = $this->counter->start('count', $this->store, null, '', 1);

        foreach (range(1, 8) as $ignored) {
            $line = $this->counter->scan($id, $this->pen, 1, 1);
        }
        $this->assertSame([8.0, 10.0], [(float) $line->quantity, (float) $line->expected]);
        $this->assertSame(10.0, $this->onHand($this->store), 'Nothing changes before it is finished');

        model(Item_quantity::class)->change_quantity($this->pen, $this->store, -3); // Sold after the count.
        $this->assertSame(['items' => 1, 'change' => -4.0], $this->counter->finish($id, false, 1));
        $this->assertSame(5.0, $this->onHand($this->store));
        $this->assertSame(1, db_connect()->table('inventory')->where(['trans_items' => $this->pen, 'trans_comment' => "Stock count {$id}", 'trans_inventory' => -2])->countAllResults());

        $this->assertRefused(fn () => $this->counter->finish($id, false, 1));
        $this->assertRefused(fn () => $this->counter->scan($id, $this->pen, 1, 1));
    }

    public function testAFullCountEmptiesWhatWasNotFoundOnlyInThatPlace(): void
    {
        $lost = $this->counter->createItem(['name' => 'Lost thing', 'category' => 'Pens', 'unit_price' => 1]);
        $this->put($lost, $this->store, 4);
        $this->put($lost, $this->warehouse, 6);
        $id = $this->counter->start('count', $this->store, null, '', 1);
        $this->counter->setQuantity($id, $this->pen, 10, 1);
        $this->assertContains($lost, array_map('intval', array_column($this->counter->notScanned($this->counter->find($id)), 'item_id')));
        $this->counter->finish($id, true, 1);
        $this->assertSame([0.0, 6.0, 10.0], [$this->onHand($this->store, $lost), $this->onHand($this->warehouse, $lost), $this->onHand($this->store)]);
    }

    public function testMovingKeepsTheTotalAndCannotTakeWhatIsNotThere(): void
    {
        $id = $this->counter->start('move', $this->store, $this->warehouse, '', 1);
        $this->counter->setQuantity($id, $this->pen, 11, 1);
        $this->assertRefused(fn () => $this->counter->finish($id, false, 1));
        $this->assertSame([10.0, 0.0], [$this->onHand($this->store), $this->onHand($this->warehouse)]);

        $this->counter->setQuantity($id, $this->pen, 7, 1);
        $this->counter->finish($id, false, 1);
        $this->assertSame(['Store' => 3.0, 'Warehouse' => 7.0], Stock_counter::perPlace($this->pen));
        $this->assertRefused(fn () => $this->counter->start('move', $this->store, $this->store, '', 1));
    }

    public function testScannersThatDropTheLeadingZeroStillFindTheItem(): void
    {
        foreach (['0012345678905', '012345678905'] as $code) {
            $found = $this->counter->lookUp($code, $this->store);
            $this->assertTrue($found['exact'], $code);
            $this->assertSame($this->pen, (int) $found['items'][0]->item_id);
        }
        $found = $this->counter->lookUp('pen counter', $this->store);
        $this->assertFalse($found['exact']);
        $this->assertContains($this->pen, array_map('intval', array_column($found['items'], 'item_id')));
        // An item's own number must never pass for a barcode.
        $this->assertFalse($this->counter->lookUp((string) $this->pen, $this->store)['exact']);
    }

    public function testNewItemsNeedTheirDetailsAndAnUnusedBarcode(): void
    {
        $good = ['name' => 'Fresh', 'category' => 'Pens', 'unit_price' => 3, 'item_number' => '6001234'];

        foreach ([['name' => ''], ['category' => ' '], ['unit_price' => ''], ['cost_price' => -1], ['item_number' => '0012345678905']] as $bad) {
            $this->assertRefused(fn () => $this->counter->createItem($bad + $good));
        }
    }

    public function testThePagesWorkFromScanToStock(): void
    {
        $person = $this->insertEmployee(['username' => 'counter'], ['home', 'items', 'items_Store', 'items_Warehouse']);
        $this->signIn($person);
        $this->get('stock_counts')->assertSee('Start scanning');
        $this->post('stock_counts/start', ['mode' => 'add', 'location_id' => $this->warehouse])->assertRedirect();
        $id = (int) $this->counter->recent(1)[0]->id;
        $this->get("stock_counts/list/{$id}")->assertSee('Scan a barcode');
        $this->assertTrue($this->answer($this->get("stock_counts/find/{$id}?text=0012345678905"))['exact']);
        $this->assertTrue($this->answer($this->post("stock_counts/scan/{$id}", ['item_id' => $this->pen]))['success']);
        $new = $this->answer($this->post("stock_counts/item/{$id}", ['name' => 'Scanned new', 'category' => 'Pens', 'item_number' => '777888', 'unit_price' => '4.50', 'cost_price' => '2', 'quantity' => '25', 'supplier_id' => '', 'reorder_level' => '', 'description' => '']));
        $this->assertTrue($new['success'], $new['message'] ?? '');
        $this->post("stock_counts/finish/{$id}")->assertRedirect();
        $this->assertSame([1.0, 25.0], [$this->onHand($this->warehouse), $this->onHand($this->warehouse, (int) $new['line']['item_id'])]);
        $this->get("stock_counts/list/{$id}")->assertSee('Scanned new');
    }

    public function testOnlyPlacesAPersonMayUse(): void
    {
        $this->signIn($this->insertEmployee(['username' => 'storeonly'], ['home', 'items', 'items_Store']));
        $before = db_connect()->table('stock_counts')->countAllResults();
        $this->post('stock_counts/start', ['mode' => 'count', 'location_id' => $this->warehouse]);
        $this->assertSame($before, db_connect()->table('stock_counts')->countAllResults());
    }

    private function answer(object $response): array
    {
        $answer = json_decode($response->getJSON(), true);

        return is_string($answer) ? json_decode($answer, true) : $answer;
    }

    private function put(int $item, int $place, float $quantity): void
    {
        model(Item_quantity::class)->change_quantity($item, $place, $quantity);
    }

    private function onHand(int $place, ?int $item = null): float
    {
        return (float) model(Item_quantity::class)->get_item_quantity($item ?? $this->pen, $place)->quantity;
    }

    private function assertRefused(callable $change): void
    {
        try {
            $change();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('This should have been refused.');
    }
}
