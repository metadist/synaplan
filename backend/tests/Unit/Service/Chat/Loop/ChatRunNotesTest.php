<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatLoopPrompt;
use App\Service\Chat\Loop\ChatRunCostGuard;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunModelFailed;
use App\Service\Chat\Loop\ChatRunNotes;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\TranscriptCompactor;

/**
 * Notes and compaction of a long run (03 §1.5): the older part of the
 * transcript becomes notes, a fact survives two compactions, the IDs the run
 * saw stay usable, notes never hold image data, and a failed compaction
 * drops the older steps and the run goes on.
 */
final class ChatRunNotesTest extends ChatLoopCase
{
    /** A window of 4,000 tokens: 70 % is reached at about 11,200 characters, some ten working steps. */
    private const WINDOW = 4_000;

    private const FACT = 'Message 10 says the hob costs 749 euros.';

    public function testAFactFromMessageTenIsStillThereAfterTwoCompactions(): void
    {
        $this->tools->echo = true;
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 24), ScriptedChatRunModel::says('The hob costs 749 euros.')]),
            [
                $this->notes(['goal' => 'Find the price of the hob.', 'facts' => [['text' => self::FACT, 'ref' => 'message 10']]]),
                $this->notes(['goal' => 'Find the price of the hob.', 'facts' => [['text' => self::FACT, 'ref' => 'message 10'], ['text' => 'The oven is 1,200 euros.']]]),
            ],
        ));
        $state = $this->open();

        $this->drain(80);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertGreaterThanOrEqual(2, $stored->compactions);
        self::assertCount($stored->compactions, $model->compactions);
        self::assertSame($stored->compactions, \count(array_keys($this->eventNames($state->runId), ChatRunEvents::NOTES, true)));
        // The second compaction was given the first notes; the last call sees the fact in its system prompt.
        self::assertStringContainsString(self::FACT, $model->compactions[1]['messages'][1]['content']);
        self::assertSame(TranscriptCompactor::MAX_TOKENS, $model->compactions[0]['maxTokens']);
        $calls = $model->work->calls;
        self::assertCount(1 + $stored->compactions, array_keys(array_column($calls, 'repeats'), 0, true), 'the first call and the one after each compaction send a new prompt');
        self::assertStringContainsString(self::FACT, $calls[\count($calls) - 1]['messages'][0]['content']);
        // The person's question is kept word for word, the older steps are gone.
        self::assertSame(['role' => 'user', 'content' => 'What changed in the release?'], $stored->messages[0]);
        self::assertLessThan(15, \count(array_filter($stored->messages, static fn (array $m): bool => 'assistant' === $m['role'])));
        self::assertNotNull($stored->notes);
        self::assertSame(self::FACT, $stored->notes->facts[0]['text']);
    }

    public function testFoldedIdsStayInTheNotesAndPicturesStayCounted(): void
    {
        $this->tools->echo = true;
        $this->tools->results['read_document'] = "File: plan.pdf\nfile_id: 4711\nCharacters 0–10 of 10.\n\nkitchen";
        $this->tools->results['conversation_search'] = "message 812 · the person · 2026-11-20 10:00\nThe budget is 5,000.";
        $this->analyzed = [4711];
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[
                new ChatRunReply(str_repeat('Reading. ', 100), [['id' => 'doc', 'name' => 'read_document', 'args' => ['file_id' => 4711]]], 1_000),
                new ChatRunReply(str_repeat('Reading. ', 100), [['id' => 'msg', 'name' => 'conversation_search', 'args' => ['query' => 'budget']]], 1_000),
                ...$this->working('a', 12),
                ScriptedChatRunModel::says('Done.'),
            ]),
            // The model forgot both IDs.
            [$this->notes(['goal' => 'Plan the kitchen.'])],
        ));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertGreaterThanOrEqual(1, $stored->compactions);
        self::assertNotNull($stored->notes);
        self::assertSame([['id' => 4711, 'name' => '', 'what' => '']], $stored->notes->files);
        self::assertSame([812], $stored->notes->messages);
        self::assertSame([4711], $stored->analyzed, 'a folded picture still counts against the limit');
        $calls = $model->work->calls;
        $system = $calls[\count($calls) - 1]['messages'][0]['content'];
        self::assertStringContainsString('file_id 4711', $system);
        self::assertStringContainsString('812', $system);
        self::assertStringContainsString(ChatLoopPrompt::NOTES_HEAD, $system);
    }

    public function testNotesNeverHoldImageData(): void
    {
        $notes = ChatRunNotes::read([
            'goal' => 'Edit the logo.',
            'files' => [['id' => '9', 'name' => 'logo.png', 'what' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB a blue logo']],
            'facts' => [['text' => "see data:image/jpeg;base64,/9j/4AAQSkZJRg==\x00 here"]],
        ]);

        self::assertNotNull($notes);
        self::assertStringNotContainsString('base64', $notes->json());
        self::assertSame(9, $notes->files[0]['id']);
        self::assertStringContainsString('[image data removed]', $notes->files[0]['what']);
    }

    public function testNotesAreCappedAndAnAnswerWithoutAGoalIsNoNotes(): void
    {
        $plan = array_fill(0, 12, ['text' => 'step', 'state' => 'weird']);
        $notes = ChatRunNotes::read(['goal' => str_repeat('g', 2_000), 'plan' => $plan, 'messages' => [3, '4', -1, 'x', 3]]);

        self::assertNotNull($notes);
        self::assertCount(ChatRunNotes::MAX_PLAN, $notes->plan);
        self::assertSame(ChatRunNotes::PLAN_OPEN, $notes->plan[0]['state']);
        self::assertLessThanOrEqual(600, mb_strlen($notes->goal));
        self::assertSame([3, 4], $notes->messages);
        self::assertNull(ChatRunNotes::read(['plan' => []]));
        self::assertNull(ChatRunNotes::read('notes'));
    }

    public function testAFailedCompactionDropsTheOlderStepsAndTheRunGoesOn(): void
    {
        $this->tools->echo = true;
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 16), ScriptedChatRunModel::says('The hob costs 749 euros.')]),
            [new ChatRunModelFailed('down')],
        ));
        $state = $this->open();

        $this->drain(60);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('The hob costs 749 euros.', $stored->answer);
        self::assertNotContains(ChatRunEvents::WRAP_UP, $this->eventNames($state->runId));
        self::assertGreaterThanOrEqual(1, $stored->compactions);
        self::assertNull($stored->notes, 'No notes were written, so none are claimed.');
        // The question stays word for word, the oldest steps are gone, and the model was told so.
        self::assertSame(['role' => 'user', 'content' => 'What changed in the release?'], $stored->messages[0]);
        self::assertLessThan(16, \count(array_filter($stored->messages, static fn (array $m): bool => 'assistant' === $m['role'])));
        self::assertContains(TranscriptCompactor::DROPPED, array_column($stored->messages, 'content'));
        $calls = $model->work->calls;
        self::assertNotSame([], $calls[\count($calls) - 1]['tools'], 'The run kept its tools: it did not wrap up.');
    }

    public function testNotesAlreadyWrittenSurviveALaterDrop(): void
    {
        $this->tools->echo = true;
        $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 24), ScriptedChatRunModel::says('The hob costs 749 euros.')]),
            [
                $this->notes(['goal' => 'Find the price of the hob.', 'facts' => [['text' => self::FACT, 'ref' => 'message 10']]]),
                new ChatRunModelFailed('down'),
            ],
        ));
        $state = $this->open();

        $this->drain(80);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertGreaterThanOrEqual(2, $stored->compactions);
        self::assertNotNull($stored->notes);
        self::assertSame(self::FACT, $stored->notes->facts[0]['text']);
    }

    public function testNotesThatAreNotJsonOrHaveNoGoalAreNotKept(): void
    {
        foreach (['Here are the notes: the hob is 749.', '{"goal": "x"', '{"plan": []}'] as $answer) {
            $this->setUp();
            $this->tools->echo = true;
            $this->compacting(new CompactingChatRunModel(
                new ScriptedChatRunModel(...[...$this->working('a', 16), ScriptedChatRunModel::says('Done.')]),
                [new ChatRunReply($answer, [], 1_000)],
            ));
            $state = $this->open();

            $this->drain(60);

            $stored = $this->stored($state->runId);
            self::assertSame(ChatRunEnd::Answered, $stored->end, $answer);
            self::assertNull($stored->notes, $answer);
            self::assertContains(TranscriptCompactor::DROPPED, array_column($stored->messages, 'content'), $answer);
        }
    }

    public function testNotesInAFenceOrAfterASentenceAreRead(): void
    {
        foreach (["```json\n{\"goal\": \"Find the price.\"}\n```", 'Here are the notes: {"goal": "Find the price."}'] as $answer) {
            $this->setUp();
            $this->tools->echo = true;
            $this->compacting(new CompactingChatRunModel(
                new ScriptedChatRunModel(...[...$this->working('a', 14), ScriptedChatRunModel::says('Done.')]),
                [new ChatRunReply($answer, [], 1_000)],
            ));
            $state = $this->open();

            $this->drain(40);

            $stored = $this->stored($state->runId);
            self::assertSame(ChatRunEnd::Answered, $stored->end, $answer);
            self::assertSame('Find the price.', $stored->notes?->goal);
        }
    }

    public function testNotesOverTheBudgetLoseTheirOldestEntriesInsteadOfEndingTheRun(): void
    {
        $facts = [];
        for ($i = 1; $i <= ChatRunNotes::MAX_FACTS; ++$i) {
            $facts[] = ['text' => 'Fact '.$i.' '.str_repeat('x', 300)];
        }
        $this->tools->echo = true;
        $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 14), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'Find the price.', 'facts' => $facts])],
        ));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertNotNull($stored->notes);
        self::assertLessThanOrEqual(TranscriptCompactor::NOTES_TOKENS * 4, mb_strlen($stored->notes->render()));
        self::assertStringStartsWith('Fact '.ChatRunNotes::MAX_FACTS.' ', $stored->notes->facts[\count($stored->notes->facts) - 1]['text']);
        self::assertStringNotContainsString('Fact 1 ', $stored->notes->render());
    }

    public function testIdsOfEarlierNotesSurviveWhenTheModelDropsThem(): void
    {
        $first = new ChatRunNotes('Plan the kitchen.', files: [['id' => 4711, 'name' => 'plan.pdf', 'what' => 'the floor plan']], messages: [812]);
        $second = ChatRunNotes::read(['goal' => 'Plan the kitchen.', 'files' => [['id' => 9, 'name' => 'oven.png', 'what' => '']], 'messages' => [900]]);

        self::assertNotNull($second);
        $carried = $second->carry($first);

        self::assertSame([4711, 9], array_column($carried->files, 'id'));
        self::assertSame('the floor plan', $carried->files[0]['what']);
        self::assertSame([812, 900], $carried->messages);
        self::assertSame($second, $second->carry(null));
    }

    public function testALongChatHistoryDoesNotFoldOnEveryStep(): void
    {
        $this->tools->echo = true;
        // Short steps: what lies between the history and the kept steps never reaches a tenth of the window.
        $short = [];
        for ($i = 0; $i < 6; ++$i) {
            $short[] = new ChatRunReply('Looking.', [['id' => 'call_s'.$i, 'name' => 'web_search', 'args' => ['query' => 's'.$i]]], 1_000);
        }
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$short, ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'])],
        ));
        $this->history = [['role' => 'user', 'content' => str_repeat('Earlier talk. ', 900)], ['role' => 'assistant', 'content' => 'Ok.']];
        $state = $this->open();

        $this->drain(40);

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertSame([], $model->compactions);
    }

    public function testTheNotesCallMayWriteMoreWhenModelAndWindowAllowIt(): void
    {
        $this->window = 40_000;
        $this->maxOutput = 64_000;
        $this->longResults();
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 30), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'])],
        ));
        $this->open();

        $this->drain(80);

        self::assertGreaterThanOrEqual(1, \count($model->compactions));
        // A quarter of the window: thinking over a large part does not use up the reply.
        self::assertSame(10_000, $model->compactions[0]['maxTokens']);
    }

    public function testTheNotesAreWrittenFromThePersonsTask(): void
    {
        $this->tools->echo = true;
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 14), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'])],
        ));
        $state = $this->open('Add up every amount of Nordholz in the ledger.');

        $this->drain(40);

        self::assertGreaterThanOrEqual(1, \count($model->compactions));
        $asked = $model->compactions[0]['messages'][1]['content'];
        self::assertStringStartsWith("The person's task:\nAdd up every amount of Nordholz in the ledger.\n\nExisting notes: none", $asked);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testALongResultIsFoldedWholeWhenTheWindowTakesIt(): void
    {
        $this->window = 40_000;
        $this->longResults();
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 30), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'])],
        ));
        $this->open();

        $this->drain(80);

        self::assertGreaterThanOrEqual(1, \count($model->compactions));
        $asked = $model->compactions[0]['messages'][1]['content'];
        // The amount at the end of the first result is still there for the notes.
        self::assertStringContainsString('last amount of a0: 4711', $asked);
        self::assertStringNotContainsString('…', $asked);
    }

    public function testResultsTooLongForTheWindowAreCutEvenly(): void
    {
        $this->longResults();
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 8), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'])],
        ));
        $state = $this->open();

        $this->drain(40);

        self::assertGreaterThanOrEqual(1, \count($model->compactions));
        $asked = $model->compactions[0]['messages'][1]['content'];
        self::assertStringContainsString('first line of a0', $asked);
        self::assertStringNotContainsString('last amount of a0', $asked);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testTheCompactionIsPaidByTheRun(): void
    {
        $this->tools->echo = true;
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 14), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'x'], 5_000)],
        ));
        $state = $this->open();

        $this->drain(40);

        $stored = $this->stored($state->runId);
        // Every working call and the answer at 1,000 each, and each compaction at 5,000.
        self::assertSame(\count($model->work->calls) * 1_000 + \count($model->compactions) * 5_000, $stored->costMicro);
        self::assertGreaterThanOrEqual(1, \count($model->compactions));
    }

    public function testARunToldToFinishUpIsToldAgainWhenThatStepWasFolded(): void
    {
        $this->tools->echo = true;
        $model = $this->compacting(new CompactingChatRunModel(
            new ScriptedChatRunModel(...[...$this->working('a', 100), ScriptedChatRunModel::says('Done.')]),
            [$this->notes(['goal' => 'Find the price of the hob.'])],
        ));
        $state = $this->open();
        // Told at about 70 calls, the end at about 90: the window fills more than once between them.
        $this->budget->leftMicro = 100_000;
        $this->budget->spent = fn (): int => $this->stored($state->runId)->costMicro;

        $this->drain(300);

        self::assertSame(ChatRunEnd::PayerEmpty, $this->stored($state->runId)->end);
        $told = array_map(static fn (array $call): bool => \in_array(ChatRunCostGuard::NEARLY_USED, array_column($call['messages'], 'content'), true), $model->work->calls);
        self::assertFalse(array_pop($told)); // the wrap-up opens with the reason itself, so the note would have it said twice
        $first = array_search(true, $told, true);
        self::assertIsInt($first);
        self::assertGreaterThan(10, \count($told) - $first);
        self::assertNotContains(false, \array_slice($told, $first));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->window = self::WINDOW;
    }

    /**
     * Working steps whose results fill the window.
     *
     * @return list<ChatRunReply>
     */
    private function working(string $prefix, int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; ++$i) {
            $out[] = new ChatRunReply(str_repeat('Reading more. ', 60), [['id' => 'call_'.$prefix.$i, 'name' => 'web_search', 'args' => ['query' => $prefix.$i]]], 1_000, promptTokens: 2_000);
        }

        return $out;
    }

    /** Every search answers with 6,000 characters: its first line, filler, and an amount at the very end. */
    private function longResults(): void
    {
        $this->tools->played['web_search'] = static function (ChatRunState $state, array $call): ChatToolResult {
            $query = (string) ($call['args']['query'] ?? '');

            return ChatToolResult::text('first line of '.$query."\n".str_repeat('filler text. ', 460)."\nlast amount of ".$query.': 4711');
        };
    }

    /** @param array<string, mixed> $notes */
    private function notes(array $notes, int $cost = 1_000): ChatRunReply
    {
        return new ChatRunReply(json_encode($notes, \JSON_THROW_ON_ERROR), [], $cost);
    }
}
