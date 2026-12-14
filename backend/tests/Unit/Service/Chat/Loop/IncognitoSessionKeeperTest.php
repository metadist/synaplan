<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\File;
use App\Message\ForgetIncognitoSession;
use App\Repository\FileRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\IncognitoSessionKeeper;
use App\Service\File\FileGroupDeletionService;
use App\Service\Run\RunIds;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Leaving an incognito chat deletes all of it: the runs in Redis, the files
 * with their bytes and versions, and the session. A closing tab waits for a
 * reload first; a file the account keeps is never touched.
 */
#[AllowMockObjectsWithoutExpectations]
final class IncognitoSessionKeeperTest extends TestCase
{
    private const USER = 7;

    private MockClock $clock;
    private MemoryRunKeys $keys;
    private ChatRunStore $store;
    private IncognitoSessions $sessions;
    private FileRepository&MockObject $files;
    private FileGroupDeletionService&MockObject $deleter;
    private ChatRunMediaWait&MockObject $media;

    /** @var list<Envelope> */
    private array $dispatched = [];

    /** @var array<int, File> */
    private array $rows = [];
    private IncognitoSessionKeeper $keeper;
    private string $session;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-14 09:00:00');
        $this->keys = new MemoryRunKeys($this->clock);
        $this->store = new ChatRunStore($this->keys, $this->clock);
        $this->sessions = new IncognitoSessions($this->keys);
        $this->files = $this->createMock(FileRepository::class);
        $this->files->method('find')->willReturnCallback(fn (mixed $id): ?File => $this->rows[(int) $id] ?? null);
        $this->deleter = $this->createMock(FileGroupDeletionService::class);
        $this->media = $this->createMock(ChatRunMediaWait::class);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            $envelope = new Envelope($message, $stamps);
            $this->dispatched[] = $envelope;

