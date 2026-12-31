<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Layby_lib;
use App\Libraries\Print_shop;
use App\Libraries\Whatsapp;
use App\Libraries\Whatsapp_bot;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * The chatbot, layby reminders and print job messages, with nothing sent for real.
 *
 * @internal
 */
final class WhatsappTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    private const KEYS = ['WHATSAPP_ACCESS_TOKEN' => 'test', 'WHATSAPP_PHONE_NUMBER_ID' => '1', 'WHATSAPP_APP_SECRET' => 'test-secret', 'WHATSAPP_VERIFY_TOKEN' => 'test-verify'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private object $sent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();

        foreach (self::KEYS as $name => $value) {
            putenv("{$name}={$value}");
        }
        $this->sent = new class () extends Whatsapp {
            /**
             * @var list<array{string, array<string, mixed>}>
             */
            public array $messages = [];

            protected function post(string $phone, array $message): void
            {
                $this->messages[] = [self::phone($phone), $message];
            }
        };
        Services::injectMock('whatsapp', $this->sent);
        db_connect()->table('app_config')->where('key', 'worker_heartbeat')->delete();
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::KEYS) as $name) {
            putenv($name);
        }
        $this->endIsolation();
        parent::tearDown();
    }

    public function testPhoneNumbersAreWrittenOneWay(): void
    {
        foreach (['0771234567', '771234567', '+263 77 123 4567', '00263771234567'] as $phone) {
            $this->assertSame('263771234567', Whatsapp::phone($phone));
        }
        $this->assertSame('', Whatsapp::phone('12345'));
        $this->assertSame('', Whatsapp::phone(null));
    }

    public function testItAnswersFromTheStockWithoutQuantitiesOrCosts(): void
    {
        $this->item('Banner Roll Zed', 12.5, 7);
        $this->item('Banner Clip Zed', 3, 0);
        $bot    = new Whatsapp_bot();
        $answer = $bot->answer('0771234567', 'Hi, do you have any zed banners?');
        $this->assertStringContainsString('Banner Roll Zed - ', $answer);
        $this->assertStringContainsString('12.50', $answer);
        $this->assertStringContainsString('Banner Clip Zed', $answer);
        $this->assertSame(1, substr_count($answer, 'out of stock'));
        $this->assertStringNotContainsString('99.99', $answer);
        $this->assertStringContainsString('could not find', $bot->answer('0771234567', 'purple elephant'));
        $this->assertStringContainsString('We print', $bot->answer('0771234567', 'Where are you located?'));
        $this->assertStringContainsString('How can we help', $bot->answer('0771234567', 'Hello'));
    }

    public function testOnlyTheOwnerSeesTheirJob(): void
    {
        $job = (new Print_shop())->create(['source' => 'pos', 'client_phone' => '0771234567', 'job_type' => 'banner', 'quantity' => 1], 1);
        $bot = new Whatsapp_bot();
        $this->assertStringContainsString('working on it', $bot->answer('263771234567', 'status ' . strtolower($job->job_number)));
        $this->assertStringContainsString('could not find', $bot->answer('263779999999', $job->job_number));
    }

    public function testMessagesMustBeSignedAndAreAnsweredOnce(): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [['from' => '263771234567', 'id' => 'wamid.1', 'type' => 'text', 'text' => ['body' => 'menu']]]]]]]]]);
        $sign = static fn (string $secret): string => 'sha256=' . hash_hmac('sha256', $body, $secret);
        $this->withBody($body)->withHeaders(['X-Hub-Signature-256' => $sign('wrong')])->post('webhook/whatsapp')->assertStatus(403);
        putenv('WHATSAPP_APP_SECRET');
        $this->withBody($body)->withHeaders(['X-Hub-Signature-256' => $sign('')])->post('webhook/whatsapp')->assertStatus(403);
        putenv('WHATSAPP_APP_SECRET=test-secret');
        $this->assertSame([], $this->sent->messages);

        foreach ([1, 2] as $time) {
            $this->withBody($body)->withHeaders(['X-Hub-Signature-256' => $sign('test-secret')])->post('webhook/whatsapp')->assertStatus(200);
            $this->assertCount(1, $this->sent->messages, "Delivery {$time}");
        }
        $this->assertSame('text', $this->sent->messages[0][1]['type']);
    }

    public function testAnAdministratorRemindsALaybyCustomerOnceADay(): void
    {
        $customer = $this->insertCustomer('0772222222');
        $layby    = (new Layby_lib())->savePlan(['customer_id' => $customer, 'employee_id' => 1, 'total_amount' => 90, 'deposit_amount' => 30, 'interest_rate' => 0, 'installment_count' => 2, 'frequency' => 'monthly', 'start_date' => date('Y-m-d', strtotime('-40 days'))]);

        $this->signIn($this->insertEmployee(['username' => 'laybyclerk'], ['home', 'laybys']));
        $this->get('laybys/view/' . $layby)->assertDontSee('Remind on WhatsApp');
        $this->signIn($this->insertEmployee(['username' => 'laybyclerk2'], ['home', 'laybys']));
        $this->post('laybys/remind/' . $layby);
        $this->assertSame([], $this->sent->messages);

        $this->signIn(1);
        $this->get('laybys/view/' . $layby)->assertSee('Remind on WhatsApp');
        $this->signIn(1);
        $this->get('laybys')->assertSee('Remind everyone who is late');
        $this->signIn(1);
        $this->post('laybys/remind_late');
        $this->signIn(1);
        $this->post('laybys/remind/' . $layby);
        $this->assertCount(1, $this->sent->messages, 'Once a day.');
        [$phone, $message] = $this->sent->messages[0];
        $this->assertSame(['263772222222', 'template', 'beamlink_layby_reminder'], [$phone, $message['type'], $message['template']['name']]);
        $values = array_column($message['template']['components'][0]['parameters'], 'text');
        $this->assertStringContainsString('30.00 is due now', $values[2]);
        $this->assertStringContainsString('60.00 is left in total', $values[2]);
    }

    public function testCustomersHearWhenAJobIsReadyOrNeedsARedesign(): void
    {
        $shop = new Print_shop();
        $job  = $shop->create(['source' => 'pos', 'client_phone' => '0773333333', 'job_type' => 'banner', 'quantity' => 1], 1);
        $shop->changeStatus((int) $job->id, 'printing', 1);
        $this->assertSame([], $this->sent->messages, 'Not for every step.');
        $this->assertTrue($shop->askForDesign((int) $job->id, "The logo is\nblurry.", 1, true));
        // They wrote to us today, so this one is an ordinary message.
        db_connect()->table('whatsapp_conversations')->insert(['phone' => '263773333333', 'state' => 'menu', 'updated_at' => date('Y-m-d H:i:s')]);
        $shop->changeStatus((int) $job->id, 'ready', 1);
        $this->assertCount(2, $this->sent->messages);
        $this->assertSame('The logo is blurry', $this->sent->messages[0][1]['template']['components'][0]['parameters'][2]['text']);
        $this->assertStringContainsString($job->job_number . ' is ready', $this->sent->messages[1][1]['text']['body']);
    }

    private function item(string $name, float $price, float $quantity): void
    {
        $db = db_connect();
        $db->table('items')->insert(['name' => $name, 'category' => 'Test', 'item_number' => null, 'description' => '', 'cost_price' => 99.99, 'unit_price' => $price, 'reorder_level' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $db->table('item_quantities')->insert(['item_id' => $db->insertID(), 'location_id' => 1, 'quantity' => $quantity]);
    }

    private function insertCustomer(string $phone): int
    {
        $db = db_connect();
        $db->table('people')->insert(['first_name' => 'Rudo', 'last_name' => 'Test', 'phone_number' => $phone, 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $id = $db->insertID();
        $db->table('customers')->insert(['person_id' => $id, 'employee_id' => 1, 'consent' => 1]);

        return $id;
    }
}
