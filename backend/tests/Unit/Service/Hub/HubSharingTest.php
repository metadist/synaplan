<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Service\Hub\HubLevel;
use App\Service\Hub\HubSharing;
use PHPUnit\Framework\TestCase;

final class HubSharingTest extends TestCase
{
    use ConfigRowsTrait;

    public function testNothingIsSharedUntilThePersonChoosesALevel(): void
    {
        $sharing = new HubSharing($this->configOverRows());

        self::assertSame([], $sharing->levels(7));
        self::assertSame(HubLevel::Off, $sharing->levelOf(7, HubSharing::KIND_MCP, 95));
        self::assertSame([], $sharing->levels(0), 'no one, no sharing');
    }

    public function testEachServiceIsItsOwnRowOfThePerson(): void
    {
        $sharing = new HubSharing($this->configOverRows());
        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::Read);
        $sharing->set(7, HubSharing::KIND_CUSTOM, 3, HubLevel::All);

        self::assertSame(['mcp:95' => HubLevel::Read, 'custom:3' => HubLevel::All], $sharing->levels(7));
        self::assertSame(HubLevel::Off, $sharing->levelOf(8, HubSharing::KIND_MCP, 95), 'another person shares nothing');
        self::assertSame(['7|HUB|mcp:95' => 'read', '7|HUB|custom:3' => 'all'], $this->configRows);
    }

    public function testChangingOneServiceLeavesTheOthersAsTheyAre(): void
    {
        $sharing = new HubSharing($this->configOverRows());
        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::All);
        $sharing->set(7, HubSharing::KIND_MCP, 96, HubLevel::Read);

        $sharing->set(7, HubSharing::KIND_MCP, 95, HubLevel::Off);
        self::assertSame(['mcp:96' => HubLevel::Read], $sharing->levels(7));
        self::assertArrayNotHasKey('7|HUB|mcp:95', $this->configRows, 'off deletes the row');

        // Another request that still holds an earlier picture only writes its own service.
        $sharing->set(7, HubSharing::KIND_MCP, 96, HubLevel::All);
        self::assertSame(['mcp:96' => HubLevel::All], $sharing->levels(7), 'what was switched off stays off');
    }

    public function testARowThatIsNotAServiceOrALevelIsIgnored(): void
    {
        $this->configRows = [
            '7|HUB|mcp:95' => 'read',
            '7|HUB|mcp:0' => 'all',
            '7|HUB|custom:x' => 'all',
            '7|HUB|mail:4' => 'all',
            '7|HUB|mcp:96' => 'everything',
            '7|HUB|custom:3' => 'off',
            '0|HUB|mcp:97' => 'all',
        ];

        self::assertSame(['mcp:95' => HubLevel::Read], (new HubSharing($this->configOverRows()))->levels(7), 'an instance row shares nothing for anyone');
    }
}
