<?php

declare(strict_types=1);

namespace App\Tests\Integration\MessageHandler;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Message\ForwardRunAnswerCommand;
use App\MessageHandler\ForwardRunAnswerCommandHandler;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Message\MessageForwardingService;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The answer of a chat run on its way to WhatsApp: whatever happens to the
 * job, the phone gets each part of the answer once. The rows are real, only
 * the gateway is not.
 */
final class ForwardRunAnswerTest extends KernelTestCase
{
    use CreatesTestEntities;

    private const FIRST_RUN = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const NEXT_RUN = '01JD6R3Z8Y9X7W6V5T4S3R2Q1P';
    private const FIRST_PART = 'Zürich costs 3 €.';

    private int $messageId;

    /** @var list<string> what the phone got */
    private array $sent = [];

    /** @var list<array{run: string, note: string, locked: bool}> how things stood when each part went out */
    private array $atSend = [];

    private bool $gatewayFails = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $owner = $this->createUser('forward-run-answer');
        $chat = $this->persistEntity((new Chat())->setUserId((int) $owner->getId())->setTitle('Prices')->setSource('whatsapp'));
        $this->messageId = (int) $this->persistEntity((new Message())
            ->setUserId((int) $owner->getId())
            ->setChat($chat)
            ->setTrackingId(4245)
            ->setProviderIndex('CHAT_RUN')
            ->setMessageType('WEB')
            ->setDirection('OUT')
            ->setStatus('complete')
            ->setText(self::FIRST_PART))->getId();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM BMESSAGEMETA WHERE BMESSAGEID = ?', [$this->messageId]);
        $this->em->clear();
        $this->removeCreatedEntities();

        parent::tearDown();
    }

    public function testAJobThatComesTwiceSendsOnce(): void
    {
        $this->job(self::FIRST_RUN);
        $this->job(self::FIRST_RUN);

        self::assertSame([self::FIRST_PART], $this->sent);
    }

    /** A gateway that fails halfway may have sent a part, so the answer is not sent again. */
    public function testAnAnswerWhoseSendingFailedIsNotSentAgain(): void
    {
        $this->gatewayFails = true;
        $this->job(self::FIRST_RUN);
        $this->gatewayFails = false;
        $this->job(self::FIRST_RUN);

        self::assertSame([self::FIRST_PART], $this->sent);
    }

    public function testARunThatGoesOnSendsOnlyWhatItAdded(): void
    {
        $this->job(self::FIRST_RUN);
        $this->job(self::NEXT_RUN, self::FIRST_PART."\n\nBern costs 2 €.");
        $this->job(self::FIRST_RUN);

        self::assertSame([self::FIRST_PART, 'Bern costs 2 €.'], $this->sent);
    }

    /** The later answer holds the earlier one, so the earlier job has nothing to add. */
    public function testAnEarlierJobThatComesLateSendsNothing(): void
    {
        $whole = self::FIRST_PART."\n\nBern costs 2 €.";
        $this->job(self::NEXT_RUN, $whole);
        $this->job(self::FIRST_RUN);

        self::assertSame([$whole], $this->sent);
    }

    public function testAnAnswerThatWasDeletedMeanwhileIsNotSent(): void
    {
        $this->em->remove($this->em->find(Message::class, $this->messageId));
        $this->em->flush();

        $this->job(self::FIRST_RUN);

        self::assertSame([], $this->sent);
    }

    private function job(string $runId, string $text = self::FIRST_PART): void
    {
        $channel = $this->createStub(MessageForwardingService::class);
        $channel->method('forwardIfNeeded')->willReturnCallback(function (Chat $chat, string $part) use ($runId): void {
            $connection = $this->em->getConnection();
            $this->sent[] = $part;
            // Only noted here: the job catches what the gateway throws, a failed assertion too.
            $this->atSend[] = [
                'run' => $runId,
                'note' => (string) $connection->fetchOne('SELECT BMETAVALUE FROM BMESSAGEMETA WHERE BMESSAGEID = ? AND BMETAKEY = ?', [$this->messageId, MessageMeta::KEY_FORWARDED]),
                'locked' => $connection->isTransactionActive(),
            ];
            if ($this->gatewayFails) {
                throw new \RuntimeException('The gateway is away.');
            }
        });
        // Every job meets a worker that knows only what is stored.
        $this->em->clear();

        (new ForwardRunAnswerCommandHandler(
            $this->em,
            static::getContainer()->get(MessageRepository::class),
            static::getContainer()->get(ChatRepository::class),
            $channel,
            new NullLogger(),
        ))(new ForwardRunAnswerCommand($runId, $this->messageId, $text, mb_strlen($text)));

        foreach ($this->atSend as ['run' => $run, 'note' => $note, 'locked' => $locked]) {
            self::assertStringStartsWith($run.':', $note, 'The message notes the run before anything is sent.');
            self::assertFalse($locked, 'Nothing waits for the gateway while the row is locked.');
        }
    }
}
