<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunCitationNote;
use App\Service\Chat\Loop\ChatRunNumberedSources;
use App\Service\Chat\Loop\ChatRunSearchResults;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ChatRunCitationNoteTest extends TestCase
{
    #[TestWith(['anthropic', false, ChatRunSearchResults::NOTE])]
    #[TestWith(['Anthropic', false, ChatRunSearchResults::NOTE])]
    #[TestWith(['anthropic', true, ChatRunNumberedSources::NOTE])]
    #[TestWith(['openai', false, ChatRunNumberedSources::NOTE])]
    #[TestWith([null, false, ChatRunNumberedSources::NOTE])]
    public function testTheNoteOfTheModelEndsTheSystemPrompt(?string $provider, bool $toolsAsText, string $note): void
    {
        $citation = ChatRunCitationNote::for($provider, $toolsAsText);

        self::assertSame(ChatRunSearchResults::NOTE === $note, $citation->claude);
        self::assertSame(
            [['role' => 'system', 'content' => "Base prompt.\n\n".$note], ['role' => 'user', 'content' => 'Hi']],
            $citation->onto([['role' => 'system', 'content' => "Base prompt.\n"], ['role' => 'user', 'content' => 'Hi']]),
        );
    }

    public function testACallWithoutASystemPromptStaysAsItIs(): void
    {
        $messages = [['role' => 'user', 'content' => 'Hi']];

        self::assertSame($messages, ChatRunCitationNote::for('anthropic', false)->onto($messages));
    }
}
