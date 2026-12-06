<?php

namespace vaersaagod\parrot\tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\transport\Signer;

/**
 * Request signing, which has to match the hub's App\Reports\ReportSignature.
 */
class SignerTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

    public function testSignsLikeTheHub(): void
    {
        // Computed with the hub's App\Reports\ReportSignature::sign()
        $this->assertSame(
            '36cc3dd06f3a08b534863edb9bf3dee9e49bf24935cac4085a2e85c111f50e87',
            Signer::signature(self::SECRET, 1764720000, '0123456789abcdef0123456789abcdef', '{"schema_version":1,"data":{"site":"æøå"}}'),
        );
    }

    public function testBuildsTheHeaders(): void
    {
        $signer = new Signer('tsk_12_' . self::SECRET);

        $this->assertSame(12, $signer->getSiteId());
        $this->assertSame([
            'X-Tortuga-Site' => '12',
            'X-Tortuga-Timestamp' => '1764720000',
            'X-Tortuga-Nonce' => '0123456789abcdef0123456789abcdef',
            'X-Tortuga-Signature' => Signer::signature(self::SECRET, 1764720000, '0123456789abcdef0123456789abcdef', '{}'),
        ], $signer->headers('{}', 1764720000, '0123456789abcdef0123456789abcdef'));
    }

    public function testSignsAsAServerWithAServersKey(): void
    {
        $signer = new Signer('tsv_7_' . self::SECRET);

        $this->assertTrue($signer->isServerKey());
        $this->assertFalse((new Signer('tsk_7_' . self::SECRET))->isServerKey());
        $this->assertSame(7, $signer->getId());
        $this->assertSame([
            'X-Tortuga-Server' => '7',
            'X-Tortuga-Timestamp' => '1764720000',
            'X-Tortuga-Nonce' => '0123456789abcdef0123456789abcdef',
            'X-Tortuga-Signature' => Signer::signature(self::SECRET, 1764720000, '0123456789abcdef0123456789abcdef', '{}'),
        ], $signer->headers('{}', 1764720000, '0123456789abcdef0123456789abcdef'));
    }

    public function testUsesTheTimeAndANewNonceForEveryRequest(): void
    {
        $signer = new Signer('tsk_12_' . self::SECRET);

        $first = $signer->headers('{}');
        $second = $signer->headers('{}');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,128}$/', $first['X-Tortuga-Nonce'], 'the nonce format the hub accepts');
        $this->assertNotSame($first['X-Tortuga-Nonce'], $second['X-Tortuga-Nonce']);
        $this->assertEqualsWithDelta(time(), (int)$first['X-Tortuga-Timestamp'], 5);
    }

    public function testIgnoresSurroundingWhitespace(): void
    {
        $this->assertSame(12, (new Signer(" tsk_12_abc\n"))->getSiteId());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'empty' => [''],
            'secret only' => [self::SECRET],
            'no site id' => ['tsk__' . self::SECRET],
            'site id not a number' => ['tsk_abc_' . self::SECRET],
            'no secret' => ['tsk_12_'],
            'space in the secret' => ['tsk_12_abc def'],
            'pasted with the variable name' => ['TORTUGA_KEY=tsk_12_' . self::SECRET],
            'unknown prefix' => ['tsx_12_' . self::SECRET],
        ];
    }

    #[DataProvider('malformedKeys')]
    public function testRejectsMalformedKeysWithoutRepeatingThem(string $key): void
    {
        try {
            new Signer($key);
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());

            return;
        }

        $this->fail('The key was accepted.');
    }
}
