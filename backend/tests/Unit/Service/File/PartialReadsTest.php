<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\PartialRead;
use App\Service\File\PartialReads;
use App\Service\File\ReadingNote;
use PHPUnit\Framework\TestCase;

final class PartialReadsTest extends TestCase
{
    private const SECOND = 1_000_000_000;

    public function testAChainWithoutAUsableReadHasNoResultAndKeepsItsTime(): void
    {
        $reads = new PartialReads(0);
        $reads->judge(['verdict' => 'empty', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'empty']]);

        self::assertFalse($reads->hasOne());
        self::assertNull($reads->result([]));
        // Nothing usable yet: the chain keeps trying however long it took.
        self::assertFalse($reads->outOfTime(10 * PartialRead::CHAIN_BUDGET_SECONDS * self::SECOND));
    }

    public function testAUsableReadIsTheResultAndStartsTheClock(): void
    {
        $reads = new PartialReads(0);
        $thin = ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => 700, 'units' => 40, 'unread' => 30];
        $reads->judge(['verdict' => 'thin', 'passed' => false, 'gate' => $thin, 'pair' => ['Ten pages', ['ext' => 'pdf', 'gate' => $thin]]]);

        self::assertTrue($reads->hasOne());
        self::assertFalse($reads->outOfTime(PartialRead::CHAIN_BUDGET_SECONDS * self::SECOND));
        self::assertTrue($reads->outOfTime((PartialRead::CHAIN_BUDGET_SECONDS + 1) * self::SECOND));

        $result = $reads->result([]);
        self::assertNotNull($result);
        self::assertSame(ReadingNote::partial(40, 30)."\n\nTen pages", $result[0]);
    }

    /**
     * The count of a step without usable text is remembered: the flat text
     * of the next step is checked against it and does not pass as complete.
     */
    public function testAnEmptyStepsCountIsUsedOnTheNextStep(): void
    {
        $reads = new PartialReads(0);
        $reads->judge(['verdict' => 'empty', 'passed' => false, 'gate' => ['passed' => false, 'reason' => 'empty', 'substance' => 0, 'units' => 40, 'unread' => 40]]);

        $step = $reads->judge(['verdict' => 'not_applicable', 'passed' => true, 'pair' => ['Confidential - ACME GmbH', ['ext' => 'pptx', 'gate' => ['passed' => true, 'reason' => 'not_applicable']]]]);

        self::assertFalse($step['passed']);
        self::assertSame('thin', $step['verdict']);
        self::assertTrue($reads->hasOne());
    }

    public function testAStepThatPassesIsNotKeptAsAPartialRead(): void
    {
        $reads = new PartialReads(0);
        $step = $reads->judge(['verdict' => 'quality_ok', 'passed' => true, 'pair' => ['Whole document', ['gate' => ['passed' => true, 'reason' => 'quality_ok']]]]);

        self::assertTrue($step['passed']);
        self::assertFalse($reads->hasOne());
    }
}