            return $envelope;
        });
        $this->keeper = new IncognitoSessionKeeper($this->sessions, $this->store, $this->media, $this->files, $this->deleter, $bus, $this->clock, new NullLogger());
        $secret = IncognitoSecret::fromHeader(str_repeat('a', 43));
        self::assertNotNull($secret);
        $this->session = $secret->hash;
    }

    public function testASignOfLifeKeepsTheRunsAndFilesAlive(): void
    {
        self::assertTrue($this->keeper->touch(self::USER, $this->session));
        $state = $this->incognitoRun();
        $file = $this->file(41, true);
        $this->sessions->addFile($this->session, 41);
        $this->files->expects(self::once())->method('flush');
        $this->clock->sleep(1200);

        self::assertTrue($this->keeper->touch(self::USER, $this->session));

        self::assertSame($this->clock->now()->getTimestamp() + IncognitoSessions::LIFETIME_SECONDS, $file->getExpiresAt());
        $this->clock->sleep(1200);
        self::assertNotNull($this->store->load($state->runId), 'the run lives as long as the session');
        self::assertFalse($this->keeper->touch(8, $this->session), 'another account holds no session of this one');
    }

    public function testATabThatComesBackFindsOnlyASessionThatStillLives(): void
    {
        self::assertFalse($this->keeper->touch(self::USER, $this->session, [], true), 'a session that never was is not opened by a returning tab');
        self::assertTrue($this->keeper->touch(self::USER, $this->session));
        self::assertTrue($this->keeper->touch(self::USER, $this->session, [], true));

        $this->keeper->leave(self::USER, $this->session, true);

        self::assertFalse($this->keeper->touch(self::USER, $this->session, [], true), 'an ended session stays ended');
        self::assertFalse($this->sessions->owns(self::USER, $this->session));
    }

    public function testATabBringsItsOwnShortLivedFilesIntoTheSessionAndNothingElse(): void
    {
        $this->file(51, true);
        $this->file(52, false);
        $foreign = $this->file(53, true);
        $foreign->setUserId(self::USER + 1);

        self::assertTrue($this->keeper->touch(self::USER, $this->session, [51, 52, 53, 54]));

        self::assertSame([51], $this->sessions->files($this->session), 'a kept file, another account\'s file and an unknown id stay out');
        $this->deleter->expects(self::once())->method('deleteFile')->with(self::USER, self::callback(static fn (File $file): bool => 51 === $file->getId()));
        $this->keeper->leave(self::USER, $this->session, true);
    }

    public function testAClosingTabTakesTheFilesItNamesWithIt(): void
    {
        $this->keeper->touch(self::USER, $this->session);
        $this->file(61, true);
        $this->file(62, false);

        // The tab closed before its next sign of life: the leave itself names the files.
        $this->keeper->leave(self::USER, $this->session, false, [61, 62]);

        self::assertSame([61], $this->sessions->files($this->session), 'a kept file stays out');
        $message = $this->dispatched[0]->getMessage();
        self::assertInstanceOf(ForgetIncognitoSession::class, $message);
        $this->deleter->expects(self::once())->method('deleteFile')->with(self::USER, self::callback(static fn (File $file): bool => 61 === $file->getId()));
        $this->keeper->forget($message->userId, $message->session, $message->token);
    }

    public function testLeavingDeletesEverythingTheSessionMade(): void
    {
        $this->keeper->touch(self::USER, $this->session);
        $state = $this->incognitoRun();
        $state->made = [41];
        $state->shown = [42, 43];
        $this->store->runs()->open($state);
        $this->sessions->addFile($this->session, 44);
        $startKey = $this->store->runs()->keyspace()->idempotency(self::USER, 'chat-incognito-track1');
        $this->keys->set($startKey, $state->runId, IncognitoSessions::LIFETIME_SECONDS);
        $this->sessions->addStart($this->session, $state->runId, 'chat-incognito-track1');
        $made = $this->file(41, true);
        $shown = $this->file(42, true);
        $this->file(43, false);
        $upload = $this->file(44, true);
        $deleted = [];
        $this->deleter->method('deleteFile')->willReturnCallback(function (int $userId, File $file) use (&$deleted): void {
            self::assertSame(self::USER, $userId);
            $deleted[] = $file;
        });
        $this->media->expects(self::once())->method('cancelOpen');

        $this->keeper->leave(self::USER, $this->session, true);

        self::assertEqualsCanonicalizing([$made, $shown, $upload], $deleted, 'a file the account keeps (43) stays');
        self::assertNull($this->store->load($state->runId));
        // Only the stop flag stays, so a unit still in flight ends; it holds no content and runs out within the hour.
        self::assertSame(['run:cancel:'.$state->runId], $this->keys->keys(), 'nothing of the session is left in Redis, not even its start key');
        self::assertGreaterThan(0, $this->keys->ttlMs('run:cancel:'.$state->runId));
        self::assertLessThanOrEqual(3_600_000, $this->keys->ttlMs('run:cancel:'.$state->runId));
    }

    public function testAnotherAccountCannotEndTheSession(): void
    {
        $this->keeper->touch(self::USER, $this->session);
        $state = $this->incognitoRun();
        $this->deleter->expects(self::never())->method('deleteFile');

        $this->keeper->leave(8, $this->session, true);
        $this->keeper->forget(8, $this->session);

        self::assertNotNull($this->store->load($state->runId));
        self::assertTrue($this->sessions->owns(self::USER, $this->session));
        self::assertSame([], $this->dispatched);
    }

    public function testAClosingTabIsForgottenOnlyWhenItDoesNotComeBack(): void
    {
        $this->keeper->touch(self::USER, $this->session);
        $state = $this->incognitoRun();

        $this->keeper->leave(self::USER, $this->session, false);

        self::assertCount(1, $this->dispatched);
        $message = $this->dispatched[0]->getMessage();
        self::assertInstanceOf(ForgetIncognitoSession::class, $message);
        self::assertSame(IncognitoSessions::LEAVE_SECONDS * 1000, $this->dispatched[0]->last(DelayStamp::class)?->getDelay());
        self::assertNotNull($this->store->load($state->runId), 'nothing is deleted before the delay');

        // The tab reloads: its sign of life calls the leave back.
        $this->keeper->touch(self::USER, $this->session);
        $this->keeper->forget($message->userId, $message->session, $message->token);

        self::assertNotNull($this->store->load($state->runId));

        // The tab closes for good.
        $this->keeper->leave(self::USER, $this->session, false);
        $last = $this->dispatched[1]->getMessage();
        self::assertInstanceOf(ForgetIncognitoSession::class, $last);
        $this->keeper->forget($last->userId, $last->session, $last->token);

        self::assertNull($this->store->load($state->runId));
        self::assertFalse($this->sessions->owns(self::USER, $this->session));
    }

    public function testAFileThatCannotBeDeletedDoesNotStopTheRest(): void
    {
        $this->keeper->touch(self::USER, $this->session);
        $this->sessions->addFile($this->session, 41);
        $this->sessions->addFile($this->session, 42);
        $this->file(41, true);
        $this->file(42, true);
        $this->deleter->expects(self::exactly(2))->method('deleteFile')->willThrowException(new \RuntimeException('disk'));

        $this->keeper->leave(self::USER, $this->session, true);

        self::assertFalse($this->sessions->owns(self::USER, $this->session));
    }

    private function incognitoRun(): ChatRunState
    {
        $state = new ChatRunState(RunIds::newId($this->clock), self::USER, 0, null, 'test', 'test-model', 'de', 'prompt', [['role' => 'user', 'content' => 'hi']], $this->clock->now()->getTimestamp());
        $state->incognito = $this->session;
        $this->store->runs()->open($state);
        $this->sessions->addRun($this->session, $state->runId);

        return $state;
    }

    private function file(int $id, bool $ephemeral): File
    {
        $file = $this->createPartialMock(File::class, ['getId']);
        $file->method('getId')->willReturn($id);
        $file->setUserId(self::USER);
        $file->setEphemeral($ephemeral);
        $this->rows[$id] = $file;

        return $file;
    }
}
