<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Widget;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Widget\WidgetExportService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;

class WidgetExportServiceTest extends TestCase
{
    public function testResolveTimezoneWithValidTimezone(): void
    {
        $tz = WidgetExportService::resolveTimezone('Europe/Berlin');

        $this->assertSame('Europe/Berlin', $tz->getName());
    }

    public function testResolveTimezoneWithUtc(): void
    {
        $tz = WidgetExportService::resolveTimezone('UTC');

        $this->assertSame('UTC', $tz->getName());
    }

    public function testResolveTimezoneFallsBackToUtcOnInvalidInput(): void
    {
        $tz = WidgetExportService::resolveTimezone('Invalid/Timezone');

        $this->assertSame('UTC', $tz->getName());
    }

    public function testResolveTimezoneFallsBackToUtcOnEmptyString(): void
    {
        $tz = WidgetExportService::resolveTimezone('');

        $this->assertSame('UTC', $tz->getName());
    }

    public function testResolveTimezoneWithAmericaNewYork(): void
    {
        $tz = WidgetExportService::resolveTimezone('America/New_York');

        $this->assertSame('America/New_York', $tz->getName());
    }

    public function testResolveTimezoneWithAsiaTokyo(): void
    {
        $tz = WidgetExportService::resolveTimezone('Asia/Tokyo');

        $this->assertSame('Asia/Tokyo', $tz->getName());
    }

    public function testAWidgetNameThatLooksLikeAFormulaStaysText(): void
    {
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findSessionsByWidget')->willReturn(['sessions' => [], 'total' => 0]);
        $sessions->method('countSessionsByModeWithFilters')->willReturn(['ai' => 0, 'human' => 0, 'waiting' => 0, 'internal' => 0]);
        $service = new WidgetExportService($sessions, $this->createStub(ChatRepository::class), $this->createStub(MessageRepository::class));

        $path = $service->exportToExcel((new Widget())->setName('=1+1'));
        try {
            $cell = IOFactory::load($path)->getSheetByNameOrThrow('Overview')->getCell('B3');
        } finally {
            unlink($path);
        }

        self::assertSame(DataType::TYPE_STRING, $cell->getDataType());
        self::assertStringContainsString('=1+1', (string) $cell->getValue());
    }
}
