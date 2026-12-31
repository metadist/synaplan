<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Model\ProjectFileViewer;
use App\Repository\ProjectItemRepository;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Shared\ChatMembers;
use App\Service\Project\Board\ProjectBoardCall;
use App\Service\Project\Board\ProjectBoardChanges;
use App\Service\Project\Board\ProjectBoardExtractor;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardVoices;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\ProjectChatScope;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Whose words fill the board of a project (owner, 2026-12-30): until it is
 * shared, its owner's alone; then those of its members too. Ana owns the
 * project, Ben is in it, Cem may only write in one of its chats, Dora has
 * nothing to do with it.
 */
final class SharedProjectBoardTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const SAID = 'I will order the tiles on Friday';

    private User $ana;
    private User $ben;
    private User $cem;
    private User $dora;
    private Project $project;
    private Chat $chat;

    /** @var list<array{int, string}> who paid for a reading, and what the model was given */
    private array $read = [];

    /** What happens while the model is asked. */
    private ?\Closure $whileAsked = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->switchSharing();
        $call = $this->createStub(ProjectBoardCall::class);
        $call->method('ask')->willReturnCallback(function (User $user, string $instruction, string $prompt): string {
            $this->read[] = [(int) $user->getId(), $prompt];
            $this->whileAsked?->__invoke();

            return (string) json_encode(['items' => [['op' => 'add', 'kind' => 'task', 'ref' => null, 'said' => 'stated', 'from' => 'message', 'quote' => self::SAID, 'title' => 'Order the tiles']]]);
        });
        static::getContainer()->set(ProjectBoardCall::class, $call);
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->cem = $this->newPerson('Cem Yilmaz');
        $this->dora = $this->newPerson('Dora Lang');
        $this->project = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->project);
        $this->shareChat($this->chat, $this->cem);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return iterable<string, array{bool}> */
    public static function ways(): iterable
    {
        yield 'with an answer' => [true];
        yield 'without one' => [false];
    }

    #[DataProvider('ways')]
    public function testUntilTheProjectIsSharedItsOwnerAloneFillsTheBoard(bool $answered): void
    {
        $this->reads($this->chat, $this->cem, $answered);
        $this->reads($this->chat, $this->ben, $answered);
        self::assertSame([[], []], [$this->read, $this->titlesFor($this->ana)]);

        $this->reads($this->chat, $this->ana, $answered);
        self::assertSame(['Order the tiles'], $this->titlesFor($this->ana));
    }

    #[DataProvider('ways')]
    public function testWhatAMemberSaysInTheChatOfEverybodyIsForEverybody(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);

        $message = $this->reads($this->chat, $this->ben, $answered);

        self::assertSame([(int) $this->ben->getId()], array_column($this->read, 0), 'whoever wrote it pays for the reading');
        self::assertStringContainsString(self::SAID, $this->read[0][1]);
        self::assertSame([['Order the tiles'], ['Order the tiles']], [$this->titlesFor($this->ana), $this->titlesFor($this->ben)]);
        $item = $this->itemsFor($this->ana)[0];
        self::assertSame([(int) $this->ben->getId(), ProjectItem::VISIBILITY_PROJECT], [$item->getCreatedBy(), $item->getVisibility()]);

        // The line under the message is Ben's, and so is its Undo.
        $changes = static::getContainer()->get(ProjectBoardChanges::class);
        self::assertCount(1, $changes->ofAnswers($this->project, (int) $this->ben->getId(), [(int) $message->getId()]));
        self::assertSame([], $changes->ofAnswers($this->project, (int) $this->ana->getId(), [(int) $message->getId()]));
        $undo = static::getContainer()->get(ProjectBoardUndo::class);
        self::assertSame(0, $undo->ofAnswer($this->project, (int) $this->ana->getId(), (int) $message->getId())['restored']);
        self::assertSame(1, $undo->ofAnswer($this->project, (int) $this->ben->getId(), (int) $message->getId())['restored']);
        self::assertSame([], $this->titlesFor($this->ana));
    }

    #[DataProvider('ways')]
    public function testWhatAMemberSaysInTheirPrivateChatIsTheirsAlone(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $this->dora);

        $this->reads($this->newChat($this->ben, $this->project), $this->ben, $answered);

        self::assertSame(['Order the tiles'], $this->titlesFor($this->ben));
        self::assertSame([[], [], []], [$this->titlesFor($this->ana), $this->titlesFor($this->dora), $this->titlesFor(null)]);
    }

    #[DataProvider('ways')]
    public function testTheOwnerFillsTheBoardInTheChatAMemberShared(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $bens = $this->newChat($this->ben, $this->project)->shareWithProject(true);

        $this->reads($bens, $this->ana, $answered);

        self::assertSame(['Order the tiles'], $this->titlesFor($this->ben));
    }

    #[DataProvider('ways')]
    public function testWhoMayOnlyWriteInOneChatNeverChangesTheBoard(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);

        $this->reads($this->chat, $this->cem, $answered);
        $this->reads($this->chat, $this->dora, $answered);

        self::assertSame([[], [], []], [$this->read, $this->titlesFor($this->ana), $this->titlesFor($this->cem)]);
    }

    #[DataProvider('ways')]
    public function testAMemberWhoWasRemovedNoLongerDoes(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $this->dora);
        $this->chat->shareWithProject(true);
        $said = $this->turn($this->chat, $this->ben, $answered);
        $this->shareProject($this->project, $this->ana, $this->ben, false);

        $this->work($this->chat, $this->ben, $said);

        self::assertSame([[], []], [$this->read, $this->titlesFor($this->ana)]);
    }

    /** The model takes its time. Whoever is removed meanwhile, or was the last member, leaves nothing. */
    #[DataProvider('ways')]
    public function testAMemberRemovedWhileTheModelReadsLeavesNothing(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);
        $this->whileAsked = fn () => $this->shareProject($this->project, $this->ana, $this->ben, false);

        $this->reads($this->chat, $this->ben, $answered);

        self::assertCount(1, $this->read);
        self::assertSame([[], []], [$this->titlesFor($this->ana), $this->titlesFor($this->ben)]);
    }

    #[DataProvider('ways')]
    public function testWithSharingSwitchedOffOnlyTheOwnerIsHeard(bool $answered): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $bens = $this->newChat($this->ben, $this->project);
        $anas = $this->newChat($this->ana, $this->project);
        $this->switchSharing(writingTogether: false);

        $this->reads($bens, $this->ben, $answered);
        self::assertSame([], $this->read);

        $this->reads($anas, $this->ana, $answered);
        self::assertSame(['Order the tiles'], $this->titlesFor($this->ana));
    }

    public function testAQuestionBackReadsWhatTheMemberSaid(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);
        foreach ([$this->ben, $this->cem] as $person) {
            $this->said($this->chat, self::SAID, $person);
            $this->said($this->chat, '', $person, 'OUT')->setMeta(ChatRunDelivery::META, 'run-'.$person->getId());
            $this->entityManager()->flush();
            static::getContainer()->get(ProjectBoardExtractor::class)->whileAsking((int) $this->chat->getId(), (int) $person->getId(), 'run-'.$person->getId(), 'Which tiles?');
        }

        self::assertSame([(int) $this->ben->getId()], array_column($this->read, 0));
        self::assertSame(['Order the tiles'], $this->titlesFor($this->ana));
    }

    public function testAPlanOfSomebodyWhoIsOutIsNotWritten(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);
        $said = $this->said($this->chat, 'Make a plan', $this->ben);
        $write = fn (string $title): array => static::getContainer()->get(ProjectPlanWriter::class)->write($this->project, (int) $this->ben->getId(), (int) $said->getId(), (int) $said->getId(), null, [['kind' => 'task', 'title' => $title]], new \DateTimeZone('UTC'))['changes'];

        self::assertCount(1, $write('Measure'));
        $this->shareProject($this->project, $this->ana, $this->ben, false);
        self::assertSame([], $write('Paint'));
        self::assertSame(['Measure'], $this->titlesFor($this->ana));
    }

    public function testTheRuleOfWhoIsHeard(): void
    {
        $voices = static::getContainer()->get(ProjectBoardVoices::class);
        $heard = fn (Chat $chat): array => array_values(array_filter(
            ['ana' => $this->ana, 'ben' => $this->ben, 'cem' => $this->cem, 'dora' => $this->dora],
            static fn (User $person): bool => $voices->hasIn((int) $chat->getId(), (int) $person->getId()),
        ));
        self::assertSame([$this->ana], $heard($this->chat));

        $this->shareProject($this->project, $this->ana, $this->newGroup($this->ben));
        self::assertSame([$this->ana, $this->ben], $heard($this->chat), 'a group brings its people in');
        self::assertSame([], $heard($this->newChat($this->ana)), 'a chat outside the project');
        self::assertSame([], $heard($this->newChat($this->dora, $this->project)), 'a chat of somebody who is not in the project');
        self::assertFalse($voices->hasIn(0, (int) $this->ana->getId()));
    }

    public function testTheAiKnowsThatABoardListensInTheChatsOfEverybody(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $shared = $this->newChat($this->ana, $this->project)->shareWithProject(true);
        $bens = $this->newChat($this->ben, $this->project);
        $this->entityManager()->flush();
        $scope = static::getContainer()->get(ProjectChatScope::class);

        self::assertTrue($scope->forChat($shared)?->boardOn);
        self::assertTrue($scope->forChat($bens)?->boardOn);
        self::assertFalse($scope->forChat($this->chat)?->boardOn, 'Cem reads along and is not in the project');
    }

    /** Everybody the project lets into the chat counts for the rule when the AI answers. */
    public function testThePeopleOfTheProjectMayWriteInAChatItShares(): void
    {
        $members = static::getContainer()->get(ChatMembers::class);
        $chat = $this->newChat($this->ben, $this->project);
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $this->dora);
        self::assertSame([], $members->othersWhoMayWrite($chat, (int) $this->ben->getId()), 'private: Ben is alone with the AI');

        $chat->shareWithProject(true);
        $this->entityManager()->flush();
        self::assertEquals([$this->ana->getId() => 'Ana Keller', $this->dora->getId() => 'Dora Lang'], $members->othersWhoMayWrite($chat, (int) $this->ben->getId()));
        self::assertEquals([$this->ben->getId() => 'Ben Maler', $this->dora->getId() => 'Dora Lang'], $members->othersWhoMayWrite($chat, (int) $this->ana->getId()));

        $this->shareProject($this->project, $this->ana, $this->dora, false);
        self::assertEquals([$this->ana->getId() => 'Ana Keller'], $members->othersWhoMayWrite($chat, (int) $this->ben->getId()));
        $this->switchSharing(writingTogether: false);
        self::assertSame([], $members->othersWhoMayWrite($chat, (int) $this->ben->getId()));
    }

    /** A person says something, and the job behind it runs. */
    private function reads(Chat $chat, User $person, bool $answered): Message
    {
        $said = $this->turn($chat, $person, $answered);
        $this->work($chat, $person, $said);

        return $said;
    }

    /** @return Message the row the change is logged under */
    private function turn(Chat $chat, User $person, bool $answered): Message
    {
        $track = random_int(1, 2_000_000_000);
        $said = $this->said($chat, self::SAID, $person, track: $track);
        if ($answered) {
            return $this->said($chat, 'Good.', $person, 'OUT', 50, $track);
        }
        $said->setMeta(MessageMeta::KEY_AMONG_PEOPLE, '1');
        $this->entityManager()->flush();

        return $said;
    }

    private function work(Chat $chat, User $person, Message $said): void
    {
        $extractor = static::getContainer()->get(ProjectBoardExtractor::class);
        'OUT' === $said->getDirection()
            ? $extractor->afterAnswer((int) $chat->getId(), (int) $person->getId())
            : $extractor->afterTalk((int) $chat->getId(), (int) $person->getId(), (int) $said->getId());
    }

    /** @return list<string> */
    private function titlesFor(?User $reader): array
    {
        return array_map(static fn (ProjectItem $item): string => $item->getTitle(), $this->itemsFor($reader));
    }

    /**
     * @param User|null $reader null for what everybody sees
     *
     * @return list<ProjectItem>
     */
    private function itemsFor(?User $reader): array
    {
        return static::getContainer()->get(ProjectItemRepository::class)->latestVisible((int) $this->project->getId(), (int) ($reader?->getId() ?? ProjectFileViewer::EVERYBODY), [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED], 20);
    }
}
