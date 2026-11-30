<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Guard;

use App\Service\Guard\GuardChannel;
use App\Service\Guard\InjectionStrikes;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class InjectionStrikesTest extends TestCase
{
    public function testHitsAreCountedPerSenderAndChannel(): void
    {
        $strikes = new InjectionStrikes(new ArrayAdapter(), new NullLogger());

        self::assertSame(1, $strikes->record(GuardChannel::Email, 'a@example.com')->count);
        self::assertSame(2, $strikes->record(GuardChannel::Email, 'A@Example.com ')->count);
        self::assertSame(1, $strikes->record(GuardChannel::WhatsApp, 'a@example.com')->count);
        self::assertSame(1, $strikes->record(GuardChannel::Email, 'b@example.com')->count);
    }

    public function testTheLastVariantIsRemembered(): void
    {
        $strikes = new InjectionStrikes(new ArrayAdapter(), new NullLogger());
        $state = $strikes->record(GuardChannel::WhatsApp, '4917');
        $strikes->rememberVariant(GuardChannel::WhatsApp, '4917', $state, 7);

        $next = $strikes->record(GuardChannel::WhatsApp, '4917');

        self::assertSame(2, $next->count);
        self::assertSame(7, $next->lastVariant);
    }

    public function testABrokenCacheCountsEveryHitAsTheFirst(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new \RuntimeException('redis down'));

        $state = (new InjectionStrikes($cache, new NullLogger()))->record(GuardChannel::Email, 'a@example.com');

        self::assertSame(1, $state->count);
        self::assertNull($state->lastVariant);
    }
}
