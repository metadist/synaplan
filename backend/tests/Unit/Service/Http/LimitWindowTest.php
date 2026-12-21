<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\LimitWindow;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class LimitWindowTest extends TestCase
{
    public function testTheWindowTakesAsManyAsItsSizeAndThenSaysHowLongToWait(): void
    {
        $window = self::window(3);

        self::assertNull($window->take('a'));
        self::assertNull($window->take('a'));
        self::assertFalse($window->isFull('a'));
        self::assertNull($window->take('a'));
        self::assertTrue($window->isFull('a'));

        $wait = $window->take('a');
        self::assertNotNull($wait);
        self::assertGreaterThanOrEqual(1, $wait);
        self::assertLessThanOrEqual(61, $wait, 'The end of a one-minute window, rounded up to a whole second');
    }

    public function testLookingCountsNothing(): void
    {
        $window = self::window(1);

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($window->isFull('a'));
        }
        self::assertNull($window->take('a'));
        self::assertTrue($window->isFull('a'));
    }

    public function testKeysAreApart(): void
    {
        $window = self::window(1);

        self::assertNull($window->take('a'));
        self::assertNotNull($window->take('a'));
        self::assertFalse($window->isFull('b'));
        self::assertNull($window->take('b'));
    }

    public function testASizeOfZeroSwitchesTheWindowOffWithoutAskingTheLimiter(): void
    {
        // The framework's limiter refuses to exist with a size below 1.
        $limiter = $this->createMock(RateLimiterFactoryInterface::class);
        $limiter->expects(self::never())->method('create');

        foreach ([0, -1] as $size) {
            $window = new LimitWindow($limiter, $size);
            for ($i = 0; $i < 50; ++$i) {
                self::assertNull($window->take('a'));
            }
            self::assertFalse($window->isFull('a'));
        }
    }

    private static function window(int $size): LimitWindow
    {
        $limiter = new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => $size, 'interval' => '1 minute'], new InMemoryStorage());

        return new LimitWindow($limiter, $size);
    }
}
