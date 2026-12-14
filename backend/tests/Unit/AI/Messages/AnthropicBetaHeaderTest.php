<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\AnthropicBetaHeader;
use PHPUnit\Framework\TestCase;

final class AnthropicBetaHeaderTest extends TestCase
{
    public function testPricedBetasNeverReachTheOperatorKey(): void
    {
        self::assertSame(
            'interleaved-thinking-2025-05-14,fine-grained-tool-streaming-2025-05-14',
            AnthropicBetaHeader::forKey('interleaved-thinking-2025-05-14, context-1m-2025-08-07,fine-grained-tool-streaming-2025-05-14,Extended-Cache-TTL-2025-04-11', 'platform'),
        );
    }

    public function testAHeaderOfOnlyPricedBetasIsDropped(): void
    {
        self::assertNull(AnthropicBetaHeader::forKey('context-1m-2025-08-07', 'platform'));
        self::assertNull(AnthropicBetaHeader::forKey(' , ', 'platform'));
        self::assertNull(AnthropicBetaHeader::forKey(null, 'platform'));
    }

    public function testTheCallersOwnKeyKeepsEveryBeta(): void
    {
        self::assertSame('context-1m-2025-08-07', AnthropicBetaHeader::forKey('context-1m-2025-08-07', 'user'));
    }
}
