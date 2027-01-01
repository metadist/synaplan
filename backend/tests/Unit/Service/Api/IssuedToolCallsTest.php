<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Service\Api\IssuedToolCalls;
use App\Service\Infrastructure\RedisService;
use App\Tests\Support\ClockedRedis;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class IssuedToolCallsTest extends TestCase
{
    use ClockedRedis;

    private MockClock $clock;
    private IssuedToolCalls $calls;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->calls = new IssuedToolCalls($this->clockedRedis($this->clock));
    }

    public function testOnlyTheAccountThatWasGivenACallReturnsIt(): void
    {
        $this->calls->issued(7, ['call_1', 'call_2']);

        self::assertTrue($this->calls->takeReturn(7, 'call_1'));
        self::assertTrue($this->calls->takeReturn(7, 'call_2'));
        self::assertFalse($this->calls->takeReturn(8, 'call_1'));
        self::assertFalse($this->calls->takeReturn(7, 'call_3'));
    }

    /** Some models number the calls of each answer anew, such as `functions.bash:0`. */
    public function testAnIdThatIsGivenAgainStartsAfresh(): void
    {
        foreach (range(1, 20) as $answer) {
            $this->calls->issued(7, ['functions.bash:0']);
            self::assertTrue($this->calls->takeReturn(7, 'functions.bash:0'), 'answer '.$answer);
        }
    }

    /** Kilo Code and OpenCode do this to every model with Mistral in its name, whoever runs it. */
    public function testAnIdTheClientShortenedForMistralIsKnown(): void
    {
        $this->calls->issued(7, ['chatcmpl-tool-4f0c9d', 'a-1']);

        self::assertTrue($this->calls->takeReturn(7, 'chatcmplt'));
        self::assertTrue($this->calls->takeReturn(7, 'a10000000'));
        self::assertFalse($this->calls->takeReturn(7, 'chatcmpl-'));
    }

    public function testACallIsKeptForADay(): void
    {
        $this->calls->issued(7, ['call_1']);
        $this->clock->sleep(86_399);
        self::assertTrue($this->calls->takeReturn(7, 'call_1'));
        $this->clock->sleep(1);

        self::assertFalse($this->calls->takeReturn(7, 'call_1'));
    }

    public function testWithoutRedisNoCallIsKnown(): void
    {
        $calls = new IssuedToolCalls($this->createStub(RedisService::class));
        $calls->issued(7, ['call_1']);

        self::assertFalse($calls->takeReturn(7, 'call_1'));
    }
}
