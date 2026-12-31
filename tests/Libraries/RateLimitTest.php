<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Filters\RateLimit;
use App\Libraries\Fair_throttler;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use Config\Session;

/**
 * @internal
 */
final class RateLimitTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        unset($_COOKIE[config(Session::class)->cookieName]);
        parent::tearDown();
    }

    public function testARightPasswordDoesNotUseUpATry(): void
    {
        $limit = new Fair_throttler(Services::cache());

        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($limit->check('give-back', 2, 900));
            $limit->giveBack('give-back', 2, 900);
        }
        $this->assertTrue($limit->check('give-back', 2, 900));
        $this->assertTrue($limit->check('give-back', 2, 900));
        $this->assertFalse($limit->check('give-back', 2, 900));
    }

    public function testAStrangerIsStoppedLongBeforeTheShopIs(): void
    {
        $refused = static function (int $times): int {
            $count = 0;

            for ($i = 0; $i < $times; $i++) {
                $answer = (new RateLimit())->before(service('request'));
                $count += $answer?->getStatusCode() === 429 ? 1 : 0;
            }

            return $count;
        };
        $this->assertGreaterThan(20, $refused(RateLimit::STRANGERS + 40));
        $_COOKIE[config(Session::class)->cookieName] = 'someone';
        $this->assertSame(0, $refused(300));
    }
}
