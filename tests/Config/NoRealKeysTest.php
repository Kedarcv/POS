<?php

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * These files are in Git and in every installer, so a key in them is public.
 *
 * @internal
 */
final class NoRealKeysTest extends TestCase
{
    #[DataProvider('provideTheyHoldNoKeys')]
    public function testTheyHoldNoKeys(string $file): void
    {
        $text = (string) file_get_contents(__DIR__ . '/../../' . $file);
        $this->assertNotSame('', $text);
        preg_match_all('/^\s*((?:BEAMLINK|WHATSAPP|PESEPAY|PAYNOW|ECOCASH|OSPOS)_\w*(?:KEY|SECRET|TOKEN|PASSWORD|USERNAME|MERCHANT\w*|_ID))[ \t]*=[ \t]*[\'"]?([^\s\'"$][^\s\'"]*)/m', $text, $found);
        $this->assertSame([], $found[1], "Only names belong in {$file}. Put the values in the .env of the computer that uses them.");
        $this->assertDoesNotMatchRegularExpression('/EAA[A-Za-z0-9]{40}/', $text);
    }

    public static function provideTheyHoldNoKeys(): iterable
    {
        yield ['.env.example'];

        yield ['installer/config/.env.example'];

        yield ['installer/scripts/postinstall'];
    }
}
