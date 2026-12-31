<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\GuestSession;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\WidgetSession;
use App\Repository\TypedTextRepository;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamAgain;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnPreparer;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\MessageProcessor;
use App\Service\Realtime\SseWriter;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Who wrote a message is stored with it: the signed-in person who sent it.
 * A widget visitor and a guest have no account of their own, and an answer
 * has no author. The model is scripted, everything around it is real.
 */
#[AllowMockObjectsWithoutExpectations]
final class TurnAuthorTest extends KernelTestCase
{
    use CreatesTestEntities;

    private User $person;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->person = $this->createUser('turn-author');
        $this->chat = $this->persistEntity((new Chat())->setUserId((int) $this->person->getId())->setTitle('Who wrote it'));
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        foreach ($this->em->getRepository(Message::class)->findBy(['chatId' => $this->chat->getId()]) as $message) {
            $this->em->remove($message);
        }
        $this->em->flush();
        $this->removeCreatedEntities();

        parent::tearDown();
    }

    public function testAPersonsMessageAndItsAnswerNameThem(): void
    {
        $processor = $this->createMock(MessageProcessor::class);
        $processor->method('processStream')->willReturnCallback(static function (Message $message, callable $stream): array {
            $stream('Hello.');

            return [
                'success' => true,
                'classification' => ['topic' => 'general', 'language' => 'en', 'intent' => 'chat'],
                'response' => ['content' => 'Hello.', 'metadata' => ['provider' => 'test', 'model' => 'test-model']],
            ];
        });
        static::getContainer()->set(MessageProcessor::class, $processor);

        $this->quietly(fn (SseWriter $sse) => static::getContainer()->get(ChatStreamOrchestrator::class)->run($this->turn(new StreamCaller($this->person, 'en')), $sse));

        $person = (int) $this->person->getId();
        self::assertSame([
            ['BDIRECT' => 'IN', 'BUSERID' => $person, 'BAUTHORID' => $person],
            ['BDIRECT' => 'OUT', 'BUSERID' => $person, 'BAUTHORID' => $person],
        ], $this->rows());
    }

    public function testAWidgetVisitorAndAGuestAreNotTakenForTheAccountTheyWriteUnder(): void
    {
        $chatId = (int) $this->chat->getId();
        $visitor = (new WidgetSession())->setWidgetId('wdg_author')->setSessionId('author-visitor')->setChatId($chatId);
        $guest = $this->persistEntity((new GuestSession())->setSessionId(bin2hex(random_bytes(16)))->setChatId($chatId));

        foreach ([
            new StreamCaller($this->person, 'en', widgetSession: $visitor),
            new StreamCaller($this->person, 'en', guestSession: $guest),
        ] as $caller) {
            $this->store($this->turn($caller));
        }

        $stored = ['BDIRECT' => 'IN', 'BUSERID' => (int) $this->person->getId(), 'BAUTHORID' => null];
        self::assertSame([$stored, $stored], $this->rows());
    }

    /**
     * The person typed the first of these. The second repeats a question that
     * may have been a mail, and the third quotes the end of the answer.
     */
    public function testOnlyANewMessageVouchesForItsAddresses(): void
    {
        $caller = new StreamCaller($this->person, 'en');
        $this->store($this->turn($caller, new StreamUserInput('Logo: https://example.com/typed.png')));
        $this->store($this->turn($caller, new StreamUserInput('Logo: https://example.com/again.png'), new StreamTurnOptions(modelId: '1', again: new StreamAgain())));
        $answer = $this->persistEntity((new Message())->setUserId((int) $this->person->getId())->setChat($this->chat)->setTrackingId(1)->setDirection('OUT')->setText('See https://example.com/answer.png for more of'));
        AnswerCutOff::record($answer, 'length');
        $this->em->flush();
        $this->store($this->turn($caller, new StreamUserInput('', continueMessageId: (string) $answer->getId())));

        self::assertSame(3, $this->em->getRepository(Message::class)->count(['chatId' => $this->chat->getId(), 'direction' => 'IN']));
        self::assertSame(['Logo: https://example.com/typed.png'], static::getContainer()->get(TypedTextRepository::class)->latest((int) $this->person->getId(), (int) $this->chat->getId(), 10));
    }

    public function testAMessageThatIsNotLoadedYetNamesItsAuthor(): void
    {
        $owner = (int) $this->person->getId();
        $message = (new Message())
            ->setUserId($owner)
            ->setAuthorId($owner + 1)
            ->setChat($this->chat)
            ->setTrackingId(4242)
            ->setDirection('IN')
            ->setText('Two metres.');
        $this->em->persist($message);
        $this->em->flush();
        $id = $message->getId();

        $this->em->clear();
        $reference = $this->em->getReference(Message::class, $id);
        self::assertTrue($this->em->isUninitializedObject($reference));
        self::assertSame($owner + 1, Message::personOf($reference));

        $this->em->clear();
        $copy = (new Message())->forTurnOf($this->em->getReference(Message::class, $id));
        self::assertSame([$owner, $owner + 1], [$copy->getUserId(), Message::personOf($copy)]);
    }

    private function store(StreamTurnRequest $turn): void
    {
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $this->quietly(static function (SseWriter $sse) use ($turn, $state): void {
            $preparer = static::getContainer()->get(StreamTurnPreparer::class);
            self::assertTrue($preparer->admit($sse, $turn, $state));
            $preparer->prepare($sse, $turn, $state);
        });
    }

    private function turn(StreamCaller $caller, StreamUserInput $input = new StreamUserInput('Who measures the niche?'), StreamTurnOptions $options = new StreamTurnOptions()): StreamTurnRequest
    {
        return new StreamTurnRequest(
            caller: $caller,
            chatId: (string) $this->chat->getId(),
            trackId: '4242',
            input: $input,
            options: $options,
        );
    }

    /**
     * @param callable(SseWriter): mixed $write
     */
    private function quietly(callable $write): void
    {
        ob_start();
        try {
            $write(new SseWriter(captureMode: true));
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT BDIRECT, BUSERID, BAUTHORID FROM BMESSAGES WHERE BCHATID = ? ORDER BY BID',
            [$this->chat->getId()],
        );
    }
}
