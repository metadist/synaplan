<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\Entity\Message;
use App\Service\Message\MessageApiFormatter;
use PHPUnit\Framework\TestCase;

/**
 * The request behind "Continue response" is stored hidden. A reader of the
 * chat (the shared page, its preview text) never sees it.
 */
final class MessageApiFormatterHiddenTest extends TestCase
{
    public function testAHiddenRequestIsNotVisible(): void
    {
        $question = (new Message())->setDirection('IN')->setText('Write a long essay.')->setStatus('complete');
        $answer = (new Message())->setDirection('OUT')->setText('The essay, continued.')->setStatus('complete');
        $request = (new Message())->setDirection('IN')->setText('Continue your previous response.')
            ->setStatus(Message::STATUS_HIDDEN);
        $request->setStatus('complete');

        self::assertSame([$question, $answer], MessageApiFormatter::visible([$question, $answer, $request]));
    }
}
