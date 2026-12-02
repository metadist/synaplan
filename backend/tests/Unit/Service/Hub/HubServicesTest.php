<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\CustomTool;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\CustomToolRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Hub\HubLevel;
use App\Service\Hub\HubServiceNotFoundException;
use App\Service\Hub\HubServiceNotShareableException;
use App\Service\Hub\HubServices;
use App\Service\Hub\HubSharing;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Tool\ToolsConfig;
use PHPUnit\Framework\TestCase;

final class HubServicesTest extends TestCase
{
    /** @var array<string, string> */
    private array $rows = [];

    public function testThePersonSeesTheirOwnServicesWithWhatTheyShare(): void
    {
        $this->rows['7|HUB|SHARING'] = '{"mcp:96":"read","mcp:95":"all"}';

        self::assertSame([
            ['kind' => 'mcp', 'id' => 95, 'name' => 'OpenCloud', 'enabled' => true, 'shareable' => false, 'level' => 'off', 'tools' => null, 'note' => HubServices::NOTE_BROWSER_ONLY],
            ['kind' => 'mcp', 'id' => 96, 'name' => 'Jira', 'enabled' => true, 'shareable' => true, 'level' => 'read', 'tools' => 2, 'note' => null],
            ['kind' => 'custom', 'id' => 3, 'name' => 'Weather', 'enabled' => false, 'shareable' => true, 'level' => 'off', 'tools' => 1, 'note' => HubServices::NOTE_DISABLED],
        ], $this->services()->list($this->user()));
    }

    public function testSharingIsForTheirOwnServicesAndNeverTheBrowserOnlyOne(): void
    {
        $services = $this->services();

        self::assertSame('all', $services->share($this->user(), HubSharing::KIND_MCP, 96, HubLevel::All)['level']);
        self::assertSame('{"mcp:96":"all"}', $this->rows['7|HUB|SHARING']);
        self::assertSame('off', $services->share($this->user(), HubSharing::KIND_MCP, 95, HubLevel::Off)['level'], 'switching it off is always allowed');

        $this->expectException(HubServiceNotShareableException::class);
        $services->share($this->user(), HubSharing::KIND_MCP, 95, HubLevel::Read);
    }

    public function testAnotherPersonsServiceIsNotFound(): void
    {
        $this->expectException(HubServiceNotFoundException::class);
        $this->services()->share($this->user(), HubSharing::KIND_CUSTOM, 99, HubLevel::Read);
    }

    private function services(): HubServices
    {
        $builtIn = (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl('http://opencloud-mcp:8090/mcp')->setEnabled(true)->setAuthMode(McpServerConfig::AUTH_MODE_OIDC);
        (new \ReflectionProperty($builtIn, 'id'))->setValue($builtIn, 95);
        $jira = (new McpServerConfig())->setUserId(7)->setName('Jira')->setUrl('https://mcp.example.com/mcp')->setEnabled(true);
        (new \ReflectionProperty($jira, 'id'))->setValue($jira, 96);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByUser')->willReturn([$builtIn, $jira]);
        $servers->method('findByIdAndUser')->willReturnCallback(static fn (int $id, int $userId): ?McpServerConfig => 7 !== $userId ? null : match ($id) {
            95 => $builtIn,
            96 => $jira,
            default => null,
        });
        $weather = new CustomTool(7, 'weather', 'Weather');
        $weather->setEnabled(false);
        (new \ReflectionProperty($weather, 'id'))->setValue($weather, 3);
        $custom = $this->createStub(CustomToolRepository::class);
        $custom->method('findByOwner')->willReturn([$weather]);
        $custom->method('findOneForOwner')->willReturnCallback(static fn (int $id, int $owner): ?CustomTool => 3 === $id && 7 === $owner ? $weather : null);
        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('cachedToolsFor')->willReturnCallback(static fn (McpServerConfig $server): ?array => 96 === $server->getId() ? [
            ['name' => 'search', 'description' => '', 'inputSchema' => [], 'annotations' => []],
            ['name' => 'create', 'description' => '', 'inputSchema' => [], 'annotations' => []],
        ] : null);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(fn (int $owner, string $group, string $setting): ?string => '0|TOOLS|CUSTOM_HTTP_ENABLED' === "$owner|$group|$setting" ? '1' : ($this->rows["$owner|$group|$setting"] ?? null));
        $config->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value) {
            $this->rows["$owner|$group|$setting"] = $value;

            return new \App\Entity\Config();
        });

        return new HubServices($servers, $custom, $registry, new HubSharing($config), new ToolsConfig($config));
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty($user, 'id'))->setValue($user, 7);

        return $user;
    }
}
