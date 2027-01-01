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
        $this->calls->issued(7, 'parser', ['call_1', 'call_2']);

        self::assertTrue($this->calls->takeReturns(7, 'parser', ['call_1']));
        self::assertTrue($this->calls->takeReturns(7, 'parser', ['call_2']));
        self::assertFalse($this->calls->takeReturns(8, 'parser', ['call_1']));
        self::assertFalse($this->calls->takeReturns(7, 'parser', ['call_3']));
    }

    public function testACallIsKnownInItsConversationAlone(): void
    {
        $this->calls->issued(7, 'parser', ['chatcmpl-tool-4f0c9d']);

        self::assertFalse($this->calls->takeReturns(7, 'website', ['chatcmpl-tool-4f0c9d']));
        self::assertFalse($this->calls->takeReturns(7, 'website', ['chatcmplt']));
        self::assertTrue($this->calls->takeReturns(7, 'parser', ['chatcmpl-tool-4f0c9d']));
        self::assertTrue($this->calls->takeReturns(7, 'parser', ['chatcmplt']));
    }

    /** Some models number the calls of each answer anew, such as `functions.bash:0`. */
    public function testAnIdThatIsGivenAgainStartsAfresh(): void
    {
        foreach (range(1, 20) as $answer) {
            $this->calls->issued(7, 'parser', ['functions.bash:0']);
            self::assertTrue($this->calls->takeReturns(7, 'parser', ['functions.bash:0']), 'answer '.$answer);
        }
    }

    /** Kilo Code and OpenCode do this to every model with Mistral in its name, whoever runs it. */
    public function testAnIdTheClientShortenedForMistralIsKnown(): void
    {
        $this->calls->issued(7, 'parser', ['chatcmpl-tool-4f0c9d', 'a-1']);

        self::assertTrue($this->calls->takeReturns(7, 'parser', ['chatcmplt']));
        self::assertTrue($this->calls->takeReturns(7, 'parser', ['a10000000']));
        self::assertFalse($this->calls->takeReturns(7, 'parser', ['chatcmpl-']));
    }

    /** The client sends one spelling; a caller who sends both must not get twice as many steps. */
    public function testBothSpellingsOfAnIdShareOneCount(): void
    {
        $this->calls->issued(7, 'parser', ['chatcmpl-tool-4f0c9d']);

        $taken = array_map(fn (int $n): bool => $this->calls->takeReturns(7, 'parser', [0 === $n % 2 ? 'chatcmpl-tool-4f0c9d' : 'chatcmplt']), range(1, 8));

        self::assertSame([true, true, true, true, true, true, false, false], $taken);
    }

    /** The results of one answer come back together, and one that was made up spoils the rest. */
    public function testResultsCountTogether(): void
    {
        $this->calls->issued(7, 'parser', ['call_1', 'call_2']);

        self::assertFalse($this->calls->takeReturns(7, 'parser', ['call_9', 'call_2']));
        self::assertFalse($this->calls->takeReturns(7, 'parser', []));
        $taken = array_map(fn (): bool => $this->calls->takeReturns(7, 'parser', ['call_1', 'call_2']), range(1, 7));

        self::assertSame([true, true, true, true, true, true, false], $taken, 'the refused attempt took nothing');
    }

    /** One call came back too often. The others must not lose a return to a request that is refused. */
    public function testARefusedRequestTakesNothing(): void
    {
        $this->calls->issued(7, 'parser', ['call_1', 'call_2', 'call_3']);
        foreach (range(1, 6) as $ignored) {
            self::assertTrue($this->calls->takeReturns(7, 'parser', ['call_1']));
        }

        foreach ([['call_1', 'call_2'], ['call_2', 'call_1'], ['call_3', 'call_2', 'call_1']] as $batch) {
            self::assertFalse($this->calls->takeReturns(7, 'parser', $batch));
        }

        $taken = array_map(fn (): bool => $this->calls->takeReturns(7, 'parser', ['call_2', 'call_3']), range(1, 7));
        self::assertSame([true, true, true, true, true, true, false], $taken);
    }

    /** An id that is its own short form leads to itself. */
    public function testAnIdOfNineLettersIsKnown(): void
    {
        $this->calls->issued(7, 'parser', ['a1b2c3d4e']);

        $taken = array_map(fn (): bool => $this->calls->takeReturns(7, 'parser', ['a1b2c3d4e']), range(1, 7));

        self::assertSame([true, true, true, true, true, true, false], $taken);
    }

    public function testACallIsKeptForADay(): void
    {
        $this->calls->issued(7, 'parser', ['call_1']);
        $this->clock->sleep(86_399);
        self::assertTrue($this->calls->takeReturns(7, 'parser', ['call_1']));
        $this->clock->sleep(1);

        self::assertFalse($this->calls->takeReturns(7, 'parser', ['call_1']));
    }

    public function testWithoutRedisNoCallIsKnown(): void
    {
        $calls = new IssuedToolCalls($this->createStub(RedisService::class));
        $calls->issued(7, 'parser', ['call_1']);

        self::assertFalse($calls->takeReturns(7, 'parser', ['call_1']));
    }
}
