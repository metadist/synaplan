<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Service\Http\LimitWindow;
use App\Service\Widget\WidgetConnectionLimit;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class WidgetConnectionLimitTest extends TestCase
{
    public function testAConnectionGetsAsManyMessagesAsTheWindowHoldsOverAllWidgets(): void
    {
        $limit = new WidgetConnectionLimit(self::window(2), new NullLogger());

        self::assertNull($limit->refusal('wdg_1', self::from('203.0.113.9')));
        self::assertNull($limit->refusal('wdg_2', self::from('203.0.113.9')));
        $refusal = $limit->refusal('wdg_3', self::from('203.0.113.9'));

        self::assertNotNull($refusal);
        self::assertSame('Rate limit exceeded', $refusal['error']);
        self::assertSame(WidgetConnectionLimit::REASON, $refusal['reason']);
        self::assertSame(0, $refusal['remaining']);
        self::assertGreaterThanOrEqual(1, $refusal['retryAfter']);
        self::assertLessThanOrEqual(61, $refusal['retryAfter']);
        self::assertNull($limit->refusal('wdg_1', self::from('203.0.113.10')), 'Another connection is not held up');
    }

    public function testAnIpv6NetworkIsOneConnection(): void
    {
        $limit = new WidgetConnectionLimit(self::window(1), new NullLogger());

        self::assertNull($limit->refusal('wdg_1', self::from('2001:db8:12:34::1')));

        self::assertNotNull($limit->refusal('wdg_1', self::from('2001:db8:12:34:ffff::2')));
        self::assertNull($limit->refusal('wdg_1', self::from('2001:db8:12:35::1')));
    }

    public function testARefusalIsInTheLogWithTheSettingsName(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('per-connection limit'),
            ['widget_id' => 'wdg_1', 'ip' => '203.0.113.9', 'setting' => 'WIDGET_MESSAGE_IP_LIMIT'],
        );
        $limit = new WidgetConnectionLimit(self::window(1), $logger);

        $limit->refusal('wdg_1', self::from('203.0.113.9'));
        $limit->refusal('wdg_1', self::from('203.0.113.9'));
    }

    public function testASizeOfZeroRefusesNobody(): void
    {
        $limit = new WidgetConnectionLimit(self::window(0), new NullLogger());

        for ($i = 0; $i < 300; ++$i) {
            self::assertNull($limit->refusal('wdg_1', self::from('203.0.113.9')));
        }
    }

    private static function window(int $size): LimitWindow
    {
        return new LimitWindow(
            new RateLimiterFactory(['id' => 'widget_message_ip', 'policy' => 'sliding_window', 'limit' => max(1, $size), 'interval' => '1 minute'], new InMemoryStorage()),
            $size,
        );
    }

    private static function from(string $address): Request
    {
        return Request::create('/api/v1/widget/wdg_1/message', 'POST', [], [], [], ['REMOTE_ADDR' => $address]);
    }
}
