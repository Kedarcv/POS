<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Ecocash_lib;
use App\Libraries\Till_payments;
use App\Models\Externalpayment;
use App\Models\Notification;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * An EcoCash sale needs the gateway's answer, or somebody who saw the money.
 *
 * @internal
 */
final class EcocashAtTheTillTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    private const KEYS = ['ECOCASH_USERNAME', 'ECOCASH_PASSWORD', 'ECOCASH_MERCHANT_CODE'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    /**
     * @var array<string, string> what this computer's own settings say
     */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale', 'tax']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $this->keys = array_intersect_key($_ENV + $_SERVER, array_flip(self::KEYS));
        $this->connect('');
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
        }

        foreach ($this->keys as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $this->endIsolation();
        parent::tearDown();
    }

    public function testAPhoneNumberIsNotAPayment(): void
    {
        $db = db_connect();
        $db->table('items')->insert(['name' => 'Eco mug', 'category' => 'Mugs', 'description' => '', 'item_number' => '6000000000098', 'cost_price' => 1, 'unit_price' => 3, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $item  = (int) $db->insertID();
        $sales = static fn (): int => $db->table('sales')->where('sale_status', COMPLETED)->countAllResults();
        $start = $sales();

        $this->signIn(1);
        $till = $this->post('sales/add', ['item' => (string) $item]);
        $till->assertSeeElement('#ecocash_off');
        $till->assertDontSeeElement('#ecocash_phone');

        // Connected: the prompt comes first, a typed code is tucked away.
        $this->connect('12345');
        $this->withSession($_SESSION);
        $ready = $this->get('sales');
        $ready->assertSeeElement('#ecocash_phone');
        $ready->assertDontSeeElement('#ecocash_off');
        $ready->assertSee(lang('Sales.ecocash_already_paid'));
        $this->connect('');

        $refused = $this->pay('0771234567', ['ecocash_seen' => '1']);
        $refused->assertSee('That is a phone number');
        $this->assertSame($start, $sales());

        $unseen = $this->pay('MP2612311148A12345');
        $unseen->assertSee(lang('Sales.ecocash_not_seen'));
        $this->assertSame($start, $sales());

        $this->pay('MP2612311148A12345', ['ecocash_seen' => '1'])->assertStatus(200);
        $this->assertSame($start + 1, $sales());
    }

    public function testAPaymentIsFoundAfterTheTillLostItsConnection(): void
    {
        $this->connect('12345');
        $payments = model(Externalpayment::class);

        foreach (['PAID', 'WAITING', 'DECLINED'] as $reference) {
            $payments->insert(['gateway' => 'ecocash', 'reference' => $reference, 'amount' => '2.00', 'currency' => 'USD', 'status' => 'pending', 'gateway_payload' => '{"msisdn":"263770000001"}']);
        }
        db_connect()->table('external_payments')->whereIn('reference', ['PAID', 'WAITING', 'DECLINED'])->update(['created_at' => date('Y-m-d H:i:s', time() - 60)]);
        $gateway = new class () extends Ecocash_lib {
            public function lookupStatus(string $phone, string $clientCorrelator): array
            {
                $says = ['PAID' => 'COMPLETED', 'DECLINED' => 'FAILED'][$clientCorrelator] ?? 'PENDING SUBSCRIBER VALIDATION';

                return self::interpret('GET', 200, json_encode(['transactionOperationStatus' => $says]));
            }
        };

        $this->assertSame(2, (new Till_payments($gateway))->recheckEcocash());
        $this->assertSame(['PAID'], array_column($payments->getUnclaimed('ecocash'), 'reference'));
        $this->assertSame('pending', $payments->getByReference('WAITING')->status);

        $this->connect('');
        $this->assertSame(0, (new Till_payments())->recheckEcocash());
        $this->assertSame('pending', $payments->getByReference('WAITING')->status);
    }

    public function testAlertsLeadToARealPage(): void
    {
        $alerts = model(Notification::class);

        foreach (['branches', '/branches'] as $link) {
            $this->assertSame('/branches', $alerts->find($alerts->createNotification(1, 'New computer', '', 'system', $link))->link);
        }
        $this->assertNull($alerts->find($alerts->createNotification(1, 'Hello'))->link);
    }

    public function testPhoneNumbersAreRecognised(): void
    {
        foreach (['0771234567', '771234567', '263771234567', '+263 77 123 4567', '0719-340-335', '00263781234567'] as $phone) {
            $this->assertTrue(Till_payments::isPhoneNumber($phone), $phone);
        }

        foreach (['MP261231.1148.A12345', 'POS2612311148231234', '123456', 'A771234567', ''] as $code) {
            $this->assertFalse(Till_payments::isPhoneNumber($code), $code);
        }
    }

    private function connect(string $value): void
    {
        foreach (self::KEYS as $key) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    private function pay(string $code, array $more = []): TestResponse
    {
        $this->withSession($_SESSION);

        return $this->post('sales/addPayment', $more + ['payment_type' => lang('Sales.ecocash'), 'amount_tendered' => '3', 'reference_code' => $code, 'complete_after_payment' => '1']);
    }
}
