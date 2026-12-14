<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use PHPUnit\Framework\TestCase;

/**
 * The classic chat prompt tells the model to ask for a rephrased request
 * when the person wants a file. A run makes the file itself, and a weaker
 * model follows the first rule it reads: the old rule must not reach a run.
 */
final class ChatLoopPromptTest extends TestCase
{
    public function testTheGeneralPromptStillHoldsTheRuleTheRunSwaps(): void
    {
        self::assertStringContainsString(PromptCatalog::GENERAL_FILE_RULE, $this->general(), 'the rule drifted from its constant: the run would keep the classic rule');
    }

    public function testARunReadsItsOwnFileRuleInPlaceOfTheClassicOne(): void
    {
        $system = $this->system($this->general());

        self::assertStringNotContainsString('ask
   them to rephrase', $system);
        self::assertStringNotContainsString('this turn cannot attach a file (never invent one)', $system);
        self::assertStringNotContainsString('create/generate', $system, 'a weaker model reads those words as the rule for every file');
        self::assertStringContainsString(ChatLoopPrompt::FILE_RULE, $system);
        self::assertStringContainsString('2. NEVER claim you have done something you did not do.', $system, 'the rules around it stay');
        self::assertStringContainsString("4. If the user asks for current information you don't have", $system);
    }

    public function testTheFileRuleSendsAPictureAFilmOrSpeechToItsTool(): void
    {
        $system = $this->system($this->general());

        self::assertStringContainsString('create_image', $system);
        self::assertStringContainsString('create_video or create_speech', $system);
        self::assertStringNotContainsString('A picture, a video, audio or a calendar invite is not made by a tool', $system, 'the run has tools for these now');
    }

    public function testAPromptWithoutTheClassicRuleIsLeftAsItIs(): void
    {
        $system = $this->system('You are the helpdesk of Acme.');

        self::assertStringStartsWith('You are the helpdesk of Acme.', $system);
        self::assertStringNotContainsString(ChatLoopPrompt::FILE_RULE, $system);
        self::assertStringContainsString('call create_document yourself in this answer', $system, 'the loop rules still say who makes the file');
    }

    private function system(string $base): string
    {
        $state = new ChatRunState('run-1', 7, 9, null, 'anthropic', 'm', 'en', $base, [], 1);

        return ChatLoopPrompt::system($state, new ChatRunScope($this->createStub(User::class), $this->createStub(Chat::class), null));
    }

    private function general(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if ('general' === $entry['topic']) {
                return $entry['prompt'];
            }
        }
        self::fail('The general prompt is not in the catalog.');
    }
}
