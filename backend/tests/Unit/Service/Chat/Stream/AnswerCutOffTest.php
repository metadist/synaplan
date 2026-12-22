<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\File\DataUrlFixer;
use App\Service\Message\MessageApiFormatter;
use PHPUnit\Framework\TestCase;

/**
 * An answer stays continuable for as long as it is cut off, also in the
 * stored row a reload reads.
 */
final class AnswerCutOffTest extends TestCase
{
    public function testTheMarkStaysThroughEveryCutOffAndGoesWithTheLastPart(): void
    {
        $answer = $this->message('OUT');
        self::assertFalse($this->row($answer)['truncated']);

        self::assertTrue(AnswerCutOff::record($answer, 'length'));
        self::assertTrue($this->row($answer)['truncated']);

        self::assertFalse(AnswerCutOff::record($answer, 'length'), 'a second cut-off changes nothing');
        self::assertTrue($this->row($answer)['truncated']);

        self::assertTrue(AnswerCutOff::record($answer, 'stop'));
        self::assertFalse($this->row($answer)['truncated']);
    }

    public function testACompleteAnswerStoresNothing(): void
    {
        $answer = $this->message('OUT');

        self::assertFalse(AnswerCutOff::record($answer, 'stop'));
        self::assertFalse(AnswerCutOff::record($answer, null));
        self::assertCount(0, $answer->getMetadata());
    }

    public function testAPubliclySharedChatDoesNotOfferItToItsReader(): void
    {
        $answer = $this->message('OUT')->setStatus('complete');
        AnswerCutOff::record($answer, 'length');

        self::assertFalse($this->formatter()->formatManyForPublicShare([$answer])[0]['truncated']);
    }

    public function testAQuestionIsNeverCutOff(): void
    {
        $question = $this->message('IN');
        $question->setMeta('truncated', '1');

        self::assertFalse($this->row($question)['truncated']);
    }

    /** @return array<string, mixed> */
    private function row(Message $message): array
    {
        return $this->formatter()->format($message);
    }

    private function formatter(): MessageApiFormatter
    {
        return new MessageApiFormatter(
            $this->createStub(MessageRepository::class),
            $this->createStub(SearchResultRepository::class),
            $this->createStub(DataUrlFixer::class),
            $this->createStub(ProviderDiagnosticsAccess::class),
        );
    }

    private function message(string $direction): Message
    {
        $message = (new Message())->setDirection($direction)->setText('Half an');
        $message->setUnixTimestamp(1_720_000_000);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 4242);

        return $message;
    }
}
