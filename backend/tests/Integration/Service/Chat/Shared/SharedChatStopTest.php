<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Shared\TalkAmongPeople;
use App\Service\Chat\Stream\CancelledTurns;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamRequestRejected;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Media\MediaCancellationStore;
use App\Service\Message\MessageProcessor;
use App\Service\Realtime\SseWriter;
use App\Service\Run\RedisRunKeys;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Two people who are in one chat at the same moment: who can end the answer
 * the other one is waiting for, and whose answer a tracking number names.
 *
 * The flags of a stop live in a cache that outlives a test, so every tracking
 * number is a random one.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatStopTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;
    private ChatRunService $running;
    private int $track;

    /** What happens once, in the middle of the next answer. */
    private ?\Closure $between = null;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        $this->running = $this->rememberRunningAnswers();
        $this->answerInTwoParts();
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben);
        $this->track = random_int(100_000_000_000, 999_999_999_999);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    // --- who can end an answer ---

    public function testAPersonStopsTheirOwnRunningAnswer(): void
    {
        $this->between = function (): void {
            $this->stop($this->ben);
        };

        $events = $this->say($this->ben, 'How wide is the niche?');

        self::assertNotContains('complete', array_column($events, 'status'), 'so a stop is seen between two parts of an answer');
    }

    /**
     * The tracking number of every message in her chats is in the owner's own
     * history. With a message of hers under the same number, anywhere, she
     * passes for the one who asked.
     */
    public function testTheOwnerDoesNotStopTheRunningAnswerToAMember(): void
    {
        $this->said($this->newChat($this->ana), 'Mine.', track: $this->track);
        $this->between = function (): void {
            $this->stop($this->ana);
        };

        $events = $this->say($this->ben, 'How wide is the niche?');

        self::assertSame('complete', end($events)['status'] ?? null, 'his answer is his to stop');
    }

    /** Nobody has a message with this number yet, so naming a chat of their own is enough. */
    public function testAStrangerDoesNotStopAnAnswerThatIsYetToCome(): void
    {
        $dora = $this->newPerson('Dora Lind');
        $this->stop($dora, $this->newChat($dora));

        $events = $this->say($this->ben, 'How wide is the niche?');

        self::assertSame('complete', end($events)['status'] ?? null);
    }

    public function testTheOwnerDoesNotStopAStepOfTheAnswerToAMember(): void
    {
        $this->said($this->newChat($this->ana), 'Mine.', track: $this->track);
        $this->said($this->chat, 'Draw the niche.', $this->ben, track: $this->track);

        try {
            static::getContainer()->get(CancelledTurns::class)->cancelNode($this->ana, ['trackId' => (string) $this->track, 'nodeId' => 'n1', 'chatId' => $this->chat->getId()]);
        } catch (StreamRequestRejected) {
        }

        self::assertFalse(
            static::getContainer()->get(MediaCancellationStore::class)->isCancelled((int) $this->ben->getId(), (string) $this->track, 'n1'),
            'the picture that is made for him goes on',
        );
    }

    /** The button is there until the message is stored, and can be pressed in just that moment. */
    public function testWordsToTheOthersAreNotStopped(): void
    {
        $this->say($this->ben, 'I am away on Friday.', asksAi: false);

        static::getContainer()->get(CancelledTurns::class)->saveReply($this->ben, ['trackId' => (string) $this->track, 'chatId' => $this->chat->getId(), 'content' => '']);

        $said = $this->entityManager()->getRepository(Message::class)->findOneBy(['trackingId' => $this->track, 'direction' => 'IN']);
        self::assertNotNull($said);
        self::assertTrue(TalkAmongPeople::isTalk($said));
        self::assertNotSame('cancelled', $said->getStatus());
    }

    // --- whose answer a number names ---

    public function testARunningAnswerIsNotTakenForAnAnswerOfSomebodyElse(): void
    {
        $this->said($this->chat, 'How wide is the niche?', track: $this->track);
        $hers = $this->said($this->chat, 'Two metres.', null, 'OUT', track: $this->track);
        $key = ChatRunService::ownerKeyForUser((int) $this->ben->getId());
        $this->running->begin($key, (int) $this->chat->getId(), (string) $this->track);

        $active = $this->running->describeActiveForChat((int) $this->chat->getId(), $key);

        self::assertNotNull($active);
        self::assertNotSame($hers->getId(), $active['replyMessageId'], 'what is being written for him does not belong into her answer');
    }

    /** An answer in two parts, with something happening in between. */
    private function answerInTwoParts(): void
    {
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('processStream')->willReturnCallback(function (Message $message, callable $stream): array {
            $this->asked[] = ['message' => (int) $message->getId(), 'person' => Message::personOf($message), 'text' => $message->getText(), 'options' => []];
            $stream('Two ');
            $between = $this->between;
            $this->between = null;
            if (null !== $between) {
                $between($message);
            }
            $stream('metres.');

            return [
                'success' => true,
                'classification' => ['topic' => 'general', 'language' => 'en', 'intent' => 'chat'],
                'response' => ['content' => 'Two metres.', 'metadata' => ['provider' => 'test', 'model' => 'test-model']],
            ];
        });
        static::getContainer()->set(MessageProcessor::class, $processor);
    }

    /** As the button does it; a refusal is as good as a flag nobody reads. */
    private function stop(User $person, ?Chat $chat = null): void
    {
        try {
            static::getContainer()->get(CancelledTurns::class)->stop($person, ['trackId' => (string) $this->track] + (null === $chat ? [] : ['chatId' => $chat->getId()]));
        } catch (StreamRequestRejected) {
        }
    }

    /**
     * @return list<array<string, mixed>> the events of the stream
     */
    private function say(User $person, string $text, bool $asksAi = true): array
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'en', clientCountry: 'DE', clientTimezone: 'Europe/Berlin'),
            chatId: (string) $this->chat->getId(),
            trackId: (string) $this->track,
            input: new StreamUserInput($text, [], null, null, asksAi: $asksAi),
            options: new StreamTurnOptions(),
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }

        return self::events($frames);
    }
}
