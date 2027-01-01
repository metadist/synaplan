<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\ClaudeCodeTurnText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaudeCodeTurnTextTest extends TestCase
{
    public function testStripsTheAttributionPrefixAndKeepsTheTask(): void
    {
        $raw = "Attribution for git commits and pull requests you create from here on:\n"
            ."Co-Authored-By: Claude <noreply@anthropic.com>\n"
            .'Lies notes.txt und todo.txt und schreibe eine kurze Zusammenfassung.';

        self::assertSame(
            'Lies notes.txt und todo.txt und schreibe eine kurze Zusammenfassung.',
            ClaudeCodeTurnText::visibleRequest($raw),
        );
    }

    public function testDropsATitleSideRequest(): void
    {
        $raw = 'Write the title in the predominant language of the conversation. Reply with JSON.';

        self::assertSame('', ClaudeCodeTurnText::visibleRequest($raw));
    }

    public function testDropsTheSideRequestsOfKiloCode(): void
    {
        self::assertSame('', ClaudeCodeTurnText::visibleRequest("Generate a title for this conversation:\n\n1. fix the bug"));
        self::assertSame('', ClaudeCodeTurnText::visibleRequest("Here is the conversation so far:\n\n<conversation>\n[User]: fix the bug\n</conversation>\n\nCreate a new anchored summary."));
        self::assertSame('', ClaudeCodeTurnText::visibleRequest("Generate a title for this conversation:\n"), 'OpenCode sends the conversation after it');
    }

    #[DataProvider('requestsForATitle')]
    public function testKeepsARequestThatOnlyStartsLikeASideRequest(string $request): void
    {
        self::assertSame($request, ClaudeCodeTurnText::visibleRequest($request));
    }

    /** @return iterable<string, array{string}> */
    public static function requestsForATitle(): iterable
    {
        yield 'for something else' => ['Generate a title for my blog post.'];
        yield 'for this conversation, with a topic' => ['Generate a title for this conversation about HTTP caching.'];
        yield 'with a colon and the topic behind it' => ['Generate a title for this conversation: it should name HTTP caching.'];
        yield 'as a sentence' => ['Generate a title for this conversation'];
        yield 'about a conversation of their own' => ['Here is the conversation so far: I asked, he refused. What now?'];
    }

    public function testDropsSuggestionMode(): void
    {
        self::assertSame('', ClaudeCodeTurnText::visibleRequest('[SUGGESTION MODE: offer three next steps]'));
    }

    public function testDropsASystemReminderThatHasNoRequest(): void
    {
        $raw = "<system-reminder>\nThe user opened a file.\n</system-reminder>";

        self::assertSame('', ClaudeCodeTurnText::visibleRequest($raw));
    }

    public function testDropsTheEnvironmentKiloCodeAdds(): void
    {
        $sent = "fix the bug\n\n<environment_details>\nMessage time: 2026-12-31T17:21:29Z\nWorking directory: /home/ada/shop\n</environment_details>";

        self::assertSame('fix the bug', ClaudeCodeTurnText::visibleRequest($sent));
    }

    public function testKeepsAnOrdinaryRequest(): void
    {
        self::assertSame('Explain HTTP caching.', ClaudeCodeTurnText::visibleRequest('Explain HTTP caching.'));
    }
}
