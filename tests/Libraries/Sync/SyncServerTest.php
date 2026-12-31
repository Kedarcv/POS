<?php

declare(strict_types=1);

namespace Tests\Libraries\Sync;

use App\Libraries\Print_shop;
use App\Libraries\Sync\File_store;
use App\Libraries\Sync\Job_links;
use App\Libraries\Sync\Mailbox;
use App\Libraries\Sync\Mirror;
use App\Libraries\Sync\Relay;
use App\Libraries\Sync\Shop_stock;
use App\Libraries\Sync\Snapshot;
use App\Libraries\Sync\Sync_settings;
use App\Libraries\Webhooks;
use App\Models\Branch;
use App\Models\Item;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Controllers\SignsInTrait;
use Throwable;

require_once __DIR__ . '/../../Controllers/SignsInTrait.php';

/**
 * @internal
 */
final class SyncServerTest extends CIUnitTestCase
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
        helper(['locale', 'tax', 'security']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        model(Branch::class)->insert(['code' => 'AAA', 'name' => 'Till', 'is_self' => 1, 'print_code' => 'BBB', 'joined_at' => '2026-01-01 00:00:00']);
        model(Branch::class)->insert(['code' => 'BBB', 'name' => 'Print shop', 'shop_code' => 'AAA']);
        model(Branch::class)->insert(['code' => 'CCC', 'name' => 'Elsewhere']);
        (new Sync_settings($this->db))->set(['sync_role' => Sync_settings::BRANCH]);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testAMessageIsKeptUntilItIsConfirmedAndNeverDoubled(): void
    {
        $relay   = new Relay($this->db);
        $message = ['uuid' => Sync_settings::uuid(), 'to' => 'BBB', 'topic' => 'job', 'payload' => ['a' => 1]];
        $till    = $this->branch('AAA');
        $shop    = (int) $this->branch('BBB')->id;

        $this->assertSame([$message['uuid']], $relay->accept($till, [$message]));
        $relay->accept($till, [$message]);
        $this->assertCount(1, $relay->waiting($shop));
        $this->assertCount(1, $relay->waiting($shop), 'Reading it does not use it up.');

        $relay->confirm($shop, [$message['uuid']]);
        $this->assertSame([], $relay->waiting($shop));
    }

    public function testOnlyTheSameShopGetsStockMessages(): void
    {
        $relay = new Relay($this->db);
        $relay->accept($this->branch('CCC'), [['uuid' => Sync_settings::uuid(), 'to' => 'AAA', 'topic' => 'stock.copy', 'payload' => []]]);
        $relay->accept($this->branch('BBB'), [['uuid' => Sync_settings::uuid(), 'to' => 'AAA', 'topic' => 'stock.move', 'payload' => []]]);
        $this->assertSame([], $relay->waiting((int) $this->branch('AAA')->id));
    }

    public function testAMovementIsPassedOnOnceAndOnlyWithinTheShop(): void
    {
        $item  = $this->item('Paper', 'P1', 10);
        $stock = new Shop_stock($this->db);
        $stock->refresh();
        $this->db->table('inventory')->insert(['trans_items' => $item, 'trans_user' => 1, 'trans_comment' => 'POS 1', 'trans_location' => 1, 'trans_inventory' => -2]);
        $id   = $this->db->insertID();
        $data = (new Snapshot($this->db))->build('movement', $id);
        $this->assertEqualsWithDelta(-2.0, $data['move']['quantity'], 0.0001);

        $mirror = new Mirror($this->db);
        $mirror->apply((int) $this->branch('AAA')->id, 'movement', $id, 0, $data);
        $mirror->apply((int) $this->branch('AAA')->id, 'movement', $id, 0, $data);
        $relay = new Relay($this->db);
        $this->assertCount(1, $relay->waiting((int) $this->branch('BBB')->id));
        $this->assertSame([], $relay->waiting((int) $this->branch('CCC')->id));
    }

    public function testAMovementFromTheOtherTillCountsOnceAndIsNotSentBack(): void
    {
        $item    = $this->item('Paper', 'P1', 10);
        $mailbox = new Mailbox($this->db);
        (new Shop_stock($this->db))->refresh();
        $move = ['id' => 7, 'item' => ['hq' => 0, 'item_number' => 'P1', 'name' => 'Paper'], 'location' => 'stock', 'quantity' => -3, 'comment' => 'POS 9'];

        $this->assertSame(2, $mailbox->receive([$this->message('BBB', 'stock.move', $move), $this->message('BBB', 'stock.move', $move)]));
        $this->assertEqualsWithDelta(7.0, $this->quantity($item), 0.0001);
        $row = $this->db->table('inventory')->where('remote_id', 7)->get()->getRow();
        $this->assertNull((new Snapshot($this->db))->build('movement', (int) $row->trans_id));
    }

    public function testACopyOfTheStockAddsOnlyWhatItDidNotContain(): void
    {
        // This computer joins the shop of BBB.
        $this->db->table('branches')->where('code', 'BBB')->update(['shop_code' => '']);
        $this->db->table('branches')->where('code', 'AAA')->update(['shop_code' => 'BBB']);
        $item  = $this->item('Paper', 'P1', 3);
        $stock = new Shop_stock($this->db);
        $stock->refresh();
        $this->assertTrue($stock->status()['waiting']);
        $this->assertSame('stock.request', $this->db->table('sync_outbox')->get()->getRow()->topic);

        $known = $this->sold($item, -1);
        $this->sold($item, -2);
        $stock->move('BBB', ['id' => 50, 'item' => ['item_number' => 'P1', 'name' => 'Paper'], 'location' => 'stock', 'quantity' => -4]);
        $stock->move('BBB', ['id' => 61, 'item' => ['item_number' => 'P1', 'name' => 'Paper'], 'location' => 'stock', 'quantity' => -5]);
        $items = [['item' => ['item_number' => 'P1', 'name' => 'Paper'], 'location' => 'stock', 'quantity' => 100]];
        $stock->applyCopy('BBB', ['upto' => 60, 'included' => ['AAA' => (string) $known], 'items' => base64_encode(gzencode(json_encode($items)))]);

        $this->assertEqualsWithDelta(93.0, $this->quantity($item), 0.0001, '100, less 2 sold here and 5 sold there since');
        $stock->move('BBB', ['id' => 55, 'item' => ['item_number' => 'P1', 'name' => 'Paper'], 'location' => 'stock', 'quantity' => -9]);
        $this->assertEqualsWithDelta(93.0, $this->quantity($item), 0.0001, 'A late movement the copy already contained');
        $this->assertFalse($stock->status()['waiting']);
    }

    #[DataProvider('provideRanges')]
    public function testRanges(array $ids, string $expected): void
    {
        $this->assertSame($expected, Shop_stock::ranges($ids));

        foreach (range(0, 12) as $id) {
            $this->assertSame(in_array($id, $ids, true), Shop_stock::inRanges($expected, $id), "id {$id}");
        }
    }

    public static function provideRanges(): iterable
    {
        yield 'none' => [[], ''];

        yield 'one' => [[4], '4'];

        yield 'run and gap' => [[1, 2, 3, 7, 9, 10], '1-3,7,9-10'];
    }

    public function testAJobForAnotherComputerIsSentAndItsProgressComesBack(): void
    {
        $shop = new Print_shop();
        $job  = $shop->create(['job_type' => 'banner', 'quantity' => 2, 'notes' => 'Red'], 1, true);
        $link = (new Job_links($this->db))->find((int) $job->id);
        $this->assertSame('BBB', $link->peer_code);
        $this->assertSame(0, $this->db->table('notifications')->like('title', $job->job_number)->countAllResults(), 'It is not work for the people here.');

        try {
            $shop->accept((int) $job->id, 1);
            $this->fail('The till accepted a job that is made elsewhere.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Print shop', $e->getMessage());
        }

        (new Job_links($this->db))->queue();
        (new Job_links($this->db))->queue();
        $this->assertSame(1, $this->db->table('sync_outbox')->countAllResults());

        $this->receiveJob($link->uuid, ['rev' => 1, 'seen' => 99, 'work' => ['status' => 'ready', 'accepted_at' => '2026-03-01 09:00:00'], 'names' => ['accepted_by' => 'Tari']]);
        $this->assertSame('ready', $this->db->table('print_jobs')->where('id', $job->id)->get()->getRow()->status);
        $shop->changeStatus((int) $job->id, 'collected', 1);

        // The shop changed a note before it heard the job was handed over.
        $this->receiveJob($link->uuid, ['rev' => 2, 'seen' => 0, 'work' => ['status' => 'qc', 'difficulty' => 9], 'order' => ['notes' => 'Blue']]);
        $row = $this->db->table('print_jobs')->where('id', $job->id)->get()->getRow();
        $this->assertSame(['collected', 'Red', ''], [$row->status, $row->notes, (string) $row->difficulty], 'The till says how hard a job is, not the print shop.');

        $this->receiveJob($link->uuid, ['rev' => 2, 'seen' => 99, 'work' => ['status' => 'pending']]);
        $this->assertSame('collected', $this->db->table('print_jobs')->where('id', $job->id)->get()->getRow()->status, 'Old news is ignored.');
    }

    public function testAJobThatArrivesIsCleanedAndAnnounced(): void
    {
        $printer = $this->insertEmployee([], ['home', 'printjobs']);
        $uuid = Sync_settings::uuid();
        $this->receiveJob($uuid, ['is_origin' => true, 'rev' => 1, 'seen' => 0, 'job_number' => 'PRINT-B-1', 'order' => ['job_type' => 'rocket', 'quantity' => 'x', 'design_file_url' => 'javascript:alert(1)', 'priority' => 'urgent'], 'work' => ['status' => 'nonsense']]);
        $row = $this->db->table('print_jobs')->where('job_number', 'PRINT-B-1')->get()->getRow();
        $this->assertSame(['other', '1', null, 'pending'], [$row->job_type, (string) $row->quantity, $row->design_file_url, $row->status]);
        $this->assertSame([(string) $printer], array_column($this->db->table('notifications')->like('title', 'PRINT-B-1')->get()->getResultArray(), 'person_id'), 'Only the print staff hear of it.');
        $this->assertNull((new Snapshot($this->db))->build('print_job', (int) $row->id), 'The computer that took it reports it.');

        try {
            (new Job_links($this->db))->receive('CCC', ['uuid' => $uuid, 'rev' => 9, 'seen' => 9, 'work' => ['status' => 'cancelled']], static fn () => null);
            $this->fail('A computer changed a print job it has no part in.');
        } catch (DomainException) {
            $this->assertSame('pending', $this->db->table('print_jobs')->where('id', $row->id)->get()->getRow()->status);
        }
    }

    public function testADatabaseErrorInOneMessageDoesNotUndoTheNext(): void
    {
        // Messages are the outermost transaction in real life, so step out of the test's own.
        $this->endIsolation();
        $good = $this->message('BBB', 'payment.check', ['reference' => 'unknown']);

        try {
            (new Mailbox($this->db))->receive([['uuid' => str_repeat('x', 300)] + $good]);
        } catch (Throwable) {
            // Too long for the column: a database error.
        }

        try {
            $this->assertSame(1, (new Mailbox($this->db))->receive([$good]));
            $this->db->reconnect();
            $this->assertSame(1, $this->db->table('sync_inbox')->where('uuid', $good['uuid'])->countAllResults());
        } finally {
            $this->db->table('sync_inbox')->where('uuid', $good['uuid'])->delete();
            $this->db->table('app_config')->where('key', 'sync_inbox_trouble')->delete();
        }
    }

    public function testAFileTravelsInPiecesAndOnlyToItsReceiver(): void
    {
        $store = new File_store($this->db);
        $bytes = random_bytes(1000);
        $sha   = hash('sha256', $bytes);

        $this->assertSame(['have' => 600, 'complete' => false], $store->append(5, $sha, 1000, 0, substr($bytes, 0, 600)));
        $this->assertSame(600, $store->append(5, $sha, 1000, 0, substr($bytes, 0, 600))['have'], 'A repeated piece is not added again.');
        $this->assertNull($store->read(5, $sha, 0));
        $this->assertTrue($store->append(5, $sha, 1000, 600, substr($bytes, 600))['complete']);
        $this->assertSame(substr($bytes, 10), $store->read(5, $sha, 10));
        $this->assertNull($store->read(6, $sha, 0));
        $this->assertSame(['have' => 0, 'complete' => false], $store->append(5, str_repeat('b', 64), 3, 0, 'bad'), 'Damaged files start again.');
        $this->db->table('sync_files')->where('sha256', $sha)->update(['created_at' => '2020-01-01 00:00:00']);
        $store->cleanUp();
        $this->assertSame(0, $this->db->table('sync_file_pieces')->where('sha256', $sha)->countAllResults());
    }

    public function testOldSalesAreNotNewsButNewOnesAre(): void
    {
        $this->db->table('webhooks')->insert(['name' => 'ERP', 'url' => 'https://example.com', 'secret' => 'x', 'events' => 'sale', 'created_at' => '2026-01-01 00:00:00']);
        $mirror = new Mirror($this->db);
        $id     = (int) $this->branch('AAA')->id;
        $sale   = ['sale_time' => '2025-03-01 10:00:00', 'total' => 5];
        $mirror->apply($id, 'sale', 1, 0, $sale);
        $mirror->apply($id, 'sale', 2, 0, ['sale_time' => '2026-03-01 10:00:00'] + $sale);
        $mirror->apply($id, 'sale', 2, 0, ['sale_time' => '2026-03-01 10:00:00'] + $sale);
        $mirror->apply($id, 'sale', 2, 0, ['sale_time' => '2026-03-01 10:00:00', 'total' => 6]);
        $this->assertSame(['sale.created', 'sale.updated'], array_column($this->db->table('webhook_events')->orderBy('id')->get()->getResultArray(), 'event'));
    }

    #[DataProvider('provideWebhooksOnlyLeaveEncrypted')]
    public function testWebhooksOnlyLeaveEncrypted(string $url, bool $allowed): void
    {
        if (! $allowed) {
            $this->expectException(DomainException::class);
        }
        $this->assertSame($url, Webhooks::cleanAddress($url));
    }

    public static function provideWebhooksOnlyLeaveEncrypted(): iterable
    {
        yield ['https://erp.example.com/hook?shop=1', true];

        yield ['http://192.168.1.20/hook', true];

        yield ['http://8.8.8.8/hook', false];

        yield ['https://user:pass@example.com', false];

        yield ['file:///etc/passwd', false];
    }

    private function receiveJob(string $uuid, array $payload): void
    {
        $this->assertSame(1, (new Mailbox($this->db))->receive([$this->message('BBB', 'job', ['uuid' => $uuid] + $payload)]));
    }

    private function message(string $from, string $topic, array $payload): array
    {
        return ['uuid' => Sync_settings::uuid(), 'from' => $from, 'topic' => $topic, 'payload' => $payload];
    }

    private function branch(string $code): object
    {
        return model(Branch::class)->findByCode($code);
    }

    private function sold(int $item, float $quantity): int
    {
        $this->db->table('item_quantities')->where(['item_id' => $item, 'location_id' => 1])->set('quantity', 'quantity + ' . $quantity, false)->update();
        $this->db->table('inventory')->insert(['trans_items' => $item, 'trans_user' => 1, 'trans_comment' => 'POS', 'trans_location' => 1, 'trans_inventory' => $quantity]);

        return $this->db->insertID();
    }

    private function quantity(int $item): float
    {
        return (float) $this->db->table('item_quantities')->where(['item_id' => $item, 'location_id' => 1])->get()->getRow()->quantity;
    }

    private function item(string $name, string $number, float $quantity): int
    {
        $data = ['name' => $name, 'category' => 'C', 'item_number' => $number, 'description' => '', 'cost_price' => 1, 'unit_price' => 2, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'stock_type' => HAS_STOCK];
        model(Item::class)->save_value($data);
        $this->db->table('item_quantities')->replace(['item_id' => $data['item_id'], 'location_id' => 1, 'quantity' => $quantity]);

        return (int) $data['item_id'];
    }
}
