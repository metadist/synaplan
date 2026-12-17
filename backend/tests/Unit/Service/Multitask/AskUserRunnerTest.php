<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\Execution\Runner\AskUserRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use PHPUnit\Framework\TestCase;

final class AskUserRunnerTest extends TestCase
{
    public function testAQuestionPausesWithAtMostFiveOptions(): void
    {
        $result = (new AskUserRunner())->run($this->node([
            'question' => 'How often?',
            'options' => ['daily', 'weekly', 'monthly', 'yearly', 'never', 'extra'],
            'recommended' => 'daily',
        ]), $this->createStub(NodeContext::class));

        self::assertSame(NodeStatus::WaitingApproval, $result->status);
        $ask = $result->metadata['ask_user'];
        self::assertSame('How often?', $ask['question']);
        self::assertCount(5, $ask['options']);
        self::assertNotContains('extra', $ask['options']);
        self::assertSame('daily', $ask['recommended']);
        self::assertArrayHasKey('expiresAt', $ask);
    }

    public function testAnIncognitoChatAsksInTheReplyInsteadOfWaiting(): void
    {
        $context = new NodeContext($this->createStub(Message::class), [], 7, ['language' => 'de'], ['incognito' => true]);

        $result = (new AskUserRunner())->run($this->node([
            'question' => 'Wie oft?',
            'options' => ['täglich', 'wöchentlich'],
            'recommended' => 'täglich',
        ]), $context);

        self::assertSame(NodeStatus::Failed, $result->status);
        self::assertTrue($result->isExplainedFailure());
        self::assertSame(
            "Wie oft?\n- täglich\n- wöchentlich\n\nAntworte in deiner nächsten Nachricht: Ein Inkognito-Chat speichert nichts, worauf die Frage warten könnte.",
            $result->error,
        );
        self::assertArrayNotHasKey('ask_user', $result->metadata);
    }

    public function testAnAnswerContinuesAsTheStepText(): void
    {
        $result = (new AskUserRunner())->run($this->node([
            'question' => 'How often?',
            'answer' => 'every 6 hours',
        ]), $this->createStub(NodeContext::class));

        self::assertTrue($result->isSuccessful());
        self::assertSame('every 6 hours', $result->text);
    }

    public function testAnEmptyQuestionFailsWithoutAsking(): void
    {
        $result = (new AskUserRunner())->run($this->node(['question' => '  ']), $this->createStub(NodeContext::class));

        self::assertSame(NodeStatus::Failed, $result->status);
    }

    public function testAQuestionThePlannerWroteIntoTheInputsIsAsked(): void
    {
        $context = $this->createStub(NodeContext::class);
        $context->method('resolveInputs')->willReturn([
            'question' => 'Which OpenCloud space contains your home folder?',
            'options' => ['Test User', 'Shares'],
            'recommended' => 'Test User',
        ]);

        $result = (new AskUserRunner())->run(new TaskNode('n2', Capability::AskUser, [], ['question' => 'Which OpenCloud space contains your home folder?'], []), $context);

        self::assertSame(NodeStatus::WaitingApproval, $result->status);
        $ask = $result->metadata['ask_user'];
        self::assertSame('Which OpenCloud space contains your home folder?', $ask['question']);
        self::assertSame(['Test User', 'Shares'], $ask['options']);
        self::assertSame('Test User', $ask['recommended']);
    }

    public function testAQuestionNamedPromptIsAskedAndParamsComeFirst(): void
    {
        $context = $this->createStub(NodeContext::class);
        $context->method('resolveInputs')->willReturn(['prompt' => 'Which space? Please give its name.']);

        $fromInputs = (new AskUserRunner())->run(new TaskNode('n2', Capability::AskUser, [], [], []), $context);
        $fromParams = (new AskUserRunner())->run($this->node(['question' => 'How often?']), $context);

        self::assertSame('Which space? Please give its name.', $fromInputs->metadata['ask_user']['question']);
        self::assertSame('How often?', $fromParams->metadata['ask_user']['question']);
    }

    private function node(array $params): TaskNode
    {
        return new TaskNode('n1', Capability::AskUser, [], [], $params);
    }
}
