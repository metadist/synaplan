<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Repository\ConfigRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopScopes;
use App\Service\Chat\Loop\ChatRunAccount;
use App\Service\Chat\Loop\ChatRunConversationSearch;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunIncognitoTools;
use App\Service\Chat\Loop\ChatRunProjectNotes;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunSends;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunToolbox;
use App\Service\Chat\Loop\ChatRunWorld;
use App\Service\Chat\Loop\ConnectedToolCatalog;
use App\Service\Chat\Loop\RegistryChatRunToolbox;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Iam\UserDeletionService;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use App\Service\Run\RedisRunKeys;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A run in the background, started from a chat several people write in. It
 * works for the person who asked, in a chat that lies in someone else's
 * account, and it looks up at every step whether that person may still write.
 *
 * Gate G10, Gate G24: no app, no mailbox and no library of anyone in it.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatRunTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    /** What a run in a shared chat may use at most. */
    private const ALLOWED = [...ChatRunIncognitoTools::NAMES, KnowledgeSearchTool::NAME, ChatRunConversationSearch::NAME];

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        $this->switchSharing();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ChatLoopConfig::GROUP, ChatLoopConfig::ENABLED, '1');
        $config->setValue(0, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_REGISTRY_ENABLED, '1');
        $this->entityManager()->flush();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben);
    }

    public function testAWritersTurnMayBecomeARun(): void
    {
        $scope = $this->scopeFor($this->said($this->chat, 'Compare the three offers.', $this->ben), $this->ben);

        self::assertInstanceOf(ChatRunScope::class, $scope);
        self::assertSame($this->ben->getId(), $scope->user->getId(), 'the run works for the person who asked and is paid by them');
        self::assertSame((int) $this->chat->getId(), $scope->chatId());
        self::assertTrue($scope->shared, 'which the run remembers');
        self::assertSame($this->kitchen->getGroupKey(), $scope->project?->groupKey, 'with the files of the project the chat belongs to');
    }

    public function testNobodyElsesTurnBecomesARun(): void
    {
        $question = $this->said($this->chat, 'Compare the three offers.', $this->ben);
        $stranger = $this->newPerson('Cem Aksoy');

        self::assertNull($this->scopeFor($question, $stranger));
        $this->shareChat($this->chat, $this->ben, 'use');
        self::assertNull($this->scopeFor($question, $this->ben), 'lowered to "Can use"');
        $this->shareChat($this->chat, $this->ben, null);
        self::assertNull($this->scopeFor($question, $this->ben), 'removed');
    }

    public function testARunGoesOnWhileItsPersonMayWrite(): void
    {
        $scope = $this->resolve($this->runOf($this->ben));

        self::assertInstanceOf(ChatRunScope::class, $scope);
        self::assertSame($this->ben->getId(), $scope->user->getId());
        self::assertSame($this->kitchen->getGroupKey(), $scope->project?->groupKey);
    }

    /**
     * @return iterable<string, array{\Closure(self): void}>
     */
    public static function whatEndsARun(): iterable
    {
        yield 'the share is taken back' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, null)];
        yield 'the share is lowered' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, 'use')];
        yield 'writing together is switched off' => [static fn (self $test) => $test->switchSharing(writingTogether: false)];
        yield 'sharing is switched off' => [static fn (self $test) => $test->switchSharing(sharing: false)];
        yield 'the chat leaves the project' => [static function (self $test): void {
            $test->chat->setProjectId(null);
            $test->entityManager()->flush();
        }];
    }

    #[DataProvider('whatEndsARun')]
    public function testARunEndsAtItsNextStepWhenItsPersonMayNoLongerWrite(\Closure $change): void
    {
        $run = $this->runOf($this->ben);
        $change($this);

        self::assertSame(ChatRunEnd::StoppedByUser, $this->resolve($run));
    }

    /** The worker holds the share it read a minute ago; the owner lowers it in a request of her own. */
    public function testARunSeesARightThatWasLoweredElsewhere(): void
    {
        $run = $this->runOf($this->ben);
        self::assertInstanceOf(ChatRunScope::class, $this->resolve($run));

        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE BSHARES SET BPERMISSION = 'use' WHERE BRESOURCEKIND = 'conversation' AND BRESOURCEID = ?",
            [(string) $this->chat->getId()],
        );

        self::assertSame(ChatRunEnd::StoppedByUser, $this->resolve($run));
    }

    /** What it read so far was for her alone: her mail, her calendar, the board of her project. */
    public function testARunBegunAloneEndsWhenSomebodyElseComesIn(): void
    {
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $run = $this->runOf($this->ana);
        self::assertInstanceOf(ChatRunScope::class, $this->resolve($run));

        $this->shareChat($this->chat, $this->ben, 'use');
        self::assertInstanceOf(ChatRunScope::class, $this->resolve($run), 'who only reads the chat does not change what an answer may use');
        $this->shareChat($this->chat, $this->ben);

        self::assertSame(ChatRunEnd::ChatShared, $this->resolve($run));
        self::assertInstanceOf(ChatRunScope::class, $this->resolve($this->runOf($this->ana)), 'the next one starts with the rules of a shared chat');
    }

    /** The worker holds the share it read a minute ago; the owner raises it to "Can write" in a request of her own. */
    public function testARunBegunAloneSeesARightThatWasRaisedElsewhere(): void
    {
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben, 'use');
        $run = $this->runOf($this->ana);
        self::assertInstanceOf(ChatRunScope::class, $this->resolve($run));

        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE BSHARES SET BPERMISSION = 'edit' WHERE BRESOURCEKIND = 'conversation' AND BRESOURCEID = ?",
            [(string) $this->chat->getId()],
        );

        self::assertSame(ChatRunEnd::ChatShared, $this->resolve($run));
    }

    /** Until a run ends, only its person has seen what it said. */
    public function testARunBegunAloneLeavesNothingOfWhatItSaid(): void
    {
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $question = $this->said($this->chat, 'Compare the offers in my mail.');
        $reply = $this->said($this->chat, '', null, 'OUT')->setStatus('processing');
        $this->entityManager()->flush();
        $run = $this->runOf($this->ana, $question);
        $run->replyMessageId = (int) $reply->getId();
        $run->said = 'Your bank writes that the loan is open.';
        $this->shareChat($this->chat, $this->ben);
        $end = $this->resolve($run);
        self::assertInstanceOf(ChatRunEnd::class, $end);
        $run->finish($end);

        static::getContainer()->get(ChatRunDelivery::class)->deliver($run);

        $sentence = ChatRunEnd::ChatShared->sentence('en');
        self::assertSame([['complete', 'Compare the offers in my mail.'], ['complete', $sentence]], array_map(
            static fn (array $row): array => [$row['BSTATUS'], $row['BTEXT']],
            $this->rows($this->chat),
        ));
        self::assertSame("\n\n".$sentence, ChatRunDelivery::rest($run), 'her own stream goes on below what it showed');
    }

    public function testTheOwnersRunGoesOnWhateverTheSharesSay(): void
    {
        $run = $this->runOf($this->ana);
        $this->shareChat($this->chat, $this->ben, null);
        $this->switchSharing(sharing: false, writingTogether: false);

        self::assertInstanceOf(ChatRunScope::class, $this->resolve($run));
    }

    public function testARunInADeletedChatEnds(): void
    {
        $run = $this->runOf($this->ben);
        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->ana->getId(), $this->chat);

        self::assertSame(ChatRunEnd::ChatGone, $this->resolve($run));
    }

    /** What the AI already answered stays when an account goes. An answer it was still writing does not. */
    public function testARunOfADeletedAccountPostsNothing(): void
    {
        $question = $this->said($this->chat, 'My number is 555. Compare the offers.', $this->ben)->setStatus('processing');
        $reply = $this->said($this->chat, 'I will compare them.', $this->ben, 'OUT')->setStatus('processing');
        $reply->setMeta(ChatRunDelivery::META, 'run');
        $this->entityManager()->flush();
        $run = $this->runOf($this->ben, $question);
        $run->replyMessageId = (int) $reply->getId();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        $end = $this->resolve($run);
        self::assertSame(ChatRunEnd::AccountGone, $end);
        $run->finish($end);
        static::getContainer()->get(ChatRunDelivery::class)->deliver($run);

        self::assertSame([['IN', 'unanswered', 'Message deleted']], array_map(
            static fn (array $row): array => [$row['BDIRECT'], $row['BSTATUS'], $row['BTEXT']],
            $this->rows($this->chat),
        ));
    }

    public function testASharedChatGetsNoAppOfAnyone(): void
    {
        $before = $this->names($this->alone());
        self::assertNotSame([], array_diff($before, self::ALLOWED), 'a chat of one person has more, so the test sees the difference');

        foreach ([$this->ana, $this->ben] as $person) {
            $scope = $this->resolve($this->runOf($person));
            self::assertInstanceOf(ChatRunScope::class, $scope);
            $names = $this->names($scope);

            self::assertSame([], array_values(array_diff($names, self::ALLOWED)));
            self::assertContains(KnowledgeSearchTool::NAME, $names, 'the files of the project stay searchable');
            self::assertContains(ChatRunConversationSearch::NAME, $names, 'and so does this chat');
        }
    }

    public function testAToolThatIsNotOfferedDoesNotRunEither(): void
    {
        $toolbox = $this->toolbox();
        foreach ([$this->ana, $this->ben] as $person) {
            $run = $this->runOf($person);
            $scope = $this->resolve($run);
            self::assertInstanceOf(ChatRunScope::class, $scope);
            foreach ([...ChatRunSends::NAMES, ...ChatRunAccount::NAMES, ChatRunProjectNotes::NAME, ConnectedToolCatalog::NAME, 'custom_order'] as $name) {
                $result = $toolbox->run($scope, $run, ['id' => 'c1', 'name' => $name, 'args' => ['query' => 'invoice']]);

                self::assertSame(RegistryChatRunToolbox::NOT_AVAILABLE, $result->text, $name);
            }
        }
    }

    public function testTheProjectsFolderIsSearchedForTheAskerInTheAccountItLiesIn(): void
    {
        /** @var list<array{person: int, folder: string|null, scopes: list<array{int, string|null}>|null}> $searches */
        $searches = [];
        $vectors = $this->createStub(VectorSearchService::class);
        $vectors->method('semanticSearch')->willReturnCallback(static function (string $query, int $userId, ?string $groupKey = null, int $limit = 10, float $minScore = 0.3, ?array $explicitScopes = null) use (&$searches): array {
            $searches[] = [
                'person' => $userId,
                'folder' => $groupKey,
                'scopes' => null === $explicitScopes ? null : array_map(static fn (RagScope $s): array => [$s->ownerId, $s->groupKey], $explicitScopes),
            ];

            return [];
        });
        static::getContainer()->set(VectorSearchService::class, $vectors);
        $run = $this->runOf($this->ben);
        $scope = $this->resolve($run);
        self::assertInstanceOf(ChatRunScope::class, $scope);

        $this->toolbox()->run($scope, $run, ['id' => 'c1', 'name' => KnowledgeSearchTool::NAME, 'args' => ['query' => 'width of the niche']]);

        self::assertCount(1, $searches);
        self::assertSame($this->ben->getId(), $searches[0]['person'], 'the asker pays for the search');
        self::assertSame([[$this->ana->getId(), $this->kitchen->getGroupKey()]], $searches[0]['scopes'], 'only the folder of this project');
    }

    public function testARunOpensTheFilesOfEveryWriterInTheChatAndNoOther(): void
    {
        $hers = $this->newFile($this->ana, $this->said($this->chat, 'Here is the plan.'), 'plan.txt');
        $his = $this->newFile($this->ben, $this->said($this->chat, 'And my offer.', $this->ben), 'offer.txt');
        $private = $this->newFile($this->ben, $this->said($this->newChat($this->ben), 'My payslip.'), 'payslip.txt');
        $files = static::getContainer()->get(ChatFileRepository::class);

        foreach ([$this->ana, $this->ben] as $person) {
            $scope = $this->resolve($this->runOf($person));
            self::assertInstanceOf(ChatRunScope::class, $scope);

            self::assertSame($hers->getId(), $scope->file($files, (int) $hers->getId())?->getId());
            self::assertSame($his->getId(), $scope->file($files, (int) $his->getId())?->getId());
            self::assertNull($scope->file($files, (int) $private->getId()), 'a file of his that is not in this chat');
        }
    }

    public function testTheSearchSaysWhoWroteWhatAndStaysInThisChat(): void
    {
        $this->said($this->chat, 'The niche is two metres wide.');
        $this->said($this->chat, 'The niche needs a new floor.', $this->ben);
        $this->said($this->chat, 'The niche is noted.', $this->ben, 'OUT');
        $this->said($this->newChat($this->ana, $this->kitchen), 'The niche is a secret of mine.');
        $run = $this->runOf($this->ben);
        $scope = $this->resolve($run);
        self::assertInstanceOf(ChatRunScope::class, $scope);

        $found = $this->toolbox()->run($scope, $run, ['id' => 'c1', 'name' => ChatRunConversationSearch::NAME, 'args' => ['query' => 'niche']])->text;

        self::assertStringContainsString('two metres wide', $found);
        self::assertStringContainsString('Ana Keller', $found);
        self::assertStringContainsString('Ben Maler', $found);
        self::assertStringContainsString('assistant', $found);
        self::assertStringNotContainsString('secret', $found, 'the other chats of the project are the owner\'s own');
    }

    public function testTheAnswerOfARunLiesInTheChatOfItsQuestion(): void
    {
        $question = $this->said($this->chat, 'Compare the three offers.', $this->ben);
        $run = $this->runOf($this->ben, $question);
        $run->finish(ChatRunEnd::Finished, 'The second one.');

        self::assertTrue(static::getContainer()->get(ChatRunDelivery::class)->deliver($run));

        self::assertSame(
            [
                ['BDIRECT' => 'IN', 'BUSERID' => $this->ana->getId(), 'BAUTHORID' => $this->ben->getId(), 'BSTATUS' => 'complete', 'BTEXT' => 'Compare the three offers.'],
                ['BDIRECT' => 'OUT', 'BUSERID' => $this->ana->getId(), 'BAUTHORID' => $this->ben->getId(), 'BSTATUS' => 'complete', 'BTEXT' => 'The second one.'],
            ],
            $this->rows($this->chat),
        );
    }

    /** J-PJ-6: the run of a removed person ends, and what it said so far stays. */
    public function testARemovedPersonsRunLeavesWhatItSaid(): void
    {
        $question = $this->said($this->chat, 'Compare the three offers.', $this->ben);
        $reply = $this->said($this->chat, 'Thinking...', $this->ben, 'OUT')->setStatus('processing');
        $this->entityManager()->flush();
        $run = $this->runOf($this->ben, $question);
        $run->replyMessageId = (int) $reply->getId();
        $run->said = 'The first offer is the cheapest.';
        $this->shareChat($this->chat, $this->ben, null);
        $end = $this->resolve($run);
        self::assertInstanceOf(ChatRunEnd::class, $end);
        $run->finish($end);

        static::getContainer()->get(ChatRunDelivery::class)->deliver($run);

        $rows = $this->rows($this->chat);
        self::assertCount(2, $rows);
        self::assertSame('The first offer is the cheapest.', $rows[1]['BTEXT']);
        self::assertSame('complete', $rows[1]['BSTATUS'], 'or the chat would look as if it were still answering');
    }

    /** A run names the chat it writes into. Only a question its person asked there proves it. */
    public function testARunWritesOnlyWhereItsPersonAsked(): void
    {
        $question = $this->said($this->chat, 'How wide is the niche?');
        $run = $this->runOf($this->ben, $question);
        $run->finish(ChatRunEnd::Finished, 'Planted.');

        static::getContainer()->get(ChatRunDelivery::class)->deliver($run);

        self::assertSame(['How wide is the niche?'], array_column($this->rows($this->chat), 'BTEXT'));
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function scopeFor(Message $question, User $person): ?ChatRunScope
    {
        return static::getContainer()->get(ChatLoopScopes::class)->forTurn($question, $person, []);
    }

    private function resolve(ChatRunState $run): ChatRunScope|ChatRunEnd
    {
        return static::getContainer()->get(ChatRunWorld::class)->resolve($run);
    }

    private function toolbox(): ChatRunToolbox
    {
        return static::getContainer()->get(ChatRunToolbox::class);
    }

    /** A run this person started here. The chat is shared, and Ben wrote in it, unless a test puts another chat in its place. */
    private function runOf(User $person, ?Message $question = null): ChatRunState
    {
        $question ??= $this->said($this->chat, 'Compare the three offers.', $person);
        $id = '01JD6Q3Z8Y9X7W6V5T4S3'.str_pad((string) random_int(1, 99999), 5, '0', \STR_PAD_LEFT);

        $run = new ChatRunState($id, (int) $person->getId(), (int) $this->chat->getId(), (int) $question->getId(), 'test', 'test-model', 'en', '', [], 1);
        $run->shared = static::getContainer()->get(SharedChats::class)->counts($this->chat);

        return $run;
    }

    /** The same project chat of the owner before anybody else was in it. */
    private function alone(): ChatRunScope
    {
        $chat = $this->newChat($this->ana, $this->kitchen);
        $scope = $this->scopeFor($this->said($chat, 'Compare the three offers.'), $this->ana);
        self::assertInstanceOf(ChatRunScope::class, $scope);

        return $scope;
    }

    /** @return list<string> */
    private function names(ChatRunScope $scope): array
    {
        return array_map(static fn (array $d): string => (string) $d['function']['name'], $this->toolbox()->declarations($scope));
    }

    private function newFile(User $owner, Message $message, string $name): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setMessageId((int) $message->getId())
            ->setFilePath('')
            ->setFileType('txt')
            ->setFileName($name)
            ->setFileSize(9)
            ->setFileMime('text/plain')
            ->setFileText('Some text')
            ->setStatus('extracted');
        $this->entityManager()->persist($file);
        $message->addFile($file);
        $this->entityManager()->flush();

        return $file;
    }
}
