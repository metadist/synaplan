<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\AI\Service\AiFacade;
use App\AI\Service\SpeechStreamUsage;
use App\Entity\User;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Media\ReadAloud;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

/**
 * The read-aloud of the web chat (#4138): every request is admitted before
 * the provider is called, and leaves one usage row when its audio has run.
 */
final class ReadAloudTest extends TestCase
{
    private const TEXT = 'Guten Morgen zusammen.';

    /** @var list<array{string, array<string, mixed>}> the usage rows, as [action, metadata] */
    private array $rows = [];

    protected function setUp(): void
    {
        LegacyUsageWriter::bind(null);
    }

    public function testARequestLeavesOneRowWhenItsAudioHasRun(): void
    {
        $readAloud = new ReadAloud($this->facadeThatSpeaks(), $this->limits(), new NullLogger());

        $result = $readAloud->open($this->user(), self::TEXT, 'de', ['voice' => 'nova']);

        self::assertSame('audio/wav', $result['contentType']);
        self::assertSame('google', $result['provider']);
        self::assertSame([], $this->rows, 'Nothing is spoken before the response is read.');
        self::assertSame(['first', 'second'], iterator_to_array($result['generator'], false));
        self::assertSame([['READ_ALOUD', [
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => 451,
            'media_usage' => ['characters' => 22],
        ]]], $this->rows);
    }

    /** The row is not an `AUDIOS` row: a plan allows 3 or 20 of those, one answer has more sentences. */
    public function testTheAllowanceOfStoredAudiosIsNotAsked(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects(self::once())->method('checkLimit')->with(self::anything(), 'READ_ALOUD')->willReturn(['allowed' => true]);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $limits->method('recordUsage')->willReturn(new RecordedUsage('0.000000', '0.000000', 0, 0, 0));

        $result = new ReadAloud($this->facadeThatSpeaks(), $limits, new NullLogger())->open($this->user(), self::TEXT, 'de', []);

        self::assertCount(2, iterator_to_array($result['generator'], false));
    }

    public function testAListenerWhoLeavesBeforeTheEndLeavesNoRow(): void
    {
        $readAloud = new ReadAloud($this->facadeThatSpeaks(), $this->limits(), new NullLogger());

        $audio = $readAloud->open($this->user(), self::TEXT, 'de', [])['generator'];
        self::assertSame('first', $audio->current());
        unset($audio);

        self::assertSame([], $this->rows);
    }

    public function testAnAccountAtItsLimitIsRefusedBeforeTheProviderIsCalled(): void
    {
        $facade = $this->createMock(AiFacade::class);
        $facade->expects(self::never())->method('synthesizeStream');
        $limits = $this->limits(['allowed' => false, 'used' => 200, 'limit' => 200, 'reset_at' => 1_798_000_000]);

        try {
            new ReadAloud($facade, $limits, new NullLogger())->open($this->user(), self::TEXT, 'de', []);
            self::fail('A request over the limit must be refused.');
        } catch (RateLimitExceededException $refusal) {
            self::assertSame('Rate limit exceeded for READ_ALOUD. Used: 200/200', $refusal->getMessage());
            self::assertSame(1_798_000_000, $refusal->resetAt);
            self::assertSame([], $this->rows);
        }
    }

    public function testAnAccountWithoutBudgetIsRefusedBeforeTheProviderIsCalled(): void
    {
        $facade = $this->createMock(AiFacade::class);
        $facade->expects(self::never())->method('synthesizeStream');

        $this->expectException(BudgetExhaustedException::class);

        new ReadAloud($facade, $this->limits(budgetLeft: false), new NullLogger())->open($this->user(), self::TEXT, 'de', []);
    }

    public function testARowThatCannotBeWrittenDoesNotBreakTheAudio(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn(['allowed' => true]);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $limits->method('recordUsage')->willThrowException(new \RuntimeException('database is gone'));
        $logged = new \ArrayObject();
        $logger = new class($logged) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $logged */
            public function __construct(private readonly \ArrayObject $logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged->append($level.': '.$message.' ('.($context['error'] ?? '').')');
            }
        };

        $result = new ReadAloud($this->facadeThatSpeaks(), $limits, $logger)->open($this->user(), self::TEXT, 'de', []);

        self::assertSame(['first', 'second'], iterator_to_array($result['generator'], false));
        self::assertSame(['error: Read-aloud usage was not recorded (database is gone)'], $logged->getArrayCopy());
    }

    private function facadeThatSpeaks(): AiFacade&MockObject
    {
        $facade = $this->createMock(AiFacade::class);
        $facade->expects(self::once())->method('synthesizeStream')
            ->with(self::TEXT, 'de', 7, self::anything())
            ->willReturn([
                'generator' => (static function (): \Generator {
                    yield 'first';
                    yield 'second';
                })(),
                'usage' => new SpeechStreamUsage('google', 'gemini-3.8-flash-tts', 451, mb_strlen(self::TEXT)),
                'contentType' => 'audio/wav',
                'provider' => 'google',
                'supportsStreaming' => true,
            ]);

        return $facade;
    }

    /**
     * @param array<string, mixed> $limit what the check of the action's limit answers
     */
    private function limits(array $limit = ['allowed' => true], bool $budgetLeft = true): RateLimitService
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn($limit);
        $limits->method('checkCostBudget')->willReturn(['allowed' => $budgetLeft]);
        $limits->method('recordUsage')->willReturnCallback(function (User $user, string $action, array $metadata): RecordedUsage {
            $this->rows[] = [$action, $metadata];

            return new RecordedUsage('0.002270', '0.002497', 40, 250, 290);
        });

        return $limits;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }
}
