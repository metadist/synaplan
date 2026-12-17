<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Source;

use App\Entity\CustomTool;
use App\Repository\ConfigRepository;
use App\Repository\CustomToolRepository;
use App\Service\Tool\Source\CustomToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\TestCase;

/**
 * The admin switch for custom HTTP tools takes them out of the registry, so
 * neither the chat loop nor the Hub offers or calls one while it is off.
 */
final class CustomToolSourceTest extends TestCase
{
    public function testWhileCustomHttpToolsAreOffNoneIsATool(): void
    {
        $tools = $this->createMock(CustomToolRepository::class);
        $tools->expects(self::never())->method('findEnabledByOwner');
        $tools->expects(self::never())->method('findEnabledByIds');

        self::assertSame([], (new CustomToolSource($tools, self::config(false)))->describe(7));
    }

    public function testWhileTheyAreOnThePersonsOwnToolIsOne(): void
    {
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('findEnabledByOwner')->willReturn([new CustomTool(7, 'order_status', 'Order status')]);
        $tools->method('findEnabledByIds')->willReturn([]);

        $names = array_map(static fn (ToolDescriptor $tool): string => $tool->name, (new CustomToolSource($tools, self::config(true)))->describe(7));

        self::assertSame(['custom:order_status'], $names);
    }

    private static function config(bool $on): ToolsConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => ToolsConfig::KEY_CUSTOM_HTTP_ENABLED === $key ? ($on ? '1' : '0') : null);

        return new ToolsConfig($config);
    }
}
