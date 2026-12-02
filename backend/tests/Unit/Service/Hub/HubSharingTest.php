<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Repository\ConfigRepository;
use App\Service\Hub\HubLevel;
use App\Service\Hub\HubSharing;
use PHPUnit\Framework\TestCase;

final class HubSharingTest extends TestCase
{
    /** @var array<string, string> owner|group|setting => value */
    private array $rows = [];

    public function testNothingIsSharedUntilThePersonChoosesALevel(): void
    {
        $sharing = $this->sharing();

        self::assertSame([], $sharing->levels(7));
        self::assertSame(HubLevel::Off, $sharing->levelOf(7, HubSharing::KIND_MCP, 95));
        self::assertSame([], $sharing->levels(0), 'no one, no sharing');
    }

    public function testALevelIsKeptPerServiceAndPerPerson(): void
    {
        $sharing = $this->sharing();
        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::Read);
        $sharing->set(7, HubSharing::KIND_CUSTOM, 3, HubLevel::All);

        self::assertSame(['mcp:95' => HubLevel::Read, 'custom:3' => HubLevel::All], $sharing->levels(7));
        self::assertSame(HubLevel::Off, $sharing->levelOf(8, HubSharing::KIND_MCP, 95), 'another person shares nothing');
        self::assertSame('{"mcp:95":"read","custom:3":"all"}', $this->rows['7|HUB|SHARING']);
        self::assertArrayNotHasKey('0|HUB|SHARING', $this->rows, 'never an instance row');
    }

    public function testOffRemovesTheServiceAndTheLastOneTheRow(): void
    {
        $sharing = $this->sharing();
        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::All);
        $sharing->set(7, HubSharing::KIND_MCP, 96, HubLevel::Read);
        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::Off);

        self::assertSame(['mcp:96' => HubLevel::Read], $sharing->levels(7));

        $sharing->set(7, HubSharing::KIND_MCP, 96, HubLevel::Off);
        self::assertArrayNotHasKey('7|HUB|SHARING', $this->rows);
    }

    public function testAnEntryThatIsNotAServiceOrALevelIsIgnored(): void
    {
        $this->rows['7|HUB|SHARING'] = '{"mcp:95":"read","mcp:0":"all","custom:x":"all","mail:4":"all","mcp:96":"everything","custom:3":"off"}';

        self::assertSame(['mcp:95' => HubLevel::Read], $this->sharing()->levels(7));

        $this->rows['7|HUB|SHARING'] = 'not json';
        self::assertSame([], $this->sharing()->levels(7));
    }

    private function sharing(): HubSharing
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(fn (int $owner, string $group, string $setting): ?string => $this->rows["$owner|$group|$setting"] ?? null);
        $config->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value) {
            $this->rows["$owner|$group|$setting"] = $value;

            return new \App\Entity\Config();
        });
        $config->method('deleteValue')->willReturnCallback(function (int $owner, string $group, string $setting): bool {
            unset($this->rows["$owner|$group|$setting"]);

            return true;
        });

        return new HubSharing($config);
    }
}
