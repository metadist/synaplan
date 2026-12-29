<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunCodeStop;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\ChatRunReapPolicy;
use App\Service\Chat\Loop\ChatRunRequest;
use App\Service\Chat\Loop\ChatRunStarter;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStop;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\IncognitoChatRuns;
use App\Service\Run\RunIds;
use App\Service\Run\RunNotFound;
use App\Service\Run\RunStart;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A run of an incognito session is reached only by the account that owns
 * the session, with the session's own secret, and only while the session
 * lists it. Everyone else gets "not found", the same as for no run at all.
 */
#[AllowMockObjectsWithoutExpectations]
final class IncognitoChatRunsTest extends TestCase
{
    private const USER = 7;

    private MockClock $clock;
    private MemoryRunKeys $keys;
    private ChatRunStore $store;
    private IncognitoSessions $sessions;
    private ChatRunStarter&MockObject $starter;
    private ChatRunAsking&MockObject $asking;
    private ChatFileRepository&MockObject $files;
    private ChatRunMediaWait&MockObject $media;
    private IncognitoChatRuns $runs;
    private string $session;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-14 09:00:00');
        $this->keys = new MemoryRunKeys($this->clock);
        $this->store = new ChatRunStore($this->keys, $this->clock);
        $this->sessions = new IncognitoSessions($this->keys);
        $this->starter = $this->createMock(ChatRunStarter::class);
        $this->asking = $this->createMock(ChatRunAsking::class);
        $this->files = $this->createMock(ChatFileRepository::class);
        $this->media = $this->createMock(ChatRunMediaWait::class);
        $this->runs = new IncognitoChatRuns(
            $this->store,
            $this->sessions,
            new ChatRunEvents($this->keys),
            $this->starter,
            new ChatRunStop($this->starter, $this->store, $this->createStub(ChatRunReapPolicy::class), $this->createStub(ChatRunCodeStop::class), $this->media),
            $this->asking,
            $this->files,
        );
        $this->session = $this->hash('a');
        $this->sessions->keepAlive(self::USER, $this->session);
    }

    public function testTheOwnerSeesTheRunWithItsAnswerAndFiles(): void
    {
        $state = $this->incognitoRun();
        $state->shown = [41];
        $state->finish(ChatRunEnd::Answered, 'The answer.');
        $this->store->runs()->open($state);
        $this->sessions->addFile($this->session, 41);
        $file = new File();
        $file->setUserId(self::USER);
        $file->setFileName('fox.png');
        $file->setFilePath('7/fox.png');
        $file->setFileType('png');
        $file->setFileMime('image/png');
        $file->setFileSize(1234);
        $this->files->expects(self::once())->method('findIncognito')->with(self::USER, [41], 41)->willReturn($file);

        $shown = $this->runs->show($state->runId, self::USER, $this->session);

        self::assertSame($state->runId, $shown['id']);
        self::assertNull($shown['chatId']);
        self::assertSame('completed', $shown['status']);
        self::assertSame('The answer.', $shown['answer']);
        self::assertFalse($shown['continuable']);
        self::assertSame('fox.png', $shown['files'][0]['filename']);
    }

    public function testNobodyElseReachesTheRun(): void
    {
        $state = $this->incognitoRun();
        $other = $this->hash('b');
        $this->sessions->keepAlive(self::USER, $other);

        $this->assertNotFound(fn (): array => $this->runs->show($state->runId, 8, $this->session), 'another account');
        $this->assertNotFound(fn (): array => $this->runs->show($state->runId, self::USER, $other), 'another session of the same account');
        $this->assertNotFound(fn (): array => $this->runs->show($state->runId, self::USER, 'not-a-hash'), 'no session');
        $this->assertNotFound(fn (): array => $this->runs->show('../../etc', self::USER, $this->session), 'no run id');
        $this->assertNotFound(fn (): array => $this->runs->events($state->runId, 8, $this->session, 0), 'events of another account');
        $this->assertNotFound(fn (): array => $this->runs->stop($state->runId, 8, $this->session), 'stop by another account');
        $this->assertNotFound(fn (): string => $this->runs->continue($state->runId, 8, $this->session), 'keep going by another account');
    }

    public function testAStoredChatRunIsNotReachedThroughASession(): void
    {
        // A run of a stored chat, listed in the session by mistake, stays hidden.
        $state = new ChatRunState(RunIds::newId($this->clock), self::USER, 11, 5, 'test', 'test-model', 'de', 'prompt', [['role' => 'user', 'content' => 'hi']], $this->clock->now()->getTimestamp());
        $this->store->runs()->open($state);
        $this->sessions->addRun($this->session, $state->runId);

        $this->assertNotFound(fn (): array => $this->runs->show($state->runId, self::USER, $this->session), 'a stored chat run');
    }

    public function testARunGoneWithItsSessionIsNotFound(): void
    {
        $state = $this->incognitoRun();
        $this->sessions->drop($this->session);

        $this->assertNotFound(fn (): array => $this->runs->show($state->runId, self::USER, $this->session), 'a dropped session');
    }

    /** The run that goes on keeps "Use saved memories and knowledge" as the chat had it. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOnlyTheLatestStoppedRunMayKeepGoing(bool $savedContext): void
    {
        $first = $this->incognitoRun();
        $first->finish(ChatRunEnd::StoppedByUser);
        $this->store->runs()->open($first);
        $this->clock->sleep(1);
        $second = $this->incognitoRun(static function (ChatRunState $run) use ($savedContext): void {
            $run->savedContext = $savedContext;
            $run->thinking = ['reasoning' => true, 'reasoning_effort' => 'high'];
        });
        $second->finish(ChatRunEnd::StoppedByUser);
        $this->store->runs()->open($second);
        $this->starter->expects(self::once())->method('start')
            ->with(self::callback(fn (ChatRunRequest $request): bool => 0 === $request->chatId && $this->session === $request->prompt->incognito?->session
                && $savedContext === $request->prompt->incognito->savedContext && $request->continues?->runId === $second->runId
                && ['reasoning' => true, 'reasoning_effort' => 'high'] === $request->prompt->limits->thinking))
            ->willReturn(new RunStart('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', true));

        self::assertFalse($this->runs->show($first->runId, self::USER, $this->session)['continuable']);
        self::assertTrue($this->runs->show($second->runId, self::USER, $this->session)['continuable']);

        try {
            $this->runs->continue($first->runId, self::USER, $this->session);
            self::fail('an earlier run cannot go on');
        } catch (ChatRunNotContinuable) {
        }

        self::assertSame('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', $this->runs->continue($second->runId, self::USER, $this->session));
    }

    public function testAnAnsweredRunCannotKeepGoing(): void
    {
        $state = $this->incognitoRun();
        $state->finish(ChatRunEnd::Answered, 'Done.');
        $this->store->runs()->open($state);
        $this->starter->expects(self::never())->method('start');

        $this->expectException(ChatRunNotContinuable::class);
        $this->runs->continue($state->runId, self::USER, $this->session);
    }

    public function testAnswersGoToTheRunOnlyForItsOwner(): void
    {
        $state = $this->incognitoRun();
        $this->asking->expects(self::once())->method('answerChecked')->with($state->runId, [['id' => 'q', 'option' => 0]]);

        $this->runs->answer($state->runId, self::USER, $this->session, [['id' => 'q', 'option' => 0]]);
        $this->assertNotFound(fn () => $this->runs->answer($state->runId, 8, $this->session, []), 'answers of another account');
    }

    public function testStopAsksTheRunToStop(): void
    {
        $state = $this->incognitoRun();
        $this->starter->expects(self::once())->method('stop')->with($state->runId);
        $this->media->expects(self::once())->method('cancelOpen')->with(self::callback(static fn (ChatRunState $stopped): bool => $stopped->runId === $state->runId));

        self::assertSame(['status' => 'running', 'stopping' => true], $this->runs->stop($state->runId, self::USER, $this->session));
    }

    public function testARunAskedToStopShowsAsStoppingUntilItEnds(): void
    {
        $this->files->method('findIncognito')->willReturn(null);
        $state = $this->incognitoRun();
        self::assertFalse($this->runs->show($state->runId, self::USER, $this->session)['stopping']);

        $this->store->runs()->requestCancel($state->runId);
        self::assertTrue($this->runs->show($state->runId, self::USER, $this->session)['stopping'], 'A page loaded while the run stops shows it stopping.');

        $ended = $this->incognitoRun(static fn (ChatRunState $run) => $run->finish(ChatRunEnd::StoppedByUser, ''));
        $this->store->runs()->requestCancel($ended->runId);
        self::assertFalse($this->runs->show($ended->runId, self::USER, $this->session)['stopping'], 'A run that ended is not stopping any more.');
    }

    /** @param (\Closure(ChatRunState): mixed)|null $before what happens to the run before it is stored */
    private function incognitoRun(?\Closure $before = null): ChatRunState
    {
        $state = new ChatRunState(RunIds::newId($this->clock), self::USER, 0, null, 'test', 'test-model', 'de', 'prompt', [['role' => 'user', 'content' => 'hi']], $this->clock->now()->getTimestamp());
        $state->incognito = $this->session;
        if (null !== $before) {
            $before($state);
        }
        $this->store->runs()->open($state);
        $this->sessions->addRun($this->session, $state->runId);

        return $state;
    }

    private function hash(string $char): string
    {
        $secret = IncognitoSecret::fromHeader(str_repeat($char, 43));
        self::assertNotNull($secret);

        return $secret->hash;
    }

    private function assertNotFound(\Closure $call, string $who): void
    {
        try {
            $call();
            self::fail($who.' reached the run');
        } catch (RunNotFound) {
            $this->addToAssertionCount(1);
        }
    }
}
