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

    /** A chat of a project holds questions of several people; only the reader's own are theirs. */
    public function testAnotherPersonsQuestionIsNotHeadedYou(): void
    {
        $messages = [
            (new Message())->setUserId(7)->setDirection('IN')->setText('Mine, in my chat.'),
            (new Message())->setUserId(7)->setAuthorId(8)->setDirection('IN')->setText('Written by a member in my chat.'),
            (new Message())->setUserId(9)->setDirection('IN')->setText('From a person without a name.'),
            (new Message())->setUserId(10)->setDirection('IN')->setText('From a person called as the reader is.'),
            (new Message())->setUserId(11)->setDirection('IN')->setText('From a person called as the AI is.'),
            (new Message())->setUserId(8)->setAuthorId(7)->setDirection('IN')->setText('Mine, in the chat of a member.'),
            (new Message())->setUserId(8)->setDirection('OUT')->setText('An answer.'),
        ];
        $names = [8 => 'Ada Lovelace', 10 => 'you', 11 => 'ASSISTANT'];
        $asked = [];
        $nameOf = static function (int $id) use ($names, &$asked): ?string {
            $asked[] = $id;

            return $names[$id] ?? null;
        };
        $exporter = new ChatTranscriptExporter();

        $markdown = implode('', iterator_to_array($exporter->markdownParts('Kitchen', $messages, 7, $nameOf), false));

        self::assertSame(
            "# Kitchen\n\n## You\n\nMine, in my chat.\n\n## Ada Lovelace\n\nWritten by a member in my chat.\n\n"
            ."## Member\n\nFrom a person without a name.\n\n## Member\n\nFrom a person called as the reader is.\n\n"
            ."## Member\n\nFrom a person called as the AI is.\n\n## You\n\nMine, in the chat of a member.\n\n## Assistant\n\nAn answer.\n",
            $markdown,
        );
        self::assertSame([8, 9, 10, 11], $asked, 'The reader and the AI are not looked up.');
        // The export of one chat is its owner's: there every question stays "You".
        self::assertSame(6, substr_count($exporter->markdown(new Chat(), $messages), "## You\n"));
        $unnamed = implode('', iterator_to_array($exporter->markdownParts(null, $messages, 7), false));
        self::assertSame([2, 4], [substr_count($unnamed, "## You\n"), substr_count($unnamed, "## Member\n")]);
    }
}
