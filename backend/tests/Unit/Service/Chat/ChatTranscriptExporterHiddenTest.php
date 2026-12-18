<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Chat\ChatTranscriptExporter;
use PHPUnit\Framework\TestCase;

final class ChatTranscriptExporterHiddenTest extends TestCase
{
    public function testTheContinueRequestIsLeftOutOfTheExport(): void
    {
        $chat = (new Chat())->setTitle('Essay');
        $question = (new Message())->setDirection('IN')->setText('Write a long essay.');
        $answer = (new Message())->setDirection('OUT')->setText('The essay, continued.');
        $request = (new Message())->setDirection('IN')->setText('Continue your previous response.')
            ->setStatus(Message::STATUS_HIDDEN);

        $markdown = (new ChatTranscriptExporter())->markdown($chat, [$question, $answer, $request]);

        self::assertStringContainsString('Write a long essay.', $markdown);
        self::assertStringContainsString('The essay, continued.', $markdown);
        self::assertStringNotContainsString('Continue your previous response.', $markdown);
    }
}
