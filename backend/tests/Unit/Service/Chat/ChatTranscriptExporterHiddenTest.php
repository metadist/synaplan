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

    /** The export of a project writes a chat piece by piece; the text has to be the one of the chat's own export. */
    public function testThePiecesAreTheWholeText(): void
    {
        $chat = (new Chat())->setTitle('Kitchen');
        $messages = [
            (new Message())->setDirection('IN')->setDateTime('20261228100000')->setText("  Which oven?\n\n"),
            (new Message())->setDirection('OUT')->setDateTime('20261228100005')->setText(''),
            (new Message())->setDirection('IN')->setText("One\n\ntwo"),
        ];
        $exporter = new ChatTranscriptExporter();

        $pieces = iterator_to_array($exporter->markdownParts('Kitchen', $messages), false);

        $expected = "# Kitchen\n\n## You · 20261228100000\n\nWhich oven?\n\n"
            ."## Assistant · 20261228100005\n\n\n\n## You\n\nOne\n\ntwo\n";
        self::assertCount(4, $pieces);
        self::assertSame($expected, implode('', $pieces));
        self::assertSame($expected, $exporter->markdown($chat, $messages));
        self::assertSame("# Chat\n", $exporter->markdown(new Chat(), []));
    }
}
