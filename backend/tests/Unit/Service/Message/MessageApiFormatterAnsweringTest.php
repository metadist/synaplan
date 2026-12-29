<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\Entity\Message;
use App\Service\Message\MessageApiFormatter;
use App\Service\Message\MessageVersionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A shared chat is answering only while a turn its reader can see is still
 * running. A row the reader never sees must not keep the page waiting.
 */
final class MessageApiFormatterAnsweringTest extends TestCase
{
    public function testAnUnfinishedAnswerTheReaderSeesCounts(): void
    {
        self::assertTrue(MessageApiFormatter::isAnswering([
            $this->message('IN', 'complete'),
            $this->message('OUT', 'processing'),
        ]));
    }

    public function testAQueuedQuestionCounts(): void
    {
        self::assertTrue(MessageApiFormatter::isAnswering([$this->message('IN', 'queued')]));
        self::assertTrue(MessageApiFormatter::isAnswering([$this->message('IN', 'waiting')]));
    }

    public function testFinishedFailedAndCancelledTurnsDoNot(): void
    {
        self::assertFalse(MessageApiFormatter::isAnswering([
            $this->message('IN', 'complete'),
            $this->message('OUT', 'complete'),
            $this->message('IN', 'error'),
            $this->message('OUT', 'cancelled'),
            $this->message('OUT', ''),
        ]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hiddenRows(): iterable
    {
        yield 'another version of the answer' => [MessageVersionService::VERSION_SELECTED, '0'];
        yield 'an edited-away question' => [MessageVersionService::EDIT_SELECTED, '0'];
        yield 'an inactive branch' => [MessageVersionService::BRANCH_INACTIVE, '1'];
    }

    #[DataProvider('hiddenRows')]
    public function testAnUnfinishedRowTheReaderDoesNotSeeDoesNotCount(string $key, string $value): void
    {
        $hidden = $this->message('OUT', 'processing');
        $hidden->setMeta($key, $value);

        self::assertFalse(MessageApiFormatter::isAnswering([
            $this->message('IN', 'complete'),
            $this->message('OUT', 'complete'),
            $hidden,
        ]));
    }

    private function message(string $direction, string $status): Message
    {
        $message = new Message();
        $message->setDirection($direction);
        $message->setStatus($status);
        $message->setText('IN' === $direction ? 'Which partners first?' : '');
        $message->setUnixTimestamp(1_796_941_516);

        return $message;
    }
}
