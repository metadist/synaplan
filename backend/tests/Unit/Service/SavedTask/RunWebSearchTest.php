<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Service\SavedTask\RunWebSearch;
use PHPUnit\Framework\TestCase;

final class RunWebSearchTest extends TestCase
{
    private const STEP = ['query' => 'step', 'results' => [['url' => 'https://step.example/']]];
    private const BEFORE = ['query' => 'before', 'results' => [['url' => 'https://before.example/']]];

    public function testTheSearchOfAStepIsTheOneTheAnswerCites(): void
    {
        self::assertSame(self::STEP, RunWebSearch::found(['search_results' => self::STEP], self::BEFORE));
    }

    public function testWithoutASearchStepTheSearchBeforeThePlanIs(): void
    {
        self::assertSame(self::BEFORE, RunWebSearch::found([], self::BEFORE));
        self::assertSame(self::BEFORE, RunWebSearch::found(['search_results' => ['query' => 'step', 'results' => []]], self::BEFORE));
    }

    public function testNothingFoundIsNoSearch(): void
    {
        self::assertNull(RunWebSearch::found([]));
        self::assertNull(RunWebSearch::found(['search_results' => null], ['query' => 'before', 'results' => []]));
    }
}
