<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\Approval;
use App\Service\Hub\HubCallResult;
use App\Service\Hub\HubServiceRef;
use App\Service\Hub\HubSharing;
use App\Service\Hub\HubTool;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\TestCase;

final class HubCallResultTest extends TestCase
{
    public function testTheGatesStopsKeepTheirMeaning(): void
    {
        $approval = new Approval(7, 'hub:x', 'mcp:95:create', 'write', time() + 60);
        (new \ReflectionProperty($approval, 'id'))->setValue($approval, 41);

        $asks = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 41, approval: $approval), $this->tool());
        $blocked = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Refused, 'The tool "create" is blocked.'), $this->tool());
        $slow = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::TimedOut, 'No answer in time.'), $this->tool());

        self::assertSame([HubCallResult::APPROVAL_REQUIRED, 202, 41], [$asks->status, $asks->httpStatus(), $asks->toArray()['approval']['id'] ?? null]);
        self::assertSame([HubCallResult::REFUSED, 403, 'The tool "create" is blocked.'], [$blocked->status, $blocked->httpStatus(), $blocked->text]);
        self::assertSame([HubCallResult::TIMED_OUT, 504], [$slow->status, $slow->httpStatus()]);
        self::assertFalse($blocked->toArray()['success']);
    }

    public function testACustomToolAnswersWithItsStatusAndFields(): void
    {
        $tool = $this->tool(HubSharing::KIND_CUSTOM);
        $ok = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Done, 'Sunny, 21 °C', details: ['status' => 200, 'fields' => ['temp' => 21], 'summary' => 'Sunny, 21 °C']), $tool);
        $refused = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Failed, 'The other system did not accept the request', details: ['notAccepted' => true, 'status' => 404, 'fields' => ['error' => 'no such city']]), $tool);
        $gone = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Failed, 'Custom tool weather is no longer available', details: ['missing' => true]), $tool);

        self::assertSame([[['type' => 'text', 'text' => 'Sunny, 21 °C']], ['status' => 200, 'fields' => ['temp' => 21]], false], [$ok->content, $ok->structured, $ok->isError]);
        self::assertSame([HubCallResult::DONE, true, ['status' => 404, 'fields' => ['error' => 'no such city']]], [$refused->status, $refused->isError, $refused->structured], 'the service answered with an error status');
        self::assertSame(HubCallResult::FAILED, $gone->status);
    }

    public function testACallWithoutAnAnswerFailsAndATimeoutSaysSo(): void
    {
        $custom = $this->tool(HubSharing::KIND_CUSTOM);
        $unreached = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Failed, 'The service did not answer: connection refused'), $custom);
        $customSlow = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Failed, 'The service did not answer: timeout', details: ['timedOut' => true]), $custom);
        $mcpSlow = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Failed, 'MCP request failed: timeout', details: ['transport' => true, 'timedOut' => true]), $this->tool());

        self::assertSame([HubCallResult::FAILED, 502, false], [$unreached->status, $unreached->httpStatus(), $unreached->toArray()['success']], 'no HTTP answer is no success');
        self::assertSame([HubCallResult::TIMED_OUT, 504], [$customSlow->status, $customSlow->httpStatus()]);
        self::assertSame([HubCallResult::TIMED_OUT, 504], [$mcpSlow->status, $mcpSlow->httpStatus()]);
    }

    public function testAnswerTextStandsInForMissingContentAndTheWireShapeIsComplete(): void
    {
        $result = HubCallResult::fromOutcome(new ToolOutcome(ToolOutcomeKind::Done, 'plain answer', details: ['content' => [], 'toolError' => false]), $this->tool());

        self::assertSame([['type' => 'text', 'text' => 'plain answer']], $result->content);
        self::assertSame(
            ['success' => true, 'status' => 'done', 'tool' => 'mcp__95__create', 'isError' => false, 'text' => 'plain answer', 'content' => [['type' => 'text', 'text' => 'plain answer']], 'structuredContent' => null, 'approval' => null, 'retryAfter' => null],
            $result->toArray(),
        );
    }

    private function tool(string $kind = HubSharing::KIND_MCP): HubTool
    {
        return new HubTool(
            HubSharing::KIND_MCP === $kind ? 'mcp__95__create' : 'custom__3__weather',
            'Jira · create',
            '',
            ['type' => 'object'],
            SideEffect::Write,
            'approve',
            new HubServiceRef($kind, HubSharing::KIND_MCP === $kind ? 95 : 3, 'Jira'),
            [],
            new ToolDescriptor('mcp:95:create', 'create', '', [], SideEffect::Write, ToolSource::Mcp, 7),
        );
    }
}
