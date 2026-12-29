<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\ReplyLanguage;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * ResultAssembler builds the task_plan_render metadata key so the frontend
 * can reconstruct task cards after a page reload (issue #1070 DAG divergence).
 */
final class ResultAssemblerTest extends TestCase
{
    private ResultAssembler $assembler;

    protected function setUp(): void
    {
        $this->assembler = new ResultAssembler();
    }

    private function context(string $messageText = 'hello', string $language = 'en'): NodeContext
    {
        return new NodeContext($this->message($messageText, $language), [], 1, ['language' => $language]);
    }

    /** A run of a Saved Task: its message carries no language, and its owner's account is set to one. */
    private function taskRunContext(string $accountLanguage): NodeContext
    {
        return new NodeContext($this->message('Send the weekly report', 'NN'), [], 1, [], ['saved_task' => true] + ReplyLanguage::optionFor($accountLanguage));
    }

    private function message(string $text, string $language): Message
    {
        $m = $this->createStub(Message::class);
        $m->method('getText')->willReturn($text);
        $m->method('getFileText')->willReturn('');
        $m->method('getFile')->willReturn(0);
        $m->method('getFilePath')->willReturn('');
        $m->method('getFiles')->willReturn(new ArrayCollection());
        $m->method('getLanguage')->willReturn($language);

        return $m;
    }

    private function plan(): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'summarize', 'inputs' => ['text' => '$message.text']],
                ['id' => 'n2', 'capability' => 'text2sound', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => '$n1.text', 'attachments' => ['$n2.file']]],
            ],
        ]);
    }

    public function testTaskPlanRenderContainsNonHiddenNodesOnly(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::ok(null, [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));
        $ctx->setResult('n3', NodeResult::ok('Summary text', [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertArrayHasKey('task_plan_render', $result['metadata']);
        $render = $result['metadata']['task_plan_render'];

        // n3 is compose_reply → hidden; only n1 and n2 produce visible cards.
        $this->assertCount(2, $render['cards']);
        $this->assertSame('n3', $render['reply_node']);

        $cardIds = array_column($render['cards'], 'nodeId');
        $this->assertContains('n1', $cardIds);
        $this->assertContains('n2', $cardIds);
        $this->assertNotContains('n3', $cardIds);
    }

    public function testEmptySuccessfulReplyNodeRecoversTextFromTheOtherNodes(): void
    {
        // An authored compose_reply without wired inputs can SUCCEED with no
        // text and no files. The answer must recover the other nodes' output
        // instead of returning a blank reply (surfaced by Saved Task graphs).
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::ok(null, [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));
        $ctx->setResult('n3', NodeResult::ok(''));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('Summary text', $result['content']);
        $this->assertSame('uploads/tts.mp3', $result['files'][0]['path']);
    }

    public function testUsageIncludesEarlierNodesWhenReplyNodeAlreadyHasUsage(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('Summary', metadata: [
            'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 10, 'total_tokens' => 50],
        ]));
        $ctx->setResult('n2', NodeResult::ok());
        $ctx->setResult('n3', NodeResult::ok('Summary', metadata: [
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5, 'total_tokens' => 25],
        ]));

        $usage = $this->assembler->assemble($plan, $ctx)['metadata']['usage'];

        self::assertSame(60, $usage['prompt_tokens']);
        self::assertSame(15, $usage['completion_tokens']);
        self::assertSame(75, $usage['total_tokens']);
    }

    public function testRedundantFlagMarksProseContainedInTheFinalAnswer(): void
    {
        // #1229 smart collapse: n1's text is passed through by the reply node
        // (with a connector around it) → the card is redundant; a card whose
        // text is NOT part of the answer stays unflagged.
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat', 'inputs' => ['text' => 'write a poem']],
                ['id' => 'n2', 'capability' => 'summarize', 'inputs' => ['text' => 'unrelated']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $ctx = $this->context();

        $poem = "Roses are red,\nviolets are blue.";
        $ctx->setResult('n1', NodeResult::ok($poem));
        $ctx->setResult('n2', NodeResult::ok('A completely different unique summary.'));
        $ctx->setResult('n3', NodeResult::ok("Here is your poem:\n\n{$poem}"));

        $cards = $this->assembler->assemble($plan, $ctx)['metadata']['task_plan_render']['cards'];

        $n1 = array_values(array_filter($cards, fn ($c): bool => 'n1' === $c['nodeId']))[0];
        $this->assertTrue($n1['redundant'] ?? false, 'pass-through prose must be flagged redundant');
        $this->assertSame($poem, $n1['text'], 'the text itself stays on the card');

        $n2 = array_values(array_filter($cards, fn ($c): bool => 'n2' === $c['nodeId']))[0];
        $this->assertArrayNotHasKey('redundant', $n2, 'unique prose must stay unflagged');
    }

    public function testTaskPlanRenderCardShapeIsCorrect(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::ok(null, [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));
        $ctx->setResult('n3', NodeResult::ok('Summary text', [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));

        $result = $this->assembler->assemble($plan, $ctx);
        $cards = $result['metadata']['task_plan_render']['cards'];

        $n1 = array_values(array_filter($cards, fn ($c): bool => 'n1' === $c['nodeId']))[0];
        $this->assertSame('summarize', $n1['capability']);
        $this->assertSame('text', $n1['kind']);
        $this->assertSame('done', $n1['state']);
        $this->assertSame('Summary text', $n1['text']);
        $this->assertArrayNotHasKey('url', $n1); // no files on n1

        $n2 = array_values(array_filter($cards, fn ($c): bool => 'n2' === $c['nodeId']))[0];
        $this->assertSame('text2sound', $n2['capability']);
        $this->assertSame('audio', $n2['kind']);
        $this->assertSame('done', $n2['state']);
        $this->assertSame('uploads/tts.mp3', $n2['url']);
        $this->assertSame('audio', $n2['type']);
    }

    public function testAFolderReadSummaryAndTheStepTraceReachTheCard(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'folder_fetch', 'params' => ['channel' => 'nextcloud', 'folder' => 'Docs']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $ctx = $this->context();
        $summary = ['outcome' => 'read', 'label' => 'Nextcloud', 'folder' => 'Docs', 'read' => 1, 'total' => 1, 'files' => ['a.pdf']];
        $ctx->setResult('n1', NodeResult::ok('Read 1 files from Nextcloud › Docs: a.pdf.', [], [
            'folder_read' => $summary,
            'step_input' => '{"folder":"Docs"}',
            'duration_ms' => 40,
        ]));
        $ctx->setResult('n2', NodeResult::ok('Done.'));

        $cards = $this->assembler->assemble($plan, $ctx)['metadata']['task_plan_render']['cards'];

        $this->assertSame($summary, $cards[0]['folder_read']);
        $this->assertSame('{"folder":"Docs"}', $cards[0]['step_input']);
        $this->assertSame(40, $cards[0]['duration_ms']);
    }

    public function testPartialFailureCardStateIsPreserved(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::failed('TTS provider unavailable'));
        $ctx->setResult('n3', NodeResult::ok('Summary text'));

        $result = $this->assembler->assemble($plan, $ctx);
        $cards = $result['metadata']['task_plan_render']['cards'];

        $n2 = array_values(array_filter($cards, fn ($c): bool => 'n2' === $c['nodeId']))[0];
        $this->assertSame('failed', $n2['state']);
        $this->assertSame('TTS provider unavailable', $n2['error']);
    }

    public function testSkippedNodeCardStateIsPreserved(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        // n1 succeeds, n2 is skipped (dependency failed), n3 uses best-effort.
        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::skipped('dependency failed'));
        $ctx->setResult('n3', NodeResult::ok('Summary text'));

        $result = $this->assembler->assemble($plan, $ctx);
        $cards = $result['metadata']['task_plan_render']['cards'];

        $n2 = array_values(array_filter($cards, fn ($c): bool => 'n2' === $c['nodeId']))[0];
        $this->assertSame('skipped', $n2['state']);
    }

    /**
     * Issue #1218 (root cause): a node still `Running` (async media detached to a
     * background job) or `Pending` (blocked by such a dependency) means the plan
     * is IN PROGRESS — it must NOT be reported as `all_failed`, otherwise
     * TaskPlanExecutor discards the plan and re-runs the legacy router, producing
     * a SECOND (duplicate) generation.
     */
    public function testRunningNodeIsNotReportedAsAllFailed(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        // n1 detaches async → Running; n2/n3 stay Pending (blocked by n1).
        $ctx->setResult('n1', NodeResult::running(['media_job' => ['job_id' => 'abc', 'type' => 'image']]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertFalse($result['all_failed']);
        $this->assertSame('__IMAGE_GENERATING__', $result['content']);
    }

    public function testRunningImageDoesNotUseTheDegradedFallback(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation'],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1']],
            ],
        ]);
        $ctx = $this->context('ein papagei', 'de');
        $ctx->setResult('n1', NodeResult::running(['media_job' => ['job_id' => 'abc', 'type' => 'image']]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('__IMAGE_GENERATING__', $result['content']);
        $this->assertStringNotContainsString('nicht vollständig', $result['content']);
        $this->assertFalse($result['all_failed']);
    }

    public function testSuccessfulChatTextIsKeptWhileMediaRuns(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat'],
                ['id' => 'n2', 'capability' => 'image_generation', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2']],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('Here is a poem about a parrot.'));
        $ctx->setResult('n2', NodeResult::running(['media_job' => ['job_id' => 'abc', 'type' => 'image']]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('Here is a poem about a parrot.', $result['content']);
    }

    public function testSuccessfulMediaFilesWithoutTextUseTheStorageMarker(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation'],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1']],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok(null, [['path' => 'uploads/parrot.png', 'type' => 'image']]));
        $ctx->setResult('n2', NodeResult::ok(''));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('__IMAGE_GENERATED__', $result['content']);
        $this->assertSame('uploads/parrot.png', $result['files'][0]['path']);
    }

    /**
     * The genuinely dead plan — every node settled Failed/Skipped, nothing
     * running and nothing succeeded — still reports `all_failed` so the legacy
     * fallback can produce an answer.
     */
    public function testAllSettledUnsuccessfulIsReportedAsAllFailed(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::failed('boom'));
        $ctx->setResult('n2', NodeResult::skipped('dependency failed'));
        $ctx->setResult('n3', NodeResult::skipped('dependency failed'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertTrue($result['all_failed']);
        // The handler result keeps the metadata only, and a Saved Task run reads the flag there.
        $this->assertTrue($result['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * The hidden reply step also runs to explain a step whose remote system
     * answered with an error. It finished, so the plan is not `all_failed`
     * and keeps its own answer. No step a person sees finished, though, and
     * a Saved Task run reads that: it must not count as a success.
     */
    public function testAReplyThatExplainsAFailedStepIsNoStepThatSucceeded(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::reportableFailure('The tool answered HTTP 404'));
        $ctx->setResult('n2', NodeResult::ok('The lookup did not work: the tool answered HTTP 404.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertFalse($result['all_failed']);
        $this->assertSame('The lookup did not work: the tool answered HTTP 404.', $result['content']);
        $this->assertTrue($result['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * The step editor links every step to the one before it, so a tool step
     * followed by a text step always ends like this: the tool was refused,
     * and the text step ran to say so. It is a step the person sees, and it
     * finished, but it did none of the work the run was asked for (#4189).
     */
    #[TestWith(['chat'])]
    #[TestWith(['summarize'])]
    #[TestWith(['translate'])]
    #[TestWith(['rag_query'])]
    public function testAVisibleAnswerStepThatOnlyExplainsAFailedStepIsNoStepThatSucceeded(string $capability): void
    {
        $plan = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => $capability, 'depends_on' => ['step_1'], 'inputs' => ['text' => '$step_1.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::reportableFailure('The tool answered HTTP 404'));
        $ctx->setResult('step_2', NodeResult::ok('The lookup did not work: the tool answered HTTP 404.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertFalse($result['all_failed'], 'the plan keeps its own answer');
        $this->assertSame('The lookup did not work: the tool answered HTTP 404.', $result['content']);
        $this->assertTrue($result['metadata']['multitask']['no_step_succeeded']);
    }

    public function testAnAnswerBuiltOnAnAnswerThatOnlyExplainedAFailureIsNoStepThatSucceededEither(): void
    {
        $plan = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => 'summarize', 'depends_on' => ['step_1'], 'inputs' => ['text' => '$step_1.text']],
            ['id' => 'step_3', 'capability' => 'translate', 'depends_on' => ['step_2'], 'inputs' => ['text' => '$step_2.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::reportableFailure('The tool answered HTTP 404'));
        $ctx->setResult('step_2', NodeResult::ok('The lookup did not work.'));
        $ctx->setResult('step_3', NodeResult::ok('Die Abfrage hat nicht funktioniert.'));

        $this->assertTrue($this->assembler->assemble($plan, $ctx)['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * Every text step reads all steps before it. Each one is judged once:
     * walked path by path, these 24 steps took 8 million visits.
     */
    public function testAStepManyOthersDependOnIsJudgedOnce(): void
    {
        $tasks = [['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']]];
        for ($i = 2; $i <= 24; ++$i) {
            $tasks[] = ['id' => 'step_'.$i, 'capability' => 'chat', 'depends_on' => array_column($tasks, 'id'), 'inputs' => ['text' => '$step_1.text']];
        }
        $plan = $this->steps($tasks);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::reportableFailure('The tool answered HTTP 404'));
        for ($i = 2; $i <= 24; ++$i) {
            $ctx->setResult('step_'.$i, NodeResult::ok('The lookup did not work.'));
        }

        $started = hrtime(true);
        $result = $this->assembler->assemble($plan, $ctx);
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertTrue($result['metadata']['multitask']['no_step_succeeded']);
        // Judged once per step this takes well under a millisecond; path by path it took seconds.
        $this->assertLessThan(1.0, $seconds);
    }

    /** A run in which a step did its work and another one failed stays a success, as #4096 decided. */
    public function testAnAnswerStepNextToAStepThatDidItsWorkIsNotNoStepSucceeded(): void
    {
        $refused = NodeResult::reportableFailure('The tool answered HTTP 404');

        // A finished tool, a refused tool, and a text step on both.
        $onBoth = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => 'tool_call', 'params' => ['tool' => 'erp_lookup']],
            ['id' => 'step_3', 'capability' => 'chat', 'depends_on' => ['step_1', 'step_2'], 'inputs' => ['text' => '$step_1.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::ok('Customer 4711: Example Ltd.'));
        $ctx->setResult('step_2', $refused);
        $ctx->setResult('step_3', NodeResult::ok('The customer is Example Ltd. The order lookup did not work.'));
        $this->assertFalse($this->assembler->assemble($onBoth, $ctx)['metadata']['multitask']['no_step_succeeded']);

        // The same with the text step on the refused tool only: the finished tool still did its work.
        $onRefused = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => 'tool_call', 'params' => ['tool' => 'erp_lookup']],
            ['id' => 'step_3', 'capability' => 'chat', 'depends_on' => ['step_2'], 'inputs' => ['text' => '$step_2.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::ok('Customer 4711: Example Ltd.'));
        $ctx->setResult('step_2', $refused);
        $ctx->setResult('step_3', NodeResult::ok('The order lookup did not work.'));
        $this->assertFalse($this->assembler->assemble($onRefused, $ctx)['metadata']['multitask']['no_step_succeeded']);

        // A text step that depends on nothing wrote its own answer.
        $alone = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => 'chat', 'inputs' => ['text' => '$message.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', $refused);
        $ctx->setResult('step_2', NodeResult::ok('Good morning. Here is the plan for today.'));
        $this->assertFalse($this->assembler->assemble($alone, $ctx)['metadata']['multitask']['no_step_succeeded']);
    }

    /** The text step after a refused tool has not answered yet: the run is not over. */
    public function testAnAnswerStepThatIsStillRunningAfterAFailedStepIsNotNoStepSucceeded(): void
    {
        $plan = $this->steps([
            ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
            ['id' => 'step_2', 'capability' => 'chat', 'depends_on' => ['step_1'], 'inputs' => ['text' => '$step_1.text']],
        ]);
        $ctx = $this->context();
        $ctx->setResult('step_1', NodeResult::reportableFailure('The tool answered HTTP 404'));
        $ctx->setResult('step_2', NodeResult::running());

        $this->assertFalse($this->assembler->assemble($plan, $ctx)['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * @param list<array<string, mixed>> $tasks the last one is the reply
     */
    private function steps(array $tasks): TaskPlan
    {
        return TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => $tasks[array_key_last($tasks)]['id'], 'tasks' => $tasks]);
    }

    /**
     * A step that is still running, or a condition that stopped the plan on
     * purpose, is no failure of the run.
     */
    public function testARunningOrStoppedStepIsNotNoStepSucceeded(): void
    {
        $plan = $this->plan();

        $running = $this->context();
        $running->setResult('n1', NodeResult::failed('boom'));
        $running->setResult('n2', NodeResult::running());
        $this->assertFalse($this->assembler->assemble($plan, $running)['metadata']['multitask']['no_step_succeeded']);

        $stopped = $this->context();
        $stopped->setResult('n1', NodeResult::stopped('Nothing to report today.'));
        $stopped->setResult('n2', NodeResult::skipped('dependency stopped'));
        $stopped->setResult('n3', NodeResult::skipped('dependency stopped'));
        $this->assertFalse($this->assembler->assemble($plan, $stopped)['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * A plan that is only the reply step has no step to judge. It is judged
     * by that one node, as before.
     */
    public function testAPlanOfOnlyTheReplyStepIsJudgedByThatStep(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'compose_reply', 'inputs' => ['text' => 'This skill is switched off.']]],
        ]);

        $answered = $this->context();
        $answered->setResult('n1', NodeResult::ok('This skill is switched off.'));
        $this->assertFalse($this->assembler->assemble($plan, $answered)['metadata']['multitask']['no_step_succeeded']);

        $failed = $this->context();
        $failed->setResult('n1', NodeResult::failed('boom'));
        $this->assertTrue($this->assembler->assemble($plan, $failed)['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * A single successful node is enough to keep the assembled result out of the
     * all-failed fallback path.
     */
    public function testOneSuccessfulNodeIsNotAllFailed(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text'));
        $ctx->setResult('n2', NodeResult::failed('TTS provider unavailable'));
        $ctx->setResult('n3', NodeResult::ok('Summary text'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertFalse($result['all_failed']);
        $this->assertFalse($result['metadata']['multitask']['no_step_succeeded']);
    }

    /**
     * Issue #1197: when the reply node is `compose_reply` (no provider meta of
     * its own), the assembler must backfill provider/model/model_id from the
     * upstream LLM node so StreamController persists the real inference
     * provider (e.g. groq) and the chat bubble shows the correct avatar.
     */
    public function testProviderMetadataPropagatedFromUpstreamNodeToReply(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text', [], [
            'provider' => 'groq',
            'model' => 'gpt-oss-120b',
            'model_id' => 76,
        ]));
        $ctx->setResult('n2', NodeResult::ok(null, [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));
        // compose_reply reply node carries no provider metadata.
        $ctx->setResult('n3', NodeResult::ok('Summary text', [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('groq', $result['metadata']['provider']);
        $this->assertSame('gpt-oss-120b', $result['metadata']['model']);
        $this->assertSame(76, $result['metadata']['model_id']);
    }

    /**
     * Issue #1197: an explicit provider on the reply node must NOT be
     * overwritten by the upstream backfill.
     */
    public function testReplyNodeProviderNotOverriddenByBackfill(): void
    {
        $plan = $this->plan();
        $ctx = $this->context();

        $ctx->setResult('n1', NodeResult::ok('Summary text', [], ['provider' => 'groq', 'model' => 'gpt-oss-120b']));
        $ctx->setResult('n2', NodeResult::ok(null, [['path' => 'uploads/tts.mp3', 'type' => 'audio']]));
        $ctx->setResult('n3', NodeResult::ok('Summary text', [['path' => 'uploads/tts.mp3', 'type' => 'audio']], [
            'provider' => 'anthropic',
            'model' => 'claude-opus',
        ]));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('anthropic', $result['metadata']['provider']);
        $this->assertSame('claude-opus', $result['metadata']['model']);
    }

    private function searchPlan(): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'web_search', 'inputs' => ['query' => '$message.text']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
    }

    public function testWebSearchResultsPropagatedToMetadata(): void
    {
        $plan = $this->searchPlan();
        $ctx = $this->context('latest AI news');

        $rawResults = [
            'query' => 'latest AI news',
            'results' => [
                ['title' => 'Article 1', 'url' => 'https://example.com/1', 'description' => 'desc 1'],
                ['title' => 'Article 2', 'url' => 'https://example.com/2', 'description' => 'desc 2'],
            ],
        ];
        $ctx->setResult('n1', NodeResult::ok('formatted search text', [], [
            'web_search' => true,
            'query' => 'latest AI news',
            'search_results' => $rawResults,
        ]));
        $ctx->setResult('n2', NodeResult::ok('Here is the AI summary.'));

        $result = $this->assembler->assemble($plan, $ctx);

        // search_results must be lifted to top-level metadata so StreamController
        // can set the web_search_query/count metas and populate the Sources dropdown.
        $this->assertArrayHasKey('search_results', $result['metadata']);
        $this->assertSame('latest AI news', $result['metadata']['search_results']['query']);
        $this->assertCount(2, $result['metadata']['search_results']['results']);
    }

    public function testWebSearchCardContainsCompactSummaryNotDump(): void
    {
        $plan = $this->searchPlan();
        $ctx = $this->context('latest AI news');

        $rawResults = [
            'query' => 'latest AI news',
            'results' => [
                ['title' => 'A1', 'url' => 'https://example.com/1', 'description' => 'd1'],
                ['title' => 'A2', 'url' => 'https://example.com/2', 'description' => 'd2'],
                ['title' => 'A3', 'url' => 'https://example.com/3', 'description' => 'd3'],
            ],
        ];
        $ctx->setResult('n1', NodeResult::ok('Web Search Results for: "latest AI news"\n\n1. A1...', [], [
            'web_search' => true,
            'query' => 'latest AI news',
            'search_results' => $rawResults,
        ]));
        $ctx->setResult('n2', NodeResult::ok('Summary.'));

        $result = $this->assembler->assemble($plan, $ctx);
        $cards = $result['metadata']['task_plan_render']['cards'];

        $n1Card = array_values(array_filter($cards, fn ($c): bool => 'n1' === $c['nodeId']))[0];
        $this->assertSame('search', $n1Card['kind']);
        $this->assertSame('latest AI news', $n1Card['query']);
        $this->assertSame(3, $n1Card['resultsCount']);
        // The raw formatted dump must NOT appear in the card text.
        $this->assertArrayNotHasKey('text', $n1Card);
    }

    public function testWebSearchResultsNotOverriddenWhenAlreadySet(): void
    {
        $plan = $this->searchPlan();
        $ctx = $this->context();

        // Pre-populate metadata via replyNode (unlikely but defensive).
        $existingResults = ['query' => 'pre-set', 'results' => [['url' => 'https://a.com']]];
        $ctx->setResult('n2', NodeResult::ok('Answer', [], ['search_results' => $existingResults]));
        $ctx->setResult('n1', NodeResult::ok('search text', [], [
            'web_search' => true,
            'query' => 'different query',
            'search_results' => ['query' => 'different query', 'results' => [['url' => 'https://b.com']]],
        ]));

        $result = $this->assembler->assemble($plan, $ctx);

        // replyNode metadata wins (it was already set from n2).
        $this->assertSame('pre-set', $result['metadata']['search_results']['query']);
    }

    public function testBestEffortNamesFailedSteps(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::failed('the tool does not exist', ['query' => 'Backblaze · s3_head_bucket']));
        $ctx->setResult('n2', NodeResult::skipped("dependency 'n1' did not complete"));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertStringContainsString("I couldn't fully complete that request.", $result['content']);
        $this->assertStringContainsString(
            'One step could not be completed: Backblaze · s3_head_bucket. the tool does not exist',
            $result['content'],
        );
    }

    public function testAFolderReadAloneIsNotPassedOffAsTheAnswer(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'folder_fetch'],
                ['id' => 'n2', 'capability' => 'code_run', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n2']],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('Read 3 files from Nextcloud › Invoices.', [['path' => '/api/v1/files/uploads/02/a.txt', 'type' => 'document']]));
        $ctx->setResult('n2', NodeResult::failed('File work could not finish. Nothing new was saved.'));
        $ctx->setResult('n3', NodeResult::skipped('Skipped because an earlier step did not finish.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame(
            "Read 3 files from Nextcloud › Invoices.\n\nI could not finish the answer. File work could not finish. Nothing new was saved.",
            $result['content'],
        );
    }

    public function testARunWaitingForApprovalOrStoppedByAConditionIsNotCalledUnfinished(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'folder_fetch'],
                ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n2']],
            ],
        ]);
        $waiting = $this->context();
        $waiting->setResult('n1', NodeResult::ok('Read 3 files from Nextcloud › Invoices.'));
        $waiting->setResult('n2', NodeResult::waitingApproval(41));
        $stopped = $this->context();
        $stopped->setResult('n1', NodeResult::ok('Read 3 files from Nextcloud › Invoices.'));
        $stopped->setResult('n2', NodeResult::stopped());
        $stopped->setResult('n3', NodeResult::skipped('Skipped because the condition was not met.'));

        self::assertStringNotContainsString('I could not finish the answer.', $this->assembler->assemble($plan, $waiting)['content']);
        self::assertSame('Read 3 files from Nextcloud › Invoices.', $this->assembler->assemble($plan, $stopped)['content']);
    }

    public function testExtractedTextAloneSaysTheAnswerWasNotFinishedInTheRunsLanguage(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1']],
            ],
        ]);
        $ctx = $this->context('mach eine Tabelle', 'de');
        $ctx->setResult('n1', NodeResult::ok('ACME, 2026-10-01, 12.00'));
        $ctx->setResult('n2', NodeResult::failed('The document could not be created.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertStringEndsWith('Ich konnte die Antwort nicht fertigstellen. The document could not be created.', $result['content']);
    }

    public function testBestEffortIgnoresAFailedHiddenStep(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'compose_reply'],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::failed('nothing to assemble'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame("I couldn't fully complete that request.", $result['content']);
    }

    public function testFrenchFallbackIsNotEnglish(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'fr', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
            ],
        ]);
        $ctx = $this->context('bonjour', 'fr');
        $ctx->setResult('n1', NodeResult::failed('outil inconnu', ['query' => 'Backblaze · s3_head_bucket']));
        $ctx->setResult('n2', NodeResult::skipped("dependency 'n1' did not complete"));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertStringContainsString("Je n'ai pas pu terminer cette demande entièrement.", $result['content']);
        $this->assertStringContainsString("Une étape n'a pas pu être terminée : Backblaze · s3_head_bucket. outil inconnu", $result['content']);
        $this->assertStringNotContainsString("I couldn't fully complete", $result['content']);
    }

    public function testATaskRunWaitsInTheAccountLanguageOfItsOwner(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'email_me']],
        ]);
        $run = $this->taskRunContext('de');
        $run->setResult('n1', NodeResult::waitingApproval(41));
        $chatTurn = $this->context('envoie le rapport', 'fr');
        $chatTurn->setResult('n1', NodeResult::waitingApproval(42));

        self::assertSame('Warte auf deine Freigabe. Es wurde noch nichts gesendet.', $this->assembler->assemble($plan, $run)['content']);
        self::assertSame('En attente de votre approbation. Rien n’a encore été envoyé.', $this->assembler->assemble($plan, $chatTurn)['content']);
    }

    public function testATaskRunNamesAFailedStepInTheAccountLanguageOfItsOwner(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
            ],
        ]);
        $run = $this->taskRunContext('de');
        $run->setResult('n1', NodeResult::failed('the tool does not exist', ['query' => 'Backblaze · s3_head_bucket']));
        $run->setResult('n2', NodeResult::skipped("dependency 'n1' did not complete"));

        $content = $this->assembler->assemble($plan, $run)['content'];

        self::assertStringContainsString('Ein Schritt konnte nicht abgeschlossen werden: Backblaze · s3_head_bucket. the tool does not exist', $content);
        self::assertStringNotContainsString("I couldn't fully complete", $content);
        self::assertStringNotContainsString('One step could not be completed', $content);
    }

    public function testATaskRunSaysInTheAccountLanguageThatTheAnswerWasNotFinished(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1']],
            ],
        ]);
        $run = $this->taskRunContext('es');
        $run->setResult('n1', NodeResult::ok('ACME, 2026-10-01, 12.00'));
        $run->setResult('n2', NodeResult::failed('The document could not be created.'));

        self::assertStringEndsWith('No pude terminar la respuesta. The document could not be created.', $this->assembler->assemble($plan, $run)['content']);
    }

    /**
     * Reported from production: the search worked, the document step timed
     * out, and the reply was the search results as they are written for the
     * model. The failed step's own sentence is the reply.
     */
    public function testSearchMaterialIsNotTheReplyWhenTheDocumentStepExplainsItsFailure(): void
    {
        $sentence = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'web_search', 'inputs' => ['query' => '$message.text']],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Write the report from $n1.text']],
            ],
        ]);
        $ctx = $this->context('market report as a Word file');
        $ctx->setResult('n1', NodeResult::ok("Web search results. Use them as the source of truth.\n[1] Example — https://example.com", [], ['web_search' => true]));
        $ctx->setResult('n2', NodeResult::explainedFailure($sentence));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame($sentence, $result['content']);
        $this->assertTrue($result['partial_failure']);
        $this->assertSame('failed', $result['node_statuses']['n2']);
    }

    public function testAnExplainedFailureFollowsAnAnswerThatWasWritten(): void
    {
        $sentence = 'I could not create the document: the AI model did not return a usable file. Please try again.';
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'summarize', 'inputs' => ['text' => '$message.text']],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Write $n1.text as a Word file']],
            ],
        ]);
        $ctx = $this->context('summarize and save as Word');
        $ctx->setResult('n1', NodeResult::ok('The plan has three parts.'));
        $ctx->setResult('n2', NodeResult::explainedFailure($sentence));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame("The plan has three parts.\n\n".$sentence, $result['content']);
    }

    public function testAnExplainedFailureAloneIsTheReply(): void
    {
        $sentence = 'Ich konnte das Dokument nicht erstellen: Das KI-Modell ist gerade nicht erreichbar. Bitte versuche es in ein paar Minuten noch einmal.';
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'document_generation', 'inputs' => ['prompt' => '$message.text']],
            ],
        ]);
        $ctx = $this->context('Schreibe den Plan als Word-Datei', 'de');
        $ctx->setResult('n1', NodeResult::explainedFailure($sentence));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame($sentence, $result['content']);
        $this->assertTrue($result['all_failed']);
        $this->assertTrue($result['metadata'][NodeResult::META_EXPLAINED]);
    }

    public function testAnExplainedFailureAlreadyWrittenIsNotRepeated(): void
    {
        $sentence = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
        $reply = "The document was not created.\n\n".$sentence;
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'document_generation', 'inputs' => ['prompt' => '$message.text']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'text2sound', 'depends_on' => ['n2']],
            ],
        ]);
        $ctx = $this->context('Write the plan as a Word file and read it aloud');
        $ctx->setResult('n1', NodeResult::explainedFailure($sentence));
        $ctx->setResult('n2', NodeResult::ok($reply));
        $ctx->setResult('n3', NodeResult::failed('The spoken answer could not be made.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame($reply, $result['content']);
        $this->assertSame(1, substr_count($result['content'], $sentence));
        $this->assertTrue($result['metadata'][NodeResult::META_EXPLAINED]);
    }

    /**
     * The planner regularly leaves `attachments` off the reply step of an
     * appointment. The calendar file is what the person asked for, so it
     * reaches the reply whether the plan wired it or not.
     */
    public function testACalendarFileTheReplyStepLeftOutIsOnTheReply(): void
    {
        $plan = $this->calendarPlan(['text' => '$n1.text']);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('I created the event.', [self::ICS]));
        $ctx->setResult('n2', NodeResult::ok('I created the event.'));

        $result = $this->assembler->assemble($plan, $ctx);

        $this->assertSame('I created the event.', $result['content']);
        $this->assertSame([self::ICS], $result['files']);
    }

    public function testACalendarFileTheReplyStepAttachedIsNotDoubled(): void
    {
        $plan = $this->calendarPlan(['text' => '$n1.text', 'attachments' => ['$n1.file']]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('I created the event.', [self::ICS]));
        $ctx->setResult('n2', NodeResult::ok('I created the event.', [self::ICS]));

        $this->assertSame([self::ICS], $this->assembler->assemble($plan, $ctx)['files']);
    }

    /**
     * Mailing the event is a delivery on top of the answer, like a picture
     * that is also mailed: the chat keeps its file. The file goes behind the
     * ones the plan attached, and a step that only asks for the time has none.
     */
    public function testACalendarFileThatWasOnlyMailedFollowsTheRepliesOwnFiles(): void
    {
        $checklist = ['path' => '/api/v1/files/uploads/1/checklist.docx', 'type' => 'document'];
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n5',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'calendar_event', 'params' => ['title' => 'Tax advisor']],
                ['id' => 'n2', 'capability' => 'calendar_event', 'params' => ['title' => 'Without a time']],
                ['id' => 'n3', 'capability' => 'document_generation', 'inputs' => ['prompt' => 'A checklist']],
                ['id' => 'n4', 'capability' => 'email_me', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text', 'attachments' => ['$n1.file']]],
                ['id' => 'n5', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2', 'n3'], 'inputs' => ['text' => '$n1.text', 'attachments' => ['$n3.file']]],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok('I created the event.', [self::ICS]));
        $ctx->setResult('n2', NodeResult::ok('What time should the event be?'));
        $ctx->setResult('n3', NodeResult::ok(null, [$checklist]));
        $ctx->setResult('n4', NodeResult::ok('Sent.'));
        $ctx->setResult('n5', NodeResult::ok('I created the event.', [$checklist]));

        $this->assertSame([$checklist, self::ICS], $this->assembler->assemble($plan, $ctx)['files']);
    }

    /**
     * A picture that went into a document stays material when the reply does
     * not name it: only the calendar file is added.
     */
    public function testAFileOfAnotherStepIsLeftToThePlan(): void
    {
        $docx = ['path' => '/api/v1/files/uploads/1/invitation.docx', 'type' => 'document'];
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'A cat']],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'An invitation', 'images' => ['$n1.file']]],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => 'Done.', 'attachments' => ['$n2.file']]],
            ],
        ]);
        $ctx = $this->context();
        $ctx->setResult('n1', NodeResult::ok(null, [['path' => '/api/v1/files/uploads/1/cat.png', 'type' => 'image']]));
        $ctx->setResult('n2', NodeResult::ok(null, [$docx]));
        $ctx->setResult('n3', NodeResult::ok('Done.', [$docx]));

        $this->assertSame([$docx], $this->assembler->assemble($plan, $ctx)['files']);
    }

    private const ICS = ['path' => '/api/v1/files/uploads/1/meeting.ics', 'type' => 'document', 'local_path' => '1/meeting.ics'];

    /**
     * @param array<string, mixed> $replyInputs
     */
    private function calendarPlan(array $replyInputs): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'calendar_event', 'params' => ['title' => 'Tax advisor']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => $replyInputs],
            ],
        ]);
    }
}
