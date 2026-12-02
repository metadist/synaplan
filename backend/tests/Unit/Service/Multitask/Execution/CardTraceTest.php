<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Service\Multitask\Execution\CardTrace;
use App\Service\Multitask\Execution\NodeResult;
use PHPUnit\Framework\TestCase;

final class CardTraceTest extends TestCase
{
    public function testAStepResultCarriesItsTraceAndFolderReadButNotTheQuestion(): void
    {
        $fields = CardTrace::fromResult(NodeResult::ok('text', [], [
            'step_input' => 'in',
            'step_output' => '',
            'step_output_truncated' => true,
            'duration_ms' => 12,
            'folder_read' => ['outcome' => 'read'],
            'ask_user' => ['question' => 'Which?'],
            'provider' => 'test',
        ]));

        self::assertSame([
            'step_input' => 'in',
            'step_output_truncated' => true,
            'duration_ms' => 12,
            'folder_read' => ['outcome' => 'read'],
        ], $fields);
    }

    public function testAnEventOrCardKeepsTheQuestionAndDropsWrongTypes(): void
    {
        $fields = CardTrace::fromArray([
            'step_input' => 7,
            'step_output_truncated' => 'yes',
            'duration_ms' => '12',
            'ask_user' => ['question' => 'Which?'],
            'folder_read' => 'read',
        ]);

        self::assertSame(['ask_user' => ['question' => 'Which?']], $fields);
    }

    public function testRecoveryIsCappedAndDroppedWhenItIsNotASearchSummary(): void
    {
        $fields = CardTrace::fromResult(NodeResult::ok('{"results":[]}', [], [
            'recovery' => [
                'attempts' => [
                    ['query' => '  Metadsit  ', 'hits' => 0],
                    ['query' => 'Metadist', 'hits' => 2],
                    'nope',
                ],
                'matched_query' => 'Metadist',
                'empty' => false,
            ],
        ]));

        self::assertSame([
            'attempts' => [
                ['query' => 'Metadsit', 'hits' => 0],
                ['query' => 'Metadist', 'hits' => 2],
            ],
            'matched_query' => 'Metadist',
        ], $fields['recovery']);
        self::assertSame([], CardTrace::fromArray(['recovery' => ['attempts' => []]]));
    }

    public function testAConnectedStepNamesItsConnectionByIdOnEveryWay(): void
    {
        $fields = CardTrace::fromResult(NodeResult::ok('16 matches', [], [
            'mcp' => ['server_id' => 95, 'server' => 'OpenCloud', 'tool' => 'search'],
        ]));

        self::assertSame(['connection' => ['server_id' => 95, 'tool' => 'search']], $fields);
        self::assertSame($fields, CardTrace::fromArray($fields), 'the event and the card carry it on');
        self::assertSame([], CardTrace::fromArray(['mcp' => ['server_id' => '95', 'tool' => 'search']]));
        self::assertSame([], CardTrace::fromArray(['connection' => ['server_id' => 95, 'tool' => ' ']]));
    }
}
