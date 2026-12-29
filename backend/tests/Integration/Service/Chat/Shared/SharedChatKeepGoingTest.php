<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Iam\UserDeletionService;
use App\Service\Run\RedisRunKeys;
use App\Service\Run\RunNotFound;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * "Keep going" in a chat several people write in: by somebody who may no
 * longer write, and with a run that began before the chat was shared.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatKeepGoingTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    /** A word that only the owner has seen so far. */
    private const PRIVATE_WORD = 'zqprivate';

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        $this->rememberRunningAnswers();
        $this->switchSharing();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ChatLoopConfig::GROUP, ChatLoopConfig::ENABLED, '1');
        $config->setValue(0, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_REGISTRY_ENABLED, '1');
        $this->entityManager()->flush();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAMemberGoesOnWithTheirStoppedRun(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $old = $this->stoppedRun($this->ben);

        self::assertNotNull($this->keepGoing($old, $this->ben), 'while he may write he keeps going, so a refusal below says something');
        self::assertSame('processing', $this->rows($this->chat)[1]['BSTATUS']);
    }

    /** His answer stood in the chat before he kept going. It is not the half-written one that goes with him. */
    public function testAnAnswerThatStoodStaysWhenItsPersonIsDeletedWhileARunGoesOnWithIt(): void
    {
        $this->shareChat($this->chat, $this->ben);
        self::assertNotNull($this->keepGoing($this->stoppedRun($this->ben), $this->ben));
        $this->said($this->chat, 'Half an ans', $this->ben, 'OUT')->setStatus('processing');
        $this->entityManager()->flush();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);

        $rows = $this->rows($this->chat);
        self::assertSame(['Message deleted', 'complete'], [$rows[0]['BTEXT'] ?? null, $rows[1]['BSTATUS'] ?? null]);
        self::assertStringStartsWith('The first offer is the cheapest.', $rows[1]['BTEXT']);
        self::assertCount(2, $rows, 'the half-written one goes');
    }

    /**
     * @return iterable<string, array{0: \Closure(self): void}>
     */
    public static function howTheRightEnds(): iterable
    {
        yield 'removed' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, null)];
        yield 'lowered to can use' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, 'use')];
        yield 'lowered to can view' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, 'read')];
        yield 'writing together is switched off' => [static fn (self $test) => $test->switchSharing(writingTogether: false)];
    }

    /**
     * "Keep going" writes into the chat: the answer is being worked on again,
     * and until the new run ends everybody else has to wait for it.
     */
    #[DataProvider('howTheRightEnds')]
    public function testNobodyKeepsGoingWithoutTheRightToWrite(\Closure $change): void
    {
        $this->shareChat($this->chat, $this->ben);
        $old = $this->stoppedRun($this->ben);
        $change($this);

        $new = $this->keepGoing($old, $this->ben);

        self::assertSame('complete', $this->rows($this->chat)[1]['BSTATUS'], 'his old answer is not opened again');
        self::assertNull($new, 'and no run starts for him in this chat');
    }

    public function testNobodyKeepsGoingWithTheRunOfAnother(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $cem = $this->newPerson('Cem Aksoy');
        $this->shareChat($this->chat, $cem);
        $his = $this->stoppedRun($this->ben);

        self::assertNull($this->keepGoing($his, $this->ana), 'also not the owner of the chat');
        self::assertNull($this->keepGoing($his, $cem));
        self::assertNull($this->keepGoing($his, $this->newPerson('Dora Lind')));
        self::assertSame('complete', $this->rows($this->chat)[1]['BSTATUS']);
    }

    /**
     * What a run read in her mailbox and what it was told about her project
     * stands in its transcript, not in the chat. A run that goes on in a chat
     * somebody else writes in by now takes the whole transcript along, and
     * its answer is for everybody.
     */
    public function testKeepGoingBringsNothingPrivateOfTheTimeBeforeTheChatWasShared(): void
    {
        $old = $this->stoppedRun($this->ana, [
            ['role' => 'user', 'content' => 'Compare the three offers.'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'search_mail', 'arguments' => '{"query":"offer"}']]]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'search_mail', 'content' => 'From: bank. '.self::PRIVATE_WORD.' loan'],
        ], 'You help. Board of the project: '.self::PRIVATE_WORD.' task');
        $this->shareChat($this->chat, $this->ben);

        $new = $this->keepGoing($old, $this->ana);

        self::assertNull($new, 'the run that would answer in the shared chat knows her mail and her board');
        self::assertSame('complete', $this->rows($this->chat)[1]['BSTATUS']);
    }

    /**
     * @param list<array<string, mixed>> $transcript
     */
    private function stoppedRun(User $person, array $transcript = [], string $basePrompt = 'You help.'): ChatRunState
    {
        $author = $this->ana === $person ? null : $person;
        $question = $this->said($this->chat, 'Compare the three offers.', $author, secondsAgo: 120);
        $reply = $this->said($this->chat, 'The first offer is the cheapest.', $author, 'OUT', 100);
        $id = '01JD6Q3Z8Y9X7W6V5T4S3'.str_pad((string) random_int(10, 99999), 5, '0', \STR_PAD_LEFT);
        $run = new ChatRunState($id, (int) $person->getId(), (int) $this->chat->getId(), (int) $question->getId(), 'test', 'test-model', 'en', $basePrompt, $transcript, time());
        $run->replyMessageId = (int) $reply->getId();
        $run->said = 'The first offer is the cheapest.';
        $run->shared = static::getContainer()->get(SharedChats::class)->counts($this->chat);
        $run->finish(ChatRunEnd::StoppedByUser);
        static::getContainer()->get(ChatRunStore::class)->runs()->open($run);
        $records = static::getContainer()->get(ChatRunRecords::class);
        $records->open($run, (int) $person->getId(), 'Compare the three offers.', null);
        $records->sync($run);
        $reply->setMeta(ChatRunDelivery::META, $run->runId);
        $this->entityManager()->flush();

        return $run;
    }

    /** The id of the run that goes on, or null when it was refused. */
    private function keepGoing(ChatRunState $old, User $person): ?string
    {
        try {
            return static::getContainer()->get(ChatRunContinuation::class)->start($old->runId, (int) $person->getId())->runId;
        } catch (ChatRunNotContinuable|RunNotFound) {
            return null;
        }
    }
}
