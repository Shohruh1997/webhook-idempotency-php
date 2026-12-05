<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use Ecomdev\WebhookIdempotency\Exception\InvalidRequestKey;
use Ecomdev\WebhookIdempotency\RequestKey;
use PHPUnit\Framework\TestCase;

final class RequestKeyTest extends TestCase
{
    public function testRejectsEmptyProvider(): void
    {
        $this->expectException(InvalidRequestKey::class);
        new RequestKey('', 'tx-1');
    }

    public function testRejectsBlankExternalId(): void
    {
        $this->expectException(InvalidRequestKey::class);
        new RequestKey('payme', '   ');
    }

    public function testRejectsProviderLongerThanMaxLength(): void
    {
        $this->expectException(InvalidRequestKey::class);
        new RequestKey(str_repeat('p', RequestKey::MAX_LENGTH + 1), 'tx-1');
    }

    public function testRejectsExternalIdLongerThanMaxLength(): void
    {
        $this->expectException(InvalidRequestKey::class);
        new RequestKey('payme', str_repeat('x', RequestKey::MAX_LENGTH + 1));
    }

    public function testAcceptsExactMaxLength(): void
    {
        $max = str_repeat('a', RequestKey::MAX_LENGTH);
        $key = new RequestKey('payme', $max);

        self::assertSame($max, $key->externalId);
    }

    public function testTrimsSurroundingWhitespace(): void
    {
        $key = new RequestKey('  payme  ', ' tx-1 ');

        self::assertSame('payme:tx-1', (string) $key);
    }

    public function testEqualityIncludesProvider(): void
    {
        $a = new RequestKey('payme', 'tx-1');
        $b = new RequestKey('payme', 'tx-1');
        $c = new RequestKey('click', 'tx-1');

        self::assertTrue($a->equals($b));
        self::assertFalse($a->equals($c));
    }
}
