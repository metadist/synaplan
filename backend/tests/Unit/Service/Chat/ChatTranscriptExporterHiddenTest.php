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

    /** The file is for the owner of the chat, and nobody else's words stand there as theirs. */
    public function testOnlyWhatTheOwnerWroteIsCalledYou(): void
    {
        $chat = (new Chat())->setUserId(7)->setTitle('Tables');
        $row = static fn (string $direction, ?int $person, string $text): Message => (new Message())->setUserId(7)->setAuthorId($person)->setDirection($direction)->setText($text);

        $markdown = (new ChatTranscriptExporter())->markdown($chat, [
            $row('IN', null, 'How long is the table?'),
            $row('OUT', null, 'Two metres.'),
            $row('IN', 9, 'And how wide?'),
            $row('OUT', 9, 'Ninety centimetres.'),
        ]);

        self::assertSame(['You', 'Assistant', 'Another person', 'Assistant'], array_map(
            static fn (string $heading): string => trim(explode('·', substr($heading, 3))[0]),
            array_values(array_filter(explode("\n", $markdown), static fn (string $line): bool => str_starts_with($line, '## '))),
        ));
    }
}
