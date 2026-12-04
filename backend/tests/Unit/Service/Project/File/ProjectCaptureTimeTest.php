<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Service\Project\File\ProjectCaptureTime;
use PHPUnit\Framework\TestCase;

final class ProjectCaptureTimeTest extends TestCase
{
    public function testTheCameraOffsetWins(): void
    {
        $taken = ProjectCaptureTime::parse('2026:06:14 18:30:00', '+02:00', 'America/New_York');

        self::assertSame('2026-06-14T16:30:00+00:00', $taken?->format(\DATE_ATOM));
    }

    public function testWithoutAnOffsetTheProjectZoneIsUsed(): void
    {
        $taken = ProjectCaptureTime::parse('2026:01:10 09:00:00', null, 'Europe/Berlin');

        self::assertSame('2026-01-10T08:00:00+00:00', $taken?->format(\DATE_ATOM));
    }

    public function testWithoutAnyZoneItIsUtc(): void
    {
        self::assertSame('2026-01-10T09:00:00+00:00', ProjectCaptureTime::parse('2026:01:10 09:00:00', 'junk', 'Not/AZone')?->format(\DATE_ATOM));
    }

    public function testADateThatCannotBeTrueIsNull(): void
    {
        self::assertNull(ProjectCaptureTime::parse('0000:00:00 00:00:00', null, null));
        self::assertNull(ProjectCaptureTime::parse('2026:02:31 10:00:00', null, null));
        self::assertNull(ProjectCaptureTime::parse('2999:01:01 10:00:00', null, null));
        self::assertNull(ProjectCaptureTime::parse('1969:12:31 23:00:00', null, null));
        self::assertNull(ProjectCaptureTime::parse('yesterday', null, null));
        self::assertNull(ProjectCaptureTime::parse(['2026:01:10 09:00:00'], null, null));
    }

    public function testOnlyAJpegOnDiskIsOpened(): void
    {
        self::assertNull(ProjectCaptureTime::of('/nonexistent/photo.jpg', 'jpg', null));
        self::assertNull(ProjectCaptureTime::of(__FILE__, 'png', null));
        self::assertNull(ProjectCaptureTime::of(__FILE__, 'tiff', null));
        self::assertNull(ProjectCaptureTime::of(__FILE__, 'jpg', null));
    }
}
