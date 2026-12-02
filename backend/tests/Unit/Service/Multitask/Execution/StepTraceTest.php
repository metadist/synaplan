<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepTrace;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use PHPUnit\Framework\TestCase;

final class StepTraceTest extends TestCase
{
    public function testANestedTokenInsideAnArgumentObjectIsMasked(): void
    {
        $filter = new \stdClass();
        $filter->token = 'idp-token';
        $arguments = new \stdClass();
        $arguments->query = 'songs';
        $arguments->filter = $filter;

        $trace = StepTrace::capture(
            new TaskNode('n1', Capability::McpFetch),
            NodeResult::ok('ok', [], [
                'trace_input' => [
                    'server' => 'OpenCloud',
                    'tool' => 'search',
                    'arguments' => $arguments,
                ],
            ]),
            10,
        );

        self::assertStringContainsString('songs', $trace['input']);
        self::assertStringContainsString('[redacted]', $trace['input']);
        self::assertStringNotContainsString('idp-token', $trace['input']);
    }
}
