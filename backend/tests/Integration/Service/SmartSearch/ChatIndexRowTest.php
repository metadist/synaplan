<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\SmartSearch;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Message\SearchIndexMessage;
use App\MessageHandler\SearchIndexMessageHandler;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use App\Service\Telegram\TelegramMessageStore;
use App\Service\Voice\VoiceTranscriptWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A chat's index row is built from its title and first questions. When the
 * text of a stored question changes, the row follows. Every refresh the
 * index listener queues runs through the real handler against the database.
 */
final class ChatIndexRowTest extends KernelTestCase
{
    /** The handler retries an invisible deferred item a few times; this bounds the loop. */
    private const MAX_ROUNDS = 6;

    private EntityManagerInterface $em;
    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->transport = static::getContainer()->get('messenger.transport.async_index');
        $this->transport->reset();
    }

    public function testAnEditedTelegramQuestionReplacesItsOldTextInTheIndex(): void
    {
        $owner = $this->user('index-edit');
        $chat = $this->chat($owner, 'Trip planning');
        $question = $this->question($chat, $owner, 'What is the travel budget for Lisbon');
        $this->runQueuedRefreshes();
        self::assertStringContainsString('travel budget', (string) $this->body($chat));

        static::getContainer()->get(TelegramMessageStore::class)->recordEdit($question, 'What is the trade fair budget for Porto');
        $this->runQueuedRefreshes();

        $body = (string) $this->body($chat);
        self::assertStringContainsString('trade fair budget for Porto', $body);
        self::assertStringNotContainsString('Lisbon', $body);
    }

    /**
     * A spoken question is stored when it is handed over, and the longer
     * transcript of the closed turn then replaces that text.
     */
    public function testAMergedVoiceQuestionReplacesItsShortVersionInTheIndex(): void
    {
        $owner = $this->user('index-voice');
        $chat = $this->chat($owner, 'Dinner plans');
        $session = (new VoiceSession())
            ->setUserId((int) $owner->getId())
            ->setChatId($chat->getId())
            ->setProvider('openai')
            ->setStatus('live');
        $this->em->persist($session);
        $this->em->flush();
        $writer = static::getContainer()->get(VoiceTranscriptWriter::class);

        $handedOver = $writer->record($session, [['role' => 'user', 'text' => 'Book a table', 'startMs' => 0, 'endMs' => 900]], title: false);
        $this->runQueuedRefreshes();
        $merged = $writer->record($session, [['role' => 'user', 'text' => 'Book a table for two in Alfama tonight', 'startMs' => 0, 'endMs' => 2400]], title: false);
        $this->runQueuedRefreshes();

        self::assertNotNull($handedOver?->getId());
        self::assertSame($handedOver->getId(), $merged?->getId(), 'The closed turn must update the stored question, not add one.');
        self::assertSame('Book a table for two in Alfama tonight', $this->body($chat));
    }

    /** A question changes its status many times while it is answered; only its text feeds the row. */
    public function testAQuestionWhoseTextStaysTheSameQueuesNoRefresh(): void
    {
        $owner = $this->user('index-status');
        $question = $this->question($this->chat($owner, 'Garden'), $owner, 'When do tulips need planting');
        $this->runQueuedRefreshes();

        $question->setStatus('processing');
        $this->em->flush();

        self::assertSame([], array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->transport->getSent()),
            static fn (object $message): bool => $message instanceof SearchIndexMessage,
        ));
    }

    /**
     * Hands every queued index refresh to the handler, including the retries
     * it queues itself, as the worker would.
     */
    private function runQueuedRefreshes(): void
    {
        $handler = static::getContainer()->get(SearchIndexMessageHandler::class);
        for ($round = 0; $round < self::MAX_ROUNDS; ++$round) {
            $messages = array_values(array_filter(
                array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->transport->getSent()),
                static fn (object $message): bool => $message instanceof SearchIndexMessage,
            ));
            $this->transport->reset();
            if ([] === $messages) {
                return;
            }
            foreach ($messages as $message) {
                $handler($message);
            }
        }
    }

    private function body(Chat $chat): ?string
    {
        $body = $this->em->getConnection()->fetchOne(
            'SELECT BBODY FROM BSEARCHINDEX WHERE BUSERID = :userId AND BKIND = :kind AND BREFID = :refId',
            ['userId' => $chat->getUserId(), 'kind' => ChatDocumentSource::KIND, 'refId' => (string) $chat->getId()],
        );

        return false === $body ? null : (string) $body;
    }

    private function user(string $prefix): User
    {
        $user = (new User())
            ->setMail($prefix.'-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function chat(User $owner, string $title): Chat
    {
        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle($title);
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function question(Chat $chat, User $writer, string $text): Message
    {
        $message = (new Message())
            ->setUserId((int) $writer->getId())
            ->setChat($chat)
            ->setTrackingId(random_int(1, \PHP_INT_MAX))
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText($text)
            ->setDirection('IN')
            ->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
