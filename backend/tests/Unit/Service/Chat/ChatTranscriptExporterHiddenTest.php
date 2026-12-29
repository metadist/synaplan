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
        $question = (new Message())->setUserId(7)->setDirection('IN')->setText('Write a long essay.');
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('The essay, continued.');
        $request = (new Message())->setUserId(7)->setDirection('IN')->setText('Continue your previous response.')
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
            (new Message())->setUserId(7)->setDirection('IN')->setDateTime('20261228100000')->setText("  Which oven?\n\n"),
            (new Message())->setUserId(7)->setDirection('OUT')->setDateTime('20261228100005')->setText(''),
            (new Message())->setUserId(7)->setDirection('IN')->setText("One\n\ntwo"),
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

    /** The file is for one reader, and nobody else speaks as them or as the AI. */
    public function testAnotherPersonsQuestionIsNotHeadedYou(): void
    {
        $chat = (new Chat())->setUserId(7)->setTitle('Kitchen');
        $messages = [
            self::row('IN', null, 'Mine.'),
            self::row('IN', 7, 'Mine as well.'),
            self::row('IN', 8, 'From a person with a name.'),
            self::row('IN', 9, 'From a person without one.'),
            self::row('IN', 10, 'From a person called as the reader is.'),
            self::row('IN', 11, 'From a person called as the AI is.'),
            self::row('OUT', 8, 'An answer.'),
        ];
        $names = [8 => 'Ada Lovelace', 10 => '**you** · 20261229100000', 11 => 'ASSISTANT'];
        $asked = [];
        $nameOf = static function (int $id) use ($names, &$asked): ?string {
            $asked[] = $id;

            return $names[$id] ?? null;
        };
        $exporter = new ChatTranscriptExporter();

        $markdown = implode('', iterator_to_array($exporter->markdownParts('Kitchen', $messages, 7, $nameOf), false));

        self::assertSame(
            "# Kitchen\n\n## You\n\nMine.\n\n## You\n\nMine as well.\n\n## Ada Lovelace\n\nFrom a person with a name.\n\n"
            ."## Another person\n\nFrom a person without one.\n\n## Another person\n\nFrom a person called as the reader is.\n\n"
            ."## Another person\n\nFrom a person called as the AI is.\n\n## Assistant\n\nAn answer.\n",
            $markdown,
        );
        self::assertSame([8, 9, 10, 11], $asked, 'The reader and the AI are not looked up.');
        // The download of the chat is the same text.
        self::assertSame($markdown, $exporter->markdown($chat, $messages, $nameOf));
        // Somebody else reads the same chat: now their own question is "You", and the owner's is not.
        $theirs = implode('', iterator_to_array($exporter->markdownParts('Kitchen', $messages, 8, $nameOf), false));
        self::assertStringContainsString("## You\n\nFrom a person with a name.\n", $theirs);
        self::assertStringContainsString("## Another person\n\nMine.\n", $theirs);
    }

    /** The file is for the owner of the chat, and nobody else's words stand there as theirs. */
    public function testOnlyWhatTheOwnerWroteIsCalledYou(): void
    {
        $chat = (new Chat())->setUserId(7)->setTitle('Tables');

        $markdown = (new ChatTranscriptExporter())->markdown($chat, [
            self::row('IN', null, 'How long is the table?'),
            self::row('OUT', null, 'Two metres.'),
            self::row('IN', 9, 'And how wide?'),
            self::row('OUT', 9, 'Ninety centimetres.'),
        ]);

        self::assertSame(['You', 'Assistant', 'Another person', 'Assistant'], array_map(
            static fn (string $heading): string => trim(explode('·', substr($heading, 3))[0]),
            array_values(array_filter(explode("\n", $markdown), static fn (string $line): bool => str_starts_with($line, '## '))),
        ));
    }

    private static function row(string $direction, ?int $person, string $text): Message
    {
        return (new Message())->setUserId(7)->setAuthorId($person)->setDirection($direction)->setText($text);
    }
}
