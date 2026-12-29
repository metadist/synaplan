<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatRunFileTools;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Project\ProjectTableCounts;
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
        self::assertStringContainsString('4. If the answer needs current information', $system, 'the run reads its own search rule in the same place');
    }

    public function testTheFileRuleSendsAPictureAFilmOrSpeechToItsTool(): void
    {
        $system = $this->system($this->general());

        self::assertStringContainsString('create_image', $system);
        self::assertStringContainsString('create_video or create_speech', $system);
        self::assertStringNotContainsString('A picture, a video, audio or a calendar invite is not made by a tool', $system, 'the run has tools for these now');
    }

    /** The rule once sent every calendar invite to the capability block: a weaker model then asked instead of making the entry. */
    public function testTheFileRuleSendsAnAppointmentToItsTool(): void
    {
        self::assertMatchesRegularExpression('/An appointment or a calendar invite: make it\s+yourself with add_to_calendar/', ChatLoopPrompt::FILE_RULE);
        self::assertDoesNotMatchRegularExpression('/calendar\s+invite: check/', ChatLoopPrompt::FILE_RULE);
    }

    public function testCodeIsRunBeforeItIsSaidThatItCannotRun(): void
    {
        self::assertStringContainsString('compute something exactly that no other tool computes, call run_code. Only when no run_code tool is listed, say', ChatLoopPrompt::rules());
    }

    public function testAPromptWithoutTheClassicRuleIsLeftAsItIs(): void
    {
        $system = $this->system('You are the helpdesk of Acme.');

        self::assertStringStartsWith('You are the helpdesk of Acme.', $system);
        self::assertStringNotContainsString(ChatLoopPrompt::FILE_RULE, $system);
        self::assertStringContainsString('call create_document yourself in this answer', $system, 'the loop rules still say who makes the file');
    }

    public function testARunSearchesItselfAndLinksWhatItFound(): void
    {
        self::assertStringContainsString(PromptCatalog::GENERAL_SEARCH_RULE, $this->general(), 'the rule drifted from its constant: the run would keep the classic rule');

        $system = $this->system($this->general());

        self::assertStringNotContainsString('The system handles web search', $system, 'runs answered from the web without a single link');
        self::assertStringContainsString(ChatLoopPrompt::SEARCH_RULE, $system);
        self::assertStringContainsString('A list of sources at the end, a bare URL or a site name in brackets does not replace it.', $system);
        self::assertStringContainsString('A linked sentence says only what its page says', $system, 'answers tied an affiliation from memory to the press release link');
        self::assertStringContainsString('Link only pages a tool showed you in this', $system, 'an answer without a search linked pages from an earlier chat, and no check ran');
        self::assertStringContainsString('even when an earlier conversation already holds the answer', $system, '"search the web" was answered from an earlier chat without a search');
    }

    public function testAProjectsCountsTellARunToComputeWhatIsNotListed(): void
    {
        $block = "## Tables counted by the server\n### kunden.csv\nRows: 940\n\n".ProjectTableCounts::RULE."\n";
        $messages = [
            ['role' => 'system', 'content' => 'You help.'],
            ['role' => 'user', 'content' => 'How many?'.$block],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => $block], ['type' => 'image_url', 'image_url' => ['url' => 'x']]]],
        ];
        $with = [['type' => 'function', 'function' => ['name' => ChatRunFileTools::QUERY_TABLE]]];

        $read = ChatLoopPrompt::withTableRule($messages, $with);

        self::assertStringContainsString(ChatLoopPrompt::TABLE_RULE, $read[1]['content']);
        self::assertStringNotContainsString('say that you cannot count it', $read[1]['content']);
        self::assertStringContainsString(ChatLoopPrompt::TABLE_RULE, $read[2]['content'][0]['text']);
        self::assertSame($messages[2]['content'][1], $read[2]['content'][1]);
        self::assertStringContainsString('query_table', ChatLoopPrompt::TABLE_RULE);
        // Without the tool the classic rule stays: it is the only true one then.
        self::assertSame($messages, ChatLoopPrompt::withTableRule($messages, [['type' => 'function', 'function' => ['name' => 'web_search']]]));
    }

    public function testARunWithoutCodeSaysSoAndShowsItsArithmetic(): void
    {
        $rules = ChatLoopPrompt::rules();

        self::assertStringContainsString('no run_code tool is listed, say in one short sentence that code cannot run in this chat', $rules, 'a guest asking for code got a silent estimate with a wrong digit');
        self::assertStringContainsString('show the calculation step by step and check each number', $rules);
        self::assertStringContainsString('never a number before the step that computes it', $rules, 'the answer stated a wrong total before its own working');
    }

    public function testARunNamesTheTurnsLanguageAndFallsBackToThePersonsMessage(): void
    {
        foreach (['de', 'de-DE', 'pt_BR', ' DE '] as $code) {
            self::assertStringStartsWith('The person writes in '.('pt_BR' === $code ? 'Portuguese' : 'German').'.', ChatLoopPrompt::language($code));
        }
        self::assertStringContainsString('The person writes in English.', $this->system('You help.'));
        self::assertStringContainsString('or they ask for another language', ChatLoopPrompt::language('de'), '"Fass das auf Englisch zusammen" is a German message that asks for English');

        foreach (['auto', '', 'xx', 'est', 'fil', 'deu', 'German'] as $unknown) {
            $line = ChatLoopPrompt::language($unknown);
            self::assertStringStartsWith('Write your final answer and every question for the person in the language of their own latest message', $line, $unknown.' is not read as a language: "est" would be Spanish');
            self::assertStringEndsWith(ChatLoopPrompt::NOTES_ARE_NOT_THE_PERSON, $line);
        }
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
