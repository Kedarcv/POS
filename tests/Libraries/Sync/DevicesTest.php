<?php

declare(strict_types=1);

namespace Tests\Libraries\Sync;

use App\Libraries\Sync\Devices;
use App\Libraries\Sync\Join_request;
use App\Libraries\Sync\Sync_settings;
use App\Models\Branch;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../../Controllers/SignsInTrait.php';

/**
 * New computers make their own key and ask the server to let them in.
 *
 * @internal
 */
final class DevicesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private Devices $devices;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale', 'tax', 'security']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        cache()->clean();
        model(Branch::class)->insert(['code' => 'HQ', 'name' => 'Server', 'is_self' => 1, 'is_hq' => 1]);
        (new Sync_settings($this->db))->set(['sync_role' => Sync_settings::HQ]);
        $this->devices = new Devices($this->db);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testAStrangerWaitsAndCannotReadAnything(): void
    {
        $key = $this->key('a');
        $this->assertSame('waiting', $this->register($key, 'a')['state']);
        $this->assertSame('waiting', $this->register($key, 'a')['state']);
        $this->assertCount(1, $this->devices->waiting());
        $this->assertNull(model(Branch::class)->where('api_key_hash', hash('sha256', $key))->first());
        $this->withHeaders(['X-Branch-Key' => $key, 'X-Install-Id' => $this->install('a')])->get('api/sync/catalogue')->assertStatus(401);
    }

    public function testAnApprovedComputerGetsInWithTheKeyItMade(): void
    {
        $key = $this->key('a');
        $this->register($key, 'a');
        $id     = (int) $this->devices->waiting()[0]->id;
        $branch = $this->devices->approve($id, ['name' => 'Till', 'code' => 'TILL']);

        $this->assertSame('TILL', $branch->code);
        $this->assertSame('joined', $this->register($key, 'a')['state']);
        $this->withHeaders(['X-Branch-Key' => $key, 'X-Install-Id' => $this->install('a')])->get('api/sync/catalogue')->assertStatus(200);
        $this->withHeaders(['X-Branch-Key' => $key, 'X-Install-Id' => $this->install('b')])->get('api/sync/catalogue')->assertStatus(409);

        $this->expectException(DomainException::class);
        $this->devices->approve($id, ['name' => 'Twice', 'code' => 'TWICE']);
    }

    public function testARefusedComputerStaysOut(): void
    {
        $this->register($this->key('a'), 'a');
        $this->devices->refuse((int) $this->devices->waiting()[0]->id);
        $this->devices->openDoor(1);

        $this->assertSame('refused', $this->register($this->key('a'), 'a')['state']);
        $this->assertSame([], $this->devices->waiting());
    }

    public function testWhileTheDoorIsOpenNewComputersWalkIn(): void
    {
        $this->devices->openDoor(1);
        $this->assertSame('joined', $this->register($this->key('a'), 'a')['state']);
        $this->assertSame('joined', $this->register($this->key('b'), 'b')['state']);
        $this->assertNotNull(model(Branch::class)->findByCode('PC1'));
        $this->assertNotNull(model(Branch::class)->findByCode('PC2'));

        // A computer the business knows already could be an impostor, so a person looks at it.
        $this->assertSame('waiting', $this->register($this->key('c'), 'a')['state']);
        $this->assertSame('waiting', $this->register($this->key('d'), 'd', 'PC2')['state']);

        $this->devices->openDoor(0);
        $this->assertSame('waiting', $this->register($this->key('e'), 'e')['state']);
    }

    public function testTheDoorClosesByItselfAndNeverStaysOpenLong(): void
    {
        $this->devices->openDoor(9999);
        $this->assertSame(0, $this->devices->openUntil());
        (new Sync_settings($this->db))->set(['sync_door_open_until' => time() - 1]);
        $this->assertSame('waiting', $this->register($this->key('a'), 'a')['state']);
    }

    public function testAComputerCanTakeAPlaceThatWasPreparedButNotOneInUse(): void
    {
        $ready = (int) model(Branch::class)->insert(['code' => 'BYO', 'name' => 'Bulawayo']);
        $used  = (int) model(Branch::class)->insert(['code' => 'MUT', 'name' => 'Mutare', 'install_id' => $this->install('z'), 'joined_at' => '2026-01-01 00:00:00']);
        $this->register($this->key('a'), 'a');
        $device = $this->devices->waiting()[0];
        $this->assertSame([$ready], array_map(static fn (object $b): int => (int) $b->id, $this->devices->placesFor($device)));

        try {
            $this->devices->approve((int) $device->id, [], $used);
            $this->fail('It took the place of a branch in use.');
        } catch (DomainException) {
            $this->assertCount(1, $this->devices->waiting());
        }
        $this->assertSame('BYO', $this->devices->approve((int) $device->id, [], $ready)->code);
    }

    public function testAClosedBranchIsRefused(): void
    {
        $this->devices->openDoor(1);
        $this->register($this->key('a'), 'a');
        model(Branch::class)->update(model(Branch::class)->findByCode('PC1')->id, ['status' => 'closed']);
        $this->assertSame('refused', $this->register($this->key('a'), 'a')['state']);
    }

    public function testBadRequestsAreTurnedAway(): void
    {
        $this->withHeaders(['X-Branch-Key' => 'short', 'X-Install-Id' => $this->install('a')])->withBody('{}')->post('api/sync/register')->assertStatus(400);
        $this->withHeaders(['X-Branch-Key' => $this->key('a'), 'X-Install-Id' => 'x'])->withBody('{}')->post('api/sync/register')->assertStatus(400);
        (new Sync_settings($this->db))->set(['sync_role' => Sync_settings::OFF]);
        $this->withHeaders(['X-Branch-Key' => $this->key('a'), 'X-Install-Id' => $this->install('a')])->withBody('{}')->post('api/sync/register')->assertStatus(404);
    }

    public function testAFreshInstallStartsByItselfButNotAfterDisconnecting(): void
    {
        $settings = new Sync_settings($this->db);
        $settings->set(['sync_role' => Sync_settings::OFF]);
        $join = new Join_request($this->db);
        $join->beginByItself('');
        $this->assertNull($join->status());

        $join->beginByItself('https://server.test');
        $key = $settings->secret('sync_join_key');
        $this->assertSame(67, strlen($key));
        $this->assertStringNotContainsString($key, $settings->get('sync_join_key'));
        $this->assertSame(Devices::checkCode(hash('sha256', $key)), $join->status()['check']);
        $join->beginByItself('https://server.test');
        $this->assertSame($key, $settings->secret('sync_join_key'));

        $join->cancel();
        $settings->set(['sync_auto' => 0]);
        $join->beginByItself('https://server.test');
        $this->assertNull($join->status());
    }

    private function key(string $who): string
    {
        return 'PC-' . hash('sha256', $who);
    }

    private function install(string $who): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($who), 4));
    }

    private function register(string $key, string $who, string $code = ''): array
    {
        $response = $this->withHeaders(['X-Branch-Key' => $key, 'X-Install-Id' => $this->install($who)])
            ->withBody(json_encode(['name' => 'DESKTOP-' . $who, 'code' => $code, 'app_version' => '1']))->post('api/sync/register');
        $response->assertStatus(200);

        return json_decode((string) $response->response()->getBody(), true);
    }
}
