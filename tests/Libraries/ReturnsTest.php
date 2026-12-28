<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Returns;
use App\Models\Sale;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class ReturnsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $item;

    protected function setUp(): void
    {
        parent::setUp();
        $db = db_connect();
        $db->transBegin();
        $db->table('items')->insert(['name' => 'Mouse', 'category' => 'X', 'item_number' => 'RET1', 'description' => '', 'cost_price' => 4, 'unit_price' => 10, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $this->item = (int) $db->insertID();
        $db->table('item_quantities')->insert(['item_id' => $this->item, 'location_id' => 1, 'quantity' => 10]);
        $db->table('inventory')->insert(['trans_items' => $this->item, 'trans_user' => 1, 'trans_comment' => '', 'trans_location' => 1, 'trans_inventory' => 10]);
    }

    protected function tearDown(): void
    {
        while (db_connect()->transDepth > 0) {
            db_connect()->transRollback();
        }
        db_connect()->resetTransStatus();
        parent::tearDown();
    }

    private function line(float $quantity, float $price = 10, float $discount = 0, bool $restock = true): array
    {
        return [1 => ['item_id' => $this->item, 'line' => 1, 'name' => 'Mouse', 'description' => '', 'serialnumber' => '', 'quantity' => $quantity, 'discount' => $discount,
            'discount_type'     => PERCENT, 'cost_price' => 4, 'price' => $price, 'item_location' => 1, 'print_option' => 0, 'restock' => $restock]];
    }

    private function save(array $cart, int $type = SALE_TYPE_POS, array $return = []): int
    {
        $status = (string) COMPLETED;
        $taxes  = [[], []];

        return model(Sale::class)->save_value(NEW_ENTRY, $status, $cart, NEW_ENTRY, 1, '', null, null, null, $type, [], null, $taxes, $return);
    }

    private function stock(): array
    {
        $db = db_connect();

        return [
            (float) $db->table('item_quantities')->where(['item_id' => $this->item, 'location_id' => 1])->get()->getRow()->quantity,
            (float) $db->table('inventory')->selectSum('trans_inventory')->where('trans_items', $this->item)->get()->getRow()->trans_inventory,
        ];
    }

    public function testGoodsGoBackOnTheShelfOnlyWhenTheyCanBeSold(): void
    {
        $sale = $this->save($this->line(3));
        $this->assertSame([7.0, 7.0], $this->stock());

        $this->save($this->line(-1), SALE_TYPE_RETURN, ['return_of' => $sale, 'return_reason' => 'wrong_item']);
        $this->assertSame([8.0, 8.0], $this->stock());

        $damaged = $this->save($this->line(-1, restock: false), SALE_TYPE_RETURN, ['return_of' => $sale, 'return_reason' => 'faulty']);
        $this->assertSame([8.0, 8.0], $this->stock());

        // Undoing a return of damaged goods takes nothing off the shelf.
        model(Sale::class)->delete($damaged, false, true, 1);
        $this->assertSame([8.0, 8.0], $this->stock());
    }

    public function testNoMoreComesBackThanWasSoldAndPaidFor(): void
    {
        $returns = new Returns();
        $sale    = $this->save($this->line(2, 10, 10)); // $9 each

        $this->assertNull($returns->check($this->line(-2, 10, 10), $sale, 'faulty', ''));
        $this->assertNotNull($returns->check($this->line(-3, 10, 10), $sale, 'faulty', ''), 'three of two');
        $this->assertNotNull($returns->check($this->line(-1, 10), $sale, 'faulty', ''), 'without the discount');
        $this->assertNotNull($returns->check($this->line(-1, 50, 10), $sale, 'faulty', ''), 'higher price');
        $this->assertNotNull($returns->check($this->line(1), $sale, 'faulty', ''), 'selling on a return');
        $this->assertNotNull($returns->check($this->line(-1, 10, 10), $sale, null, ''), 'no reason');
        $this->assertNotNull($returns->check($this->line(-1, 10, 10), $sale, 'other', ' '), 'no note');

        $return = $this->save($this->line(-2, 10, 10), SALE_TYPE_RETURN, ['return_of' => $sale, 'return_reason' => 'faulty']);
        $this->assertTrue($returns->hasReturns($sale));
        $this->assertNotNull($returns->refuse($sale), 'all back');
        $this->assertNotNull($returns->refuse($return), 'a return of a return');

        // A cancelled return frees the goods again.
        model(Sale::class)->delete($return, false, true, 1);
        $this->assertNull($returns->refuse($sale));
    }

    public function testTheReportAddsUp(): void
    {
        $sale = $this->save($this->line(4));
        $this->save($this->line(-1), SALE_TYPE_RETURN, ['return_of' => $sale, 'return_reason' => 'changed_mind']);
        $this->save($this->line(-2, 10, 0, false), SALE_TYPE_RETURN, ['return_reason' => 'faulty', 'return_note' => 'No light']);

        $report = (new Returns())->report(date('Y-m-d'), date('Y-m-d'));
        $this->assertSame([2, 1, 3.0, 30.0, 2.0, 8.0], [$report['returns'], $report['no_receipt'], $report['quantity'], $report['refund'], $report['damaged'], $report['damaged_cost']]);
        $this->assertCount(1, (new Returns())->report(date('Y-m-d'), date('Y-m-d'), 'faulty')['lines']);
        $this->assertSame([], (new Returns())->report('2020-01-01', '2020-01-02')['lines']);
    }

    public function testOnlyGoodsThatLeftForASupplierAreListed(): void
    {
        $db = db_connect();
        $db->table('receivings')->insert(['employee_id' => 1, 'comment' => 'Broken on arrival']);
        $sent = (int) $db->insertID();
        $db->table('receivings')->insert(['employee_id' => 1, 'comment' => 'moved']);
        $moved = (int) $db->insertID();

        foreach ([[$sent, 1, -2], [$moved, 1, -5], [$moved, 2, 5]] as [$receiving, $line, $quantity]) {
            $db->table('receivings_items')->insert(['receiving_id' => $receiving, 'item_id' => $this->item, 'line' => $line, 'quantity_purchased' => $quantity, 'receiving_quantity' => 1, 'item_cost_price' => 4, 'item_unit_price' => 4, 'item_location' => 1]);
        }
        Factories::reset('models');
        $rows = (new Returns())->toSuppliers(date('Y-m-d'), date('Y-m-d'));
        $this->assertCount(1, $rows);
        $this->assertSame([$sent, 2.0, 'Broken on arrival'], [(int) $rows[0]->receiving_id, (float) $rows[0]->quantity, $rows[0]->comment]);
    }
}
