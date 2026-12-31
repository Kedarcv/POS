<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Ecocash_lib;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the till makes of EcoCash's replies. The bodies are real ones.
 *
 * @internal
 */
final class EcocashRepliesTest extends TestCase
{
    #[DataProvider('provideAReplyIsReadRight')]
    public function testAReplyIsReadRight(string $method, int $code, string $body, string $outcome): void
    {
        $reply = Ecocash_lib::interpret($method, $code, $body);
        $this->assertSame($outcome, Ecocash_lib::outcome($reply['status'], $reply['network_error']));
    }

    public static function provideAReplyIsReadRight(): iterable
    {
        $firewall = '<html><head><title>Request Rejected</title></head><body>The requested URL was rejected.</body></html>';
        $refused  = '{"messageId":"SVC0270","text":null}';

        yield 'firewall stops a payment' => ['POST', 200, $firewall, 'failed'];

        yield 'firewall stops a question' => ['GET', 200, $firewall, 'pending'];

        yield 'payment refused' => ['POST', 200, $refused, 'failed'];

        yield 'question refused' => ['GET', 200, $refused, 'pending'];

        yield 'payment nobody knows yet' => ['GET', 200, '{"version":0,"paymentAmount":{"totalAmountCharged":0}}', 'pending'];

        yield 'waiting for the PIN' => ['POST', 200, '{"transactionOperationStatus":"PENDING SUBSCRIBER VALIDATION"}', 'pending'];

        yield 'paid' => ['GET', 200, '{"transactionOperationStatus":"COMPLETED"}', 'completed'];

        yield 'declined' => ['GET', 200, '{"transactionOperationStatus":"FAILED"}', 'failed'];

        yield 'keys refused at payment' => ['POST', 401, '', 'failed'];

        yield 'keys refused at question' => ['GET', 401, '', 'pending'];

        yield 'gateway down at payment' => ['POST', 503, '', 'pending'];
    }
}
