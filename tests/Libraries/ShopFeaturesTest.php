<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Shop_features;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;

final class ShopFeaturesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    private array $settings;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $this->settings = config(OSPOS::class)->settings;
        $this->setPrivateProperty(Shop_features::class, 'giftCards', null);
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->settings;
        $this->db->table('giftcards')->where('giftcard_number', 'T1')->delete();
        $this->setPrivateProperty(Shop_features::class, 'giftCards', null);
        parent::tearDown();
    }

    public function testMenuGroupsPagesAndLeavesOutWhatIsNotUsed(): void
    {
        $menu = array_column(Shop_features::menu(['home', 'office', 'sales', 'items', 'suppliers', 'giftcards', 'taxes', 'expenses']), 'items', 'key');

        $this->assertSame(['sales' => ['sales'], 'stock' => ['items', 'suppliers'], 'money' => ['expenses']], $menu);
    }

    public function testPageWithoutAPlaceStillShows(): void
    {
        $menu = Shop_features::menu(['something_new']);

        $this->assertSame(['something_new'], $menu[0]['items']);
    }

    public function testGiftCardsStayWhileCustomersHoldMoneyOnThem(): void
    {
        $this->assertTrue(Shop_features::isHidden('giftcards'));

        $this->db->table('giftcards')->insert(['giftcard_number' => 'T1', 'value' => 5, 'deleted' => 0]);
        $this->setPrivateProperty(Shop_features::class, 'giftCards', null);

        $this->assertFalse(Shop_features::isHidden('giftcards'));
    }

    public function testFeatureAlreadySwitchedOnStaysReachable(): void
    {
        $this->assertFalse(Shop_features::rewards());
        config(OSPOS::class)->settings['customer_reward_enable'] = '1';
        $this->assertTrue(Shop_features::rewards());
    }

    public function testTillOffersOnlyLocalPaymentTypes(): void
    {
        $expected = array_map(static fn (string $key): string => lang("Sales.{$key}"), ['cash', 'ecocash', 'card', 'bank_transfer', 'pesepay', 'tab', 'due', 'layby']);

        $this->assertSame($expected, array_values(get_payment_options()));
    }

    public function testOldPaymentTypeIsKeptOnAnOldRecord(): void
    {
        $check = lang('Sales.check');

        $this->assertArrayHasKey($check, keep_payment_types(get_payment_options(), [$check]));
        $this->assertSame(get_payment_options(), keep_payment_types(get_payment_options(), [lang('Sales.cash'), '', null]));
    }

    public function testHarareCanBeChosen(): void
    {
        $this->assertArrayHasKey('Africa/Harare', get_timezones());
    }
}
