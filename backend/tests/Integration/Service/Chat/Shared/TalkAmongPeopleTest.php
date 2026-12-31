<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Message\ExtractProjectItemsCommand;
use App\Message\ExtractProjectItemsFromTalkCommand;
use App\Message\PublishChatActivity;
use App\Message\RefreshConversationSummaryCommand;
use App\Repository\MessageRepository;
use App\Repository\TypedTextRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamAgain;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamQuote;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Http\LimitWindow;
use App\Service\Message\ConversationSummaryService;
use App\Service\Message\MessageApiFormatter;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Message\TurnVersions;
use App\Service\Realtime\SseWriter;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * In a chat several people write in, the AI answers when it is asked (§0
 * #141, PJ59). Everything else is stored and shown, starts nothing, and is
 * known to the AI the next time it is asked.
 */
#[AllowMockObjectsWithoutExpectations]
final class TalkAmongPeopleTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;
    private ChatRunService $running;
    private int $track;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->track = random_int(1_000_000, 1_000_000_000);
        static::getContainer()->set('lock.default.factory', new LockFactory(new InMemoryStore()));
        $this->running = $this->rememberRunningAnswers();
        $this->scriptTheModel();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben);
    }

    // --- the rule ---

    public function testAMessageToTheOthersIsStoredAndShownAndStartsNothing(): void
    {
        $before = $this->chat->getUpdatedAt();

        $events = $this->say($this->ben, 'I can pick up the tiles on Friday');

        $id = $this->idOf('I can pick up the tiles on Friday');
        self::assertSame([[
            'status' => 'message_stored',
            'messageId' => $id,
            'chatId' => (int) $this->chat->getId(),
            'trackId' => (string) $this->track,
        ]], $events, 'the stream says so and ends');
        self::assertSame([], $this->asked, 'no model is asked');
        self::assertSame([['IN', (int) $this->ben->getId(), 'complete']], $this->chatRows());
        self::assertFalse($this->isBusy(), 'nothing runs, so nobody waits for it');
        $news = $this->jobs(PublishChatActivity::class);
        self::assertCount(1, $news, 'everybody who reads the chat hears of it');
        self::assertEquals(new PublishChatActivity((int) $this->chat->getId(), 'IN', (int) $this->ben->getId()), $news[0]);
        self::assertSame([], $this->jobs(RefreshConversationSummaryCommand::class), 'and no summary is paid for');
        self::assertTrue($this->formatted($id, $this->ana)['amongPeople']);
        self::assertFalse($this->formatted($id, $this->ana)['waiting']);
        self::assertGreaterThanOrEqual($before, $this->entityManager()->find(Chat::class, $this->chat->getId())?->getUpdatedAt());
    }

    /** @return iterable<string, array{0: string}> */
    public static function calls(): iterable
    {
        yield 'by its handle' => ['@AI how wide is the niche?'];
        yield 'in another language' => ['Wie breit ist die Nische, @ki?'];
        yield 'with a command' => ['/tts The tiles come on Friday'];
        yield 'together with a person' => ['@Ben Maler and @AI, how wide is it?'];
    }

    #[DataProvider('calls')]
    public function testAMessageThatNamesTheAiGetsAnAnswer(string $text): void
    {
        $events = $this->say($this->ana, $text);

        self::assertSame('complete', end($events)['status']);
        self::assertSame([$text], array_column($this->asked, 'text'));
        self::assertFalse($this->formatted($this->idOf($text), $this->ana)['amongPeople']);
    }

    public function testAPersonWhoseNameBeginsLikeTheAiIsAPerson(): void
    {
        $ki = $this->newPerson('Ki Nguyen');
        $this->shareChat($this->chat, $ki);

        $this->say($this->ana, '@Ki Nguyen can you bring the tiles?');
        self::assertSame([], $this->asked);

        $this->say($this->ana, '@Ki Nguyen says 62 cm, @KI is that enough?');
        self::assertCount(1, $this->asked);
    }

    public function testAWordBehindASlashIsNoCommand(): void
    {
        $this->say($this->ana, '/shrug no idea');

        self::assertSame([], $this->asked);
    }

    public function testAReplyToAnAnswerGetsOne(): void
    {
        $this->say($this->ana, '@AI how wide is the niche?');
        $answer = $this->answers()[0];

        $this->say($this->ben, 'And how high?', quote: new StreamQuote('Two metres.', $answer));

        self::assertSame(['@AI how wide is the niche?', 'And how high?'], array_column($this->asked, 'text'), 'also to an answer somebody else got');
    }

    public function testAReplyToAPersonGetsNone(): void
    {
        $said = $this->said($this->chat, 'It is 62 cm wide', $this->ana);

        $this->say($this->ben, 'Are you sure?', quote: new StreamQuote('62 cm', (int) $said->getId()));

        self::assertSame([], $this->asked);
        self::assertSame('62 cm', $this->entityManager()->find(Message::class, $this->idOf('Are you sure?'))?->getMeta('quoted_text'), 'what it replies to stays with it');
    }

    public function testAReplyToAnAnswerThatBeginsWithAPersonIsForThem(): void
    {
        $answer = $this->said($this->chat, 'Two metres.', $this->ana, 'OUT');
        $quote = new StreamQuote('Two metres.', (int) $answer->getId());

        $this->say($this->ana, '@Ben do you believe that?', quote: $quote);
        self::assertSame([], $this->asked);

        $this->say($this->ana, '@Ben do you believe that? @AI is that right?', quote: $quote);
        self::assertCount(1, $this->asked);
    }

    public function testAnAnswerOfAnotherChatIsNoReply(): void
    {
        $elsewhere = $this->said($this->newChat($this->ana, $this->kitchen), 'Two metres.', $this->ana, 'OUT');

        $this->say($this->ana, 'And how high?', quote: new StreamQuote('Two metres.', (int) $elsewhere->getId()));

        self::assertSame([], $this->asked);
    }

    public function testAFileWithoutTextIsForTheOthers(): void
    {
        $fileId = $this->fileOf($this->ben, 'niche.pdf');

        $events = $this->say($this->ben, '', fileIds: [$fileId]);

        self::assertSame('message_stored', end($events)['status']);
        self::assertSame([], $this->asked);
        $message = $this->entityManager()->find(Message::class, end($events)['messageId']);
        self::assertSame([$fileId], array_map(static fn (File $file): int => (int) $file->getId(), $message?->getFiles()->toArray() ?? []));
        self::assertTrue($this->formatted((int) $message?->getId(), $this->ana)['amongPeople']);

        // As the reply to an answer it asks about the file.
        $answer = $this->said($this->chat, 'Send me the drawing.', $this->ben, 'OUT');
        $this->say($this->ben, '', fileIds: [$fileId], quote: new StreamQuote('the drawing', (int) $answer->getId()));
        self::assertCount(1, $this->asked);
    }

    // --- alone or not ---

    public function testAloneEveryMessageGetsAnAnswer(): void
    {
        $alone = $this->newChat($this->ana, $this->kitchen);

        $events = $this->say($this->ana, 'How wide is the niche?', $alone);

        self::assertSame('complete', end($events)['status']);
        self::assertCount(1, $this->asked);
    }

    public function testWhoOnlyReadsDoesNotCount(): void
    {
        $this->shareChat($this->chat, $this->ben, 'use');

        $this->say($this->ana, 'How wide is the niche?');

        self::assertCount(1, $this->asked);
    }

    public function testTheNextMessageCountsWhenSomebodyComesOrGoes(): void
    {
        $this->shareChat($this->chat, $this->ben, null);
        $this->say($this->ana, 'One');
        $this->shareChat($this->chat, $this->ben);
        $this->say($this->ana, 'Two');
        $this->say($this->ben, 'Three');
        $this->shareChat($this->chat, $this->ben, null);
        $this->say($this->ana, 'Four');

        self::assertSame(['One', 'Four'], array_column($this->asked, 'text'), 'alone again, though Ben wrote here once');
    }

    public function testAGroupCountsByItsPeople(): void
    {
        $this->shareChat($this->chat, $this->ben, null);
        $this->shareChat($this->chat, $this->newGroup($this->ana));
        $this->say($this->ana, 'One');
        self::assertCount(1, $this->asked, 'nobody else is in the group');

        $this->shareChat($this->chat, $this->newGroup($this->ana, $this->ben));
        $this->say($this->ana, 'Two');
        self::assertCount(1, $this->asked);
    }

    public function testAnAccountThatIsSwitchedOffDoesNotCount(): void
    {
        $this->ben->setAccountStatus('suspended');
        $this->entityManager()->flush();

        $this->say($this->ana, 'How wide is the niche?');

        self::assertCount(1, $this->asked);
    }

    public function testWithWritingTogetherOffTheAiAnswersAsEver(): void
    {
        $this->said($this->chat, 'I was here', $this->ben);
        $this->switchSharing(writingTogether: false);

        $this->say($this->ana, 'How wide is the niche?');

        self::assertCount(1, $this->asked);
    }

    public function testWhoMayNoLongerWriteStoresNothing(): void
    {
        $this->shareChat($this->chat, $this->ben, null);

        $events = $this->say($this->ben, 'Are you still there?');

        self::assertSame(['error'], array_column($events, 'status'));
        self::assertSame([], $this->chatRows());
    }

    // --- while another answer is written ---

    public function testItDoesNotWaitForAnotherAnswer(): void
    {
        $said = [];
        $waits = [];
        $this->meanwhile = function () use (&$said, &$waits): void {
            $this->meanwhile = null;
            $said = $this->say($this->ben, 'I am at the shop');
            $waits = $this->say($this->ben, '@AI and how high?');
        };

        $this->say($this->ana, '@AI how wide is the niche?');

        self::assertSame(['message_stored'], array_column($said, 'status'));
        self::assertSame(['message_waiting'], array_column($waits, 'status'));
        self::assertSame(['@AI how wide is the niche?'], array_column($this->asked, 'text'));
    }

    // --- again, retry, edit ---

    public function testAgainAndRetryAlwaysGetAnAnswer(): void
    {
        $this->say($this->ana, 'One', options: new StreamTurnOptions(again: new StreamAgain(withModel: true)));
        $this->say($this->ana, 'Two', options: new StreamTurnOptions(again: new StreamAgain(replaces: 5, withModel: false)));
        $this->say($this->ana, 'Three', asksAi: true);

        self::assertSame(['One', 'Two', 'Three'], array_column($this->asked, 'text'));
    }

    public function testANewWordingOfAQuestionGetsAnAnswer(): void
    {
        $this->say($this->ana, '@AI how wide?');

        $this->say($this->ana, 'How high?', editOf: $this->idOf('@AI how wide?'));

        self::assertSame(['@AI how wide?', 'How high?'], array_column($this->asked, 'text'));
    }

    public function testWhatWasSaidToTheOthersIsWordedDifferentlyInPlace(): void
    {
        $this->say($this->ana, 'Tiles come Monday');
        $id = $this->idOf('Tiles come Monday');
        $this->say($this->ana, 'And the plumber too');

        $events = $this->say($this->ana, 'Tiles come Tuesday', editOf: $id);

        self::assertSame(['message_stored', $id], [end($events)['status'], end($events)['messageId']]);
        self::assertSame(['Tiles come Tuesday', 'And the plumber too'], $this->shown(), 'nothing said since is hidden');
        self::assertSame([], $this->asked);
        $jobs = $this->jobs(ExtractProjectItemsFromTalkCommand::class);
        self::assertEquals(new ExtractProjectItemsFromTalkCommand((int) $this->chat->getId(), (int) $this->ana->getId(), $id, true), end($jobs), 'the board reads the new words');
    }

    public function testTheNewWordingSaysWhichAddressesWereTyped(): void
    {
        $this->say($this->ana, 'Tiles: https://example.com/old.png');
        $id = $this->idOf('Tiles: https://example.com/old.png');
        $typed = fn (): array => static::getContainer()->get(TypedTextRepository::class)->latest((int) $this->ana->getId(), (int) $this->chat->getId(), 10);
        self::assertSame(['Tiles: https://example.com/old.png'], $typed());

        $this->say($this->ana, 'Tiles: https://example.com/new.png', editOf: $id);
        self::assertSame(['Tiles: https://example.com/new.png'], $typed());

        $this->say($this->ana, 'No tiles', editOf: $id);
        self::assertSame([], $typed());
    }

    public function testNobodyRewordsWhatSomebodyElseSaid(): void
    {
        $this->say($this->ana, 'Tiles come Monday');

        $this->say($this->ben, 'Tiles come never', editOf: $this->idOf('Tiles come Monday'));

        self::assertContains('Tiles come Monday', $this->shown());
    }

    public function testWithTheAiInTheNewWordingItIsAQuestion(): void
    {
        $this->say($this->ana, 'When do the tiles come?');
        $old = $this->idOf('When do the tiles come?');
        $this->say($this->ana, 'And the plumber?');

        $this->say($this->ana, '@AI when do the tiles come?', editOf: $old);
        $messages = $this->messages();
        $newer = $messages->find($this->answers()[0]);
        $older = $messages->find($old);
        self::assertInstanceOf(Message::class, $newer);
        self::assertInstanceOf(Message::class, $older);
        static::getContainer()->get(TurnVersions::class)->link(TurnVersions::EDIT, $newer, $older);

        self::assertCount(1, $this->asked);
        self::assertSame(['And the plumber?', '@AI when do the tiles come?', 'Two metres.'], $this->shown(), 'what was said to the others since stays');
    }

    // --- limits ---

    public function testAPersonOverTheirLimitMayStillWriteToTheOthers(): void
    {
        $limit = ['status' => 'error', 'code' => 'limit_reached'];

        $said = $this->say($this->ben, 'I am at the shop', limit: $limit);
        $asked = $this->say($this->ben, '@AI how wide?', limit: $limit);

        self::assertSame(['message_stored'], array_column($said, 'status'));
        self::assertSame(['limit_reached'], array_column($asked, 'code'));
        self::assertSame([['IN', (int) $this->ben->getId(), 'complete']], $this->chatRows(), 'the question to the AI is not stored');
        self::assertSame([], $this->asked);
    }

    public function testNobodyFloodsTheChat(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'project_talk', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage());
        static::getContainer()->set('app.limit_window.project_talk', new LimitWindow($limiter, 2));
        $limit = ['status' => 'error', 'code' => 'limit_reached'];

        $this->say($this->ben, 'One', limit: $limit);
        $this->say($this->ben, 'Two');
        $refused = [...$this->say($this->ben, 'Three', limit: $limit), ...$this->say($this->ben, 'Four', editOf: $this->idOf('One'))];
        $asked = $this->say($this->ben, '@AI how wide?');
        $other = $this->say($this->ana, 'Five');

        self::assertSame(['server_busy', 'server_busy'], array_column($refused, 'code'));
        self::assertSame('complete', end($asked)['status'], 'a question to the AI has the limits of its person');
        self::assertSame(['message_stored'], array_column($other, 'status'), 'everybody has a window of their own');
        self::assertSame(['One', 'Two', '@AI how wide?', 'Two metres.', 'Five'], $this->shown());
    }

    // --- what the AI knows of it later ---

    public function testTheAiReadsWhatWasSaidWithoutIt(): void
    {
        $this->say($this->ben, 'The niche is 62 cm wide');
        $this->say($this->ana, 'And 200 cm high');

        $this->say($this->ana, '@AI does a fridge fit?');

        $question = $this->messages()->find($this->idOf('@AI does a fridge fit?'));
        self::assertInstanceOf(Message::class, $question);
        self::assertSame(
            ['Ben Maler: The niche is 62 cm wide', 'Ana Keller: And 200 cm high'],
            // The answer is there by now, and stands last.
            array_map(static fn (Message $message): string => $message->getText(), \array_slice(static::getContainer()->get(TurnHistoryLoader::class)->load($question, []), 0, 2)),
        );
    }

    public function testALongTalkIsNotLost(): void
    {
        for ($i = 1; $i <= 60; ++$i) {
            $this->said($this->chat, sprintf('Point %02d: %s', $i, str_repeat('tiles ', 12)), 0 === $i % 2 ? $this->ana : $this->ben, secondsAgo: 100 - $i);
        }
        $question = $this->said($this->chat, '@AI what did we say?', $this->ana, secondsAgo: 1);
        $loader = static::getContainer()->get(TurnHistoryLoader::class);

        $history = $loader->load($question, []);
        $context = static::getContainer()->get(ConversationSummaryService::class)->buildRollingContext($history, 61, (int) $this->ana->getId(), (int) $this->chat->getId());

        $read = $context->summary.implode("\n", array_map(static fn (Message $message): string => $message->getText(), $context->recentMessages));
        for ($i = 1; $i <= 60; ++$i) {
            self::assertStringContainsString(sprintf('Point %02d', $i), $read);
        }
    }

    // --- the board ---

    public function testTheBoardReadsWhatTheOwnerOfTheProjectSays(): void
    {
        $this->say($this->ben, 'I pay 40 euros for the tiles');
        self::assertSame([], $this->jobs(ExtractProjectItemsFromTalkCommand::class), 'Ben may write here and is not in the project');

        $this->say($this->ana, 'The plumber comes on Friday at 9');

        self::assertEquals(
            [new ExtractProjectItemsFromTalkCommand((int) $this->chat->getId(), (int) $this->ana->getId(), $this->idOf('The plumber comes on Friday at 9'))],
            $this->jobs(ExtractProjectItemsFromTalkCommand::class),
        );
        self::assertSame([], $this->jobs(ExtractProjectItemsCommand::class));
    }

    public function testInASharedProjectTheBoardReadsWhatItsMembersSay(): void
    {
        $cem = $this->newPerson('Cem Yilmaz');
        $this->shareChat($this->chat, $cem);
        $this->shareChat($this->chat, $this->ben, null);
        $this->shareProject($this->kitchen, $this->ana, $this->ben);
        $this->chat->shareWithProject(true);
        $this->entityManager()->flush();

        $this->say($cem, 'I pay 40 euros for the tiles');
        $this->say($this->ben, 'The plumber comes on Friday at 9');
        self::assertSame([], $this->asked, 'a member of the project is somebody else in its chats');
        $this->say($cem, '@AI is that cheap?');
        $this->say($this->ben, '@AI when is Friday?');

        [$chat, $ben] = [(int) $this->chat->getId(), (int) $this->ben->getId()];
        self::assertEquals([new ExtractProjectItemsFromTalkCommand($chat, $ben, $this->idOf('The plumber comes on Friday at 9'))], $this->jobs(ExtractProjectItemsFromTalkCommand::class));
        self::assertEquals([new ExtractProjectItemsCommand($chat, $ben)], $this->jobs(ExtractProjectItemsCommand::class));
    }

    // --- helpers ---

    /**
     * @param list<int>                 $fileIds
     * @param array<string, mixed>|null $limit
     *
     * @return list<array<string, mixed>>
     */
    private function say(User $person, string $text, ?Chat $chat = null, array $fileIds = [], ?StreamTurnOptions $options = null, ?StreamQuote $quote = null, ?int $editOf = null, bool $asksAi = false, ?array $limit = null): array
    {
        // A file that joins a message leaves the entities of the test behind.
        $person = static::getContainer()->get(UserRepository::class)->find($person->getId());
        self::assertInstanceOf(User::class, $person);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'de', clientCountry: 'DE', clientTimezone: 'Europe/Berlin'),
            chatId: (string) ($chat ?? $this->chat)->getId(),
            trackId: (string) ++$this->track,
            input: new StreamUserInput($text, $fileIds, null, $quote, editOf: $editOf, asksAi: $asksAi),
            options: $options ?? new StreamTurnOptions(),
            rateLimitError: $limit,
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }

        return self::events($frames);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function messages(): MessageRepository
    {
        return static::getContainer()->get(MessageRepository::class);
    }

    private function isBusy(): bool
    {
        $run = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        $run?->finish(ChatRun::STATUS_COMPLETE);

        return null === $run;
    }

    /** @return array<string, mixed> */
    private function formatted(int $messageId, User $reader): array
    {
        $message = $this->messages()->find($messageId);
        self::assertInstanceOf(Message::class, $message);

        return static::getContainer()->get(MessageApiFormatter::class)->formatOne($message, (int) $reader->getId());
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private function chatRows(): array
    {
        return array_map(static fn (array $row): array => [$row['BDIRECT'], (int) $row['BAUTHORID'], $row['BSTATUS']], $this->rows($this->chat));
    }

    private function idOf(string $text): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT BID FROM BMESSAGES WHERE BCHATID = ? AND BTEXT = ? ORDER BY BID DESC', [$this->chat->getId(), $text]);
    }

    /** @return list<int> */
    private function answers(): array
    {
        return array_map(intval(...), $this->entityManager()->getConnection()->fetchFirstColumn("SELECT BID FROM BMESSAGES WHERE BCHATID = ? AND BDIRECT = 'OUT' ORDER BY BID", [$this->chat->getId()]));
    }

    /** @return list<string> what everybody sees in the chat */
    private function shown(): array
    {
        $this->entityManager()->clear();

        return array_map(
            static fn (Message $message): string => $message->getText(),
            MessageApiFormatter::visible($this->messages()->findBy(['chatId' => $this->chat->getId()], ['id' => 'ASC'])),
        );
    }

    private function fileOf(User $owner, string $name): int
    {
        $file = (new File())->setUserId((int) $owner->getId())->setFilePath('test/'.$name)->setFileType('pdf')->setFileName($name)->setFileSize(10)->setFileMime('application/pdf')->setStatus('extracted')->setFileText('The niche is 62 cm wide.');
        $this->entityManager()->persist($file);
        $this->entityManager()->flush();

        return (int) $file->getId();
    }
}
