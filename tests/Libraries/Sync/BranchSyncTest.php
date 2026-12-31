<?php

declare(strict_types=1);

namespace Tests\Libraries\Sync;

use App\Libraries\Sync\Branch_reports;
use App\Libraries\Sync\Catalogue;
use App\Libraries\Sync\Change_tracker;
use App\Libraries\Sync\Mirror;
use App\Libraries\Sync\Snapshot;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Sync\Transfers;
use App\Models\Branch;
use App\Models\Item;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../../Controllers/SignsInTrait.php';

/**
 * @internal
 */
final class BranchSyncTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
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
        model(Branch::class)->insert(['code' => 'AAA', 'name' => 'Here', 'is_self' => 1]);
        model(Branch::class)->insert(['code' => 'BBB', 'name' => 'There']);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testEveryChangeIsQueuedOnceWithARisingVersion(): void
    {
        $this->assertTrue((new Change_tracker($this->db))->isInstalled());
        $item = $this->item('Paper', 'P1', 10);
        $this->db->table('items')->where('item_id', $item)->update(['unit_price' => 9]);

        $rows = $this->db->table('sync_changes')->where(['entity' => 'item', 'record_id' => $item])->get()->getResult();
        $this->assertCount(1, $rows);
        $this->assertGreaterThan(1, (int) $rows[0]->version);
    }

    public function testMirroringASaleTwiceKeepsOneCopyAndReportsItOnce(): void
    {
        $sale = [
            'sale_time' => '2026-03-01 10:00:00', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS, 'total' => 11.5, 'tax' => 1.5, 'cost' => 4, 'units' => 2,
            'lines'    => [['line' => 1, 'item_id' => 7, 'item_name' => 'Mug', 'item_number' => 'M', 'quantity' => 2, 'unit_price' => 5, 'cost_price' => 2, 'line_total' => 10]],
            'payments' => [['payment_id' => 3, 'payment_type' => 'Cash', 'amount' => 11.5, 'payment_time' => '2026-03-01 10:00:00']],
        ];
        $mirror = new Mirror($this->db);
        $mirror->apply(2, 'sale', 1, 0, $sale);
        $mirror->apply(2, 'sale', 1, 0, $sale);
        $mirror->apply(3, 'sale', 1, 0, $sale);

        $totals = (new Branch_reports($this->db))->salesByBranch('2026-03-01', '2026-03-01');
        $this->assertSame([1, 11.5, 6.0], [(int) $totals[2]->sales, (float) $totals[2]->total, (float) $totals[2]->profit]);
        $this->assertCount(2, $totals);

        $mirror->apply(2, 'sale', 1, 0, null);
        $this->assertCount(1, (new Branch_reports($this->db))->salesByBranch('2026-03-01', '2026-03-01'));
        $this->assertSame(0, $this->db->table('branch_sale_items')->where('branch_id', 2)->countAllResults());
    }

    public function testStockOfTheSameBarcodeIsOneLineWhateverItsLocalId(): void
    {
        $row = ['item_number' => '600', 'item_name' => 'Ink', 'category' => '', 'location_name' => 'stock', 'quantity' => 4, 'reorder_level' => 5];
        (new Mirror($this->db))->apply(2, 'stock', 11, 1, $row);
        (new Mirror($this->db))->apply(3, 'stock', 99, 1, ['quantity' => 6] + $row);

        $stock = (new Branch_reports($this->db))->stock('600', false);
        $this->assertCount(1, $stock);
        $this->assertSame(10.0, $stock[0]['total']);
        $this->assertTrue($stock[0]['branches'][2]['low']);
        $this->assertFalse($stock[0]['branches'][3]['low']);
    }

    public function testASnapshotOfADeletedRecordIsNull(): void
    {
        $this->assertNull((new Snapshot($this->db))->build('sale', 999999));
        $this->assertNull((new Snapshot($this->db))->build('expense', 999999));
    }

    public function testHeadOfficeItemsMatchByBarcodeAndNeverTouchQuantities(): void
    {
        $item   = $this->item('Old name', 'BAR1', 12);
        $remote = ['item_id' => 5001, 'item_number' => 'BAR1', 'name' => 'New name', 'unit_price' => '3.00', 'cost_price' => '1.00', 'deleted' => 0, 'taxes' => [['name' => 'VAT', 'percent' => '15.500']]];
        $list   = new Catalogue($this->db);
        $list->apply($remote);
        // The barcode changes at head office: still the same item here.
        $list->apply(['item_number' => 'BAR2'] + $remote);

        $row = $this->db->table('items')->where('item_id', $item)->get()->getRow();
        $this->assertSame(['New name', 'BAR2', '3.00'], [$row->name, $row->item_number, $row->unit_price]);
        $this->assertSame(12.0, $this->onHand($item));
        $this->assertSame(1, $this->db->table('items_taxes')->where('item_id', $item)->countAllResults());

        // Withdrawn at head office, but there are still 12 to sell here.
        $list->apply(['deleted' => 1] + $remote);
        $this->assertSame('0', (string) $this->db->table('items')->where('item_id', $item)->get()->getRow()->deleted);
    }

    public function testTheFingerprintFollowsPrices(): void
    {
        $item   = $this->item('Pen', 'PEN', 1);
        $before = (new Catalogue($this->db))->fingerprint();
        $this->db->table('item_quantities')->where('item_id', $item)->update(['quantity' => 50]);
        $this->assertSame($before, (new Catalogue($this->db))->fingerprint());
        $this->db->table('items')->where('item_id', $item)->update(['unit_price' => 77]);
        $this->assertNotSame($before, (new Catalogue($this->db))->fingerprint());
    }

    public function testADeclinedTransferReturnsTheStockOnce(): void
    {
        $item      = $this->item('Paper', 'P1', 10);
        $transfers = new Transfers($this->db);
        $uuid      = $transfers->send('BBB', 1, [$item => 4.0], '', 1, 'Tester');
        $this->assertSame(6.0, $this->onHand($item));

        $answer = ['status' => 'declined', 'revision' => 2] + (array) $transfers->find($uuid);
        $this->assertTrue($transfers->apply($answer, 'AAA'));
        $this->assertFalse($transfers->apply($answer, 'AAA'));
        $this->assertSame(10.0, $this->onHand($item));
    }

    public function testStockCannotBeSentTwiceOverOrReceivedBySomeoneElse(): void
    {
        $item      = $this->item('Paper', 'P1', 3);
        $transfers = new Transfers($this->db);
        $uuid      = $transfers->send('BBB', 1, [$item => 3.0], '', 1, 'Tester');

        // A refusal rolls the test's own transaction back too, so this comes last.
        $this->expectException(DomainException::class);
        $transfers->receive($uuid, 1, [3.0], 1, 'Tester');
    }

    public function testReceivingAddsWhatArrivedAndCreatesAnUnknownItem(): void
    {
        $transfers = new Transfers($this->db);
        $uuid      = Sync_settings::uuid();
        $transfers->apply([
            'uuid' => $uuid, 'reference' => 'TR-BBB-0001', 'from_code' => 'BBB', 'to_code' => 'AAA', 'status' => 'sent', 'note' => '', 'sent_by' => 'X',
            'sent_at' => '2026-03-01 10:00:00', 'revision' => 1, 'items' => json_encode([[
                'item_id' => 4, 'location_id' => 1, 'quantity' => 5, 'received' => null, 'item_number' => 'NEW9', 'name' => 'New thing', 'category' => 'Misc', 'cost_price' => '1.00', 'unit_price' => '2.00',
            ]]),
        ], 'AAA');
        $transfers->receive($uuid, 1, [4.0], 1, 'Tester');

        $item = $this->db->table('items')->where('item_number', 'NEW9')->get()->getRow();
        $this->assertNotNull($item);
        $this->assertSame(4.0, $this->onHand((int) $item->item_id));
        $this->assertSame(['received', '1', '2'], [$transfers->find($uuid)->status, (string) $transfers->find($uuid)->dirty, (string) $transfers->find($uuid)->revision]);
    }

    public function testHalfUnitsAreNotRoundedAway(): void
    {
        $this->assertSame(['2.5', '1200', '0'], [to_exact_quantity('2.500'), to_exact_quantity('1200.000'), to_exact_quantity(null)]);
    }

    #[DataProvider('addresses')]
    public function testOnlySafeAddressesAreAccepted(string $address, ?string $expected): void
    {
        if ($expected === null) {
            $this->expectException(DomainException::class);
        }
        $this->assertSame($expected, Sync_settings::cleanAddress($address));
    }

    public static function addresses(): iterable
    {
        yield 'bare name' => ['pos.example.com/', 'https://pos.example.com'];

        yield 'own network' => ['http://192.168.1.20:8080', 'http://192.168.1.20:8080'];

        yield 'plain http on the internet' => ['http://8.8.8.8', null];

        yield 'password in the address' => ['https://a:b@pos.example.com', null];

        yield 'other scheme' => ['ftp://pos.example.com', null];

        yield 'empty' => ['', null];
    }

    private function item(string $name, string $number, float $quantity): int
    {
        $data = ['name' => $name, 'category' => '', 'item_number' => $number, 'description' => '', 'cost_price' => 1, 'unit_price' => 2, 'allow_alt_description' => 0, 'is_serialized' => 0];
        model(Item::class)->save_value($data);
        $this->db->table('item_quantities')->insert(['item_id' => $data['item_id'], 'location_id' => 1, 'quantity' => $quantity]);

        return (int) $data['item_id'];
    }

    private function onHand(int $item): float
    {
        return (float) $this->db->table('item_quantities')->where(['item_id' => $item, 'location_id' => 1])->get()->getRow()->quantity;
    }
}
