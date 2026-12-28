<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Stock_replacement;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;

/**
 * @internal
 */
final class StockReplacementTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const HEAD = "\xEF\xBB\xBFINTERNAL,INACTIVE,PART_NO,DESC,DESC1,TYPE,GROUP,PRICE1,COST,QTY\n";

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private string $groups;
    private string $stock;

    protected function setUp(): void
    {
        parent::setUp();
        db_connect()->transBegin();
        $this->groups = tempnam(sys_get_temp_dir(), 'g');
        $this->stock  = tempnam(sys_get_temp_dir(), 's');
        file_put_contents($this->groups, "INTERNAL,CODE,NAME\n1,G01,ELECTRONICS\n2,G02,DTF\n");
        file_put_contents($this->stock, self::HEAD
            . "1,N,600100,\"MONITOR, 24\"\"\",LED,,1,120.000,80.0000,3.000\n"
            . "2,N,253,CHAIR,CHAIR,,1,50.000,30.0000,2.000\n"
            . "3,N,PRINT,T/SHIRT PRINTING,,S,2,3.000,0.0000,-5.000\n"
            . "4,N,VINYL,PLAIN VINYL,,,2,3.500,5.0000,10.500\n"
            . "5,N,VINYL,PLAIN V INYL,,,0,3.000,1.0000,1.000\n"
            . "6,N,NEG,CABLE,,,1,1.000,0.5000,-4.000\n"
            . "7,N,~OLD,~OLD PHONE,,,1,9.000,5.0000,7.000\n");
    }

    protected function tearDown(): void
    {
        unlink($this->groups);
        unlink($this->stock);

        while (db_connect()->transDepth > 0) {
            db_connect()->transRollback();
        }
        db_connect()->resetTransStatus();
        parent::tearDown();
    }

    private function item(string $code, int $quantity): int
    {
        db_connect()->table('items')->insert(['name' => 'Old ' . $code, 'category' => 'Old', 'item_number' => $code, 'description' => '', 'cost_price' => 1, 'unit_price' => 2, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $id = (int) db_connect()->insertID();
        db_connect()->table('item_quantities')->insert(['item_id' => $id, 'location_id' => 1, 'quantity' => $quantity]);
        db_connect()->table('inventory')->insert(['trans_items' => $id, 'trans_user' => 1, 'trans_comment' => '', 'trans_location' => 1, 'trans_inventory' => $quantity]);

        return $id;
    }

    public function testItReadsTheFilesAndPointsOutProblems(): void
    {
        $stock = (new Stock_replacement())->read($this->stock, $this->groups);
        $this->assertCount(7, $stock['items']);
        $this->assertSame('MONITOR, 24" LED', $stock['items'][0]['name']);
        $this->assertSame('CHAIR', $stock['items'][1]['name']);
        $this->assertTrue($stock['items'][2]['service']);
        $this->assertSame(['CABLE (-4)'], $stock['notes']['negative']);
        $this->assertSame(['VINYL: PLAIN V INYL'], $stock['notes']['shared_code']);
        $this->assertSame(['PLAIN V INYL'], $stock['notes']['no_category']);
        $this->assertCount(1, $stock['notes']['below_cost']);
        $this->assertSame([true], array_values(array_filter(array_column($stock['items'], 'retired'))));
    }

    public function testItReplacesTheStockAndKeepsHistoryRight(): void
    {
        $db   = db_connect();
        $same = $this->item('600100', 9);
        $gone = $this->item('999', 4);
        $load = new Stock_replacement();
        $done = $load->replace($load->read($this->stock, $this->groups)['items'], 15.5, false, 1);
        unlink($done['backup']);

        $this->assertSame([5, 1], [$done['added'], $done['updated']]);
        $row = $db->table('items')->where('item_id', $same)->get()->getRow();
        $this->assertSame(['MONITOR, 24" LED', 'ELECTRONICS', '120.00', '0'], [$row->name, $row->category, $row->unit_price, $row->deleted]);
        $this->assertSame('1', $db->table('items')->where('item_id', $gone)->get()->getRow()->deleted);
        $this->assertSame(6, $db->table('items')->where('deleted', 0)->countAllResults());
        $this->assertSame(0, $db->table('items')->like('name', 'OLD PHONE')->countAllResults());

        // The stock and its history agree for every item, sold or not.
        $wrong = $db->query('SELECT q.item_id FROM ospos_item_quantities q LEFT JOIN (SELECT trans_items, trans_location, SUM(trans_inventory) AS moved FROM ospos_inventory GROUP BY 1, 2) h
            ON h.trans_items = q.item_id AND h.trans_location = q.location_id WHERE q.item_id >= ? AND ABS(q.quantity - IFNULL(h.moved, 0)) > 0.0005', [$same])->getResult();
        $this->assertSame([], $wrong);
        $this->assertSame(16.5, (float) $db->query('SELECT SUM(quantity) AS n FROM ospos_item_quantities q JOIN ospos_items i USING (item_id) WHERE i.deleted = 0')->getRow()->n);

        // No item's number is another item's code.
        $this->assertSame([], $db->query('SELECT a.item_id FROM ospos_items a JOIN ospos_items b ON b.item_number = a.item_id AND b.deleted = 0 WHERE a.deleted = 0')->getResult());
        $this->assertSame(6, $db->table('items_taxes AS t')->join('items AS i', 'i.item_id = t.item_id')->where(['i.deleted' => 0, 'percent' => 15.5])->countAllResults());

        // Loading the same files again changes nothing.
        $again = $load->replace($load->read($this->stock, $this->groups)['items'], 15.5, false, 1);
        unlink($again['backup']);
        $this->assertSame([0, 6, 0], [$again['added'], $again['updated'], $again['removed']]);
    }

    public function testAWrongFileIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not that file');
        (new Stock_replacement())->read($this->groups, $this->stock);
    }
}
