<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\MessageRepository;
use App\Repository\OtherChatTailRepository;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Iam\ConversationCopyService;
use App\Service\Message\MessageProcessor;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectMemoryWall;
use App\Service\Realtime\SseWriter;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gate G10 after a shared chat left its project: the wall between what others
 * wrote and a person's own memory. The wall is a mark on every message that is
 * stored in such a chat, so these tests look for words of the others in a
 * message without that mark.
 *
 * The story of each: Ana wrote alone in a chat, took it into her project,
 * Ben wrote in it, and she took it out again.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatLeftProjectTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const FAR_FUTURE = 4_000_000_000;

    private User $ana;
    private User $ben;
    private Chat $chat;
    private Message $question;
    private Message $answer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->rememberRunningAnswers();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->chat = $this->newChat($this->ana);
        $track = random_int(100_000_000_000, 999_999_999_999);
        $this->question = $this->said($this->chat, 'I like green tea. What do I cook?', secondsAgo: 200, track: $track);
        $this->answer = $this->said($this->chat, 'You could cook', null, 'OUT', 190, $track);
        AnswerCutOff::record($this->answer, 'length');
        $this->chat->setProjectId($this->newProject($this->ana)->getId());
        $this->entityManager()->flush();
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'I am allergic to nuts.', $this->ben, secondsAgo: 90);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * "Continue response" writes the rest into the answer that is already
     * there. That answer is from the time before, so it carries no mark, but
     * the model that writes the rest reads what Ben said.
     */
    public function testAnOldAnswerThatGoesOnInTheSharedChatStaysBehindTheWall(): void
    {
        $read = $this->answerWith(' a soup without nuts, because Ben is allergic to them.');

        $this->continueTheOldAnswer($this->ana);
        self::assertStringContainsString('allergic to nuts', $read[0], 'the model knows what Ben said');
        self::assertStringContainsString('without nuts', $this->answer->getText(), 'and says it in her old answer');
        static::getContainer()->get(ProjectChatMembership::class)->move($this->chat, null);

        self::assertStringNotContainsString('nuts', implode("\n", $this->remembered($this->ana)), 'what Ben said is not hers to remember');
    }

    /** The copy has other people's words under the name of the person who copied. */
    public function testACopyByTheOwnerKeepsTheWordsOfOthersBehindTheWall(): void
    {
        static::getContainer()->get(ProjectChatMembership::class)->move($this->chat, null);
        $this->said($this->chat, 'What do I have to leave out?', secondsAgo: 40);
        $this->said($this->chat, 'Nuts.', null, 'OUT', 30);

        $copy = static::getContainer()->get(ConversationCopyService::class)->copyForUser($this->chat, $this->ana);

        $wall = static::getContainer()->get(ProjectMemoryWall::class);
        $open = array_filter($this->entityManager()->getRepository(Message::class)->findBy(['chatId' => $copy->getId()], ['id' => 'ASC']), static fn (Message $message): bool => !$wall->holds($message));
        self::assertSame([$this->question->getText(), $this->answer->getText()], array_values(array_map(static fn (Message $message): string => $message->getText(), $open)), 'only what she wrote before');
        self::assertStringNotContainsStringIgnoringCase('nuts', implode("\n", $this->remembered($this->ana)));
    }

    /** He may still read the chat, so he may continue it as a copy of his own. */
    public function testACopyByAMemberDoesNotMakeTheWordsOfTheOwnerHis(): void
    {
        static::getContainer()->get(ProjectChatMembership::class)->move($this->chat, null);
        self::assertSame('use', $this->levelOf($this->chat, $this->ben));

        static::getContainer()->get(ConversationCopyService::class)->copyForUser($this->chat, $this->ben);

        self::assertStringNotContainsString('green tea', implode("\n", $this->remembered($this->ben)), 'it is Ana who likes green tea');
    }

    /**
     * What a memory of this person could be made of, and what another chat of
     * theirs is told.
     *
     * @return list<string>
     */
    private function remembered(User $person): array
    {
        $current = $this->newChat($person);
        $messages = [
            ...static::getContainer()->get(MessageRepository::class)->findDigestCandidates((int) $person->getId(), 0, self::FAR_FUTURE, 50),
            ...static::getContainer()->get(OtherChatTailRepository::class)->findRecentOtherChatTail((int) $person->getId(), (int) $current->getId()),
        ];

        return array_map(static fn (Message $message): string => $message->getText(), array_values($messages));
    }

    private function continueTheOldAnswer(User $person): void
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'en'),
            chatId: (string) $this->chat->getId(),
            trackId: (string) random_int(100_000_000_000, 999_999_999_999),
            input: new StreamUserInput('', [], (string) $this->answer->getId()),
            options: new StreamTurnOptions(),
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }
        self::assertContains('complete', array_column(self::events($frames), 'status'), $frames);
        $this->entityManager()->refresh($this->answer);
    }

    /**
     * @return \ArrayObject<int, string> what the model reads for each answer
     */
    private function answerWith(string $text): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $read */
        $read = new \ArrayObject();
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('processStream')->willReturnCallback(static function (Message $message, callable $stream, ?callable $status = null, array $options = []) use ($text, $read): array {
            $read->append(implode("\n", array_map(
                static fn (Message $row): string => $row->getText(),
                static::getContainer()->get(TurnHistoryLoader::class)->load($message, $options),
            )));
            $stream($text);

            return [
                'success' => true,
                'classification' => ['topic' => 'general', 'language' => 'en', 'intent' => 'chat'],
                'response' => ['content' => $text, 'metadata' => ['provider' => 'test', 'model' => 'test-model']],
            ];
        });
        static::getContainer()->set(MessageProcessor::class, $processor);

        return $read;
    }
}
