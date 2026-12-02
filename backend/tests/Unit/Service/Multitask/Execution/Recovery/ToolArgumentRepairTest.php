<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\Service\Multitask\Execution\Recovery\RecoveryModelCall;
use App\Service\Multitask\Execution\Recovery\ToolArgumentRepair;
use PHPUnit\Framework\TestCase;

final class ToolArgumentRepairTest extends TestCase
{
    private const TOOL = [
        'name' => 'search',
        'description' => 'Search, with aggregations over audio.artist and the sum of audio.duration.',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['aggregations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['field' => ['type' => 'string'], 'metric' => ['type' => 'string']]]]],
        ],
    ];

    private const SENT = ['aggregations' => [['field' => 'audio.artist', 'metric' => 'sum']]];

    public function testTheModelReadsTheToolTheCallAndTheProblemAndCorrectsTheArguments(): void
    {
        $corrected = ['aggregations' => [['field' => 'audio.artist', 'subAggregations' => [['field' => 'audio.duration', 'metric' => 'sum']]]]];
        $model = $this->createMock(RecoveryModelCall::class);
        $model->expects(self::once())->method('json')->willReturnCallback(
            static function (string $topic, array $purposes, string $payload, ?int $userId, int $maxTokens) use ($corrected): array {
                self::assertSame(ToolArgumentRepair::PROMPT_TOPIC, $topic);
                self::assertSame(['TOOLS', 'PLAN', 'SORT'], $purposes);
                self::assertSame(7, $userId);
                $sent = json_decode($payload, true);
                self::assertSame('Which artist plays longest?', $sent['question']);
                self::assertSame('search', $sent['tool']);
                self::assertSame(self::TOOL['inputSchema'], $sent['schema']);
                self::assertSame(self::SENT, $sent['sent']);
                self::assertSame('metric aggregation needs a numeric field, "audio.artist" is none', $sent['problem']);

                return ['arguments' => $corrected];
            },
        );

        $next = (new ToolArgumentRepair($model))->correct('Which artist plays longest?', self::TOOL, self::SENT, 'metric aggregation needs a numeric field, "audio.artist" is none', 7);

        self::assertSame($corrected, $next);
    }

    public function testGivingUpRepeatingOrAnsweringNoObjectIsNoCorrection(): void
    {
        foreach ([['give_up' => true], ['arguments' => self::SENT], ['arguments' => [1, 2]], ['arguments' => 'search'], []] as $answer) {
            $model = $this->createMock(RecoveryModelCall::class);
            $model->method('json')->willReturn($answer);

            self::assertNull((new ToolArgumentRepair($model))->correct('q', self::TOOL, self::SENT, 'refused', 7), json_encode($answer) ?: '');
        }
    }

    public function testEmptyArgumentsAreAnObjectForTheModel(): void
    {
        $model = $this->createMock(RecoveryModelCall::class);
        $model->method('json')->willReturnCallback(static function (string $topic, array $purposes, string $payload): array {
            self::assertStringContainsString('"sent":{}', $payload);

            return ['arguments' => ['aggregations' => [['field' => 'audio.artist']]]];
        });

        self::assertSame(['aggregations' => [['field' => 'audio.artist']]], (new ToolArgumentRepair($model))->correct('q', self::TOOL, [], 'needs aggregations', 7));
    }
}
