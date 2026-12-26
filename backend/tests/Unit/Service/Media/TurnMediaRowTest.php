<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Service\Media\TurnMediaRow;
use App\Service\Message\Handler\Media\MediaJobDetach;
use PHPUnit\Framework\TestCase;

final class TurnMediaRowTest extends TestCase
{
    public function testATurnCountsTheMediumItMadeItself(): void
    {
        self::assertSame('IMAGES', TurnMediaRow::action(['media_type' => 'image']));
        self::assertSame('VIDEOS', TurnMediaRow::action(['media_type' => 'video']));
        self::assertSame('AUDIOS', TurnMediaRow::action(['media_type' => 'audio']));
    }

    /** The job counts it when it ends: a row of the turn as well is a second one for one file (#4139). */
    public function testAMediumAJobInTheBackgroundMakesIsNotCountedByTheTurn(): void
    {
        foreach (['image', 'video', 'audio'] as $type) {
            self::assertNull(TurnMediaRow::action(['media_type' => $type, 'media_job' => ['job_id' => 'job-1', 'type' => $type, 'state' => 'running']]), $type);
        }
    }

    /** Refused because the account already runs as many jobs as it may: no job started, no file was made. */
    public function testATurnThatWasRefusedAtTheCeilingOfJobsHasNoRow(): void
    {
        self::assertNull(TurnMediaRow::action(['media_type' => 'image', 'error' => 'Too many files are being made.', MediaJobDetach::AT_CEILING => true]));
    }

    public function testATurnWithoutAMediumHasNoRow(): void
    {
        self::assertNull(TurnMediaRow::action([]));
        self::assertNull(TurnMediaRow::action(['media_type' => 'document']));
        self::assertNull(TurnMediaRow::action(['media_type' => ['not', 'a', 'type']]));
    }
}
