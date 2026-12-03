<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Apps;

use App\Entity\McpServerConfig;
use App\Model\Mcp\McpViewChannel;
use App\Repository\ConfigRepository;
use App\Service\Mcp\Apps\McpAppsConfig;
use PHPUnit\Framework\TestCase;

final class McpAppsConfigTest extends TestCase
{
    public function testOffWithoutVariableAndRow(): void
    {
        $config = $this->config(null, []);

        self::assertFalse($config->isEnabled());
        self::assertNull($config->envOverride());
    }

    public function testTheRowDecidesWithoutTheVariable(): void
    {
        self::assertTrue($this->config('', ['0:ENABLED' => '1'])->isEnabled());
        self::assertFalse($this->config('', ['0:ENABLED' => 'off'])->isEnabled());
    }

    public function testTheVariablePinsTheSwitchEitherWay(): void
    {
        $on = $this->config('true', ['0:ENABLED' => '0']);
        $off = $this->config('0', ['0:ENABLED' => '1']);

        self::assertTrue($on->isEnabled());
        self::assertTrue($on->envOverride());
        self::assertFalse($off->isEnabled());
        self::assertFalse($off->envOverride());
    }

    public function testAnUnknownValueLeavesTheDecisionToTheNext(): void
    {
        self::assertTrue($this->config('maybe', ['0:ENABLED' => 'yes'])->isEnabled());
        self::assertFalse($this->config('maybe', ['0:ENABLED' => 'later'])->isEnabled());
    }

    public function testOnlyTheChatIsToldItsViewsAreShown(): void
    {
        $config = $this->config('1', []);

        self::assertTrue($config->viewsShownFor(7, $this->server(42), McpViewChannel::Chat));
        self::assertFalse($config->viewsShownFor(7, $this->server(42), McpViewChannel::Text));
        self::assertFalse($config->viewsShownFor(0, $this->server(42), McpViewChannel::Chat));
        self::assertFalse($this->config('0', [])->viewsShownFor(7, $this->server(42), McpViewChannel::Chat));
    }

    public function testAPersonSwitchesViewsOffPerConnection(): void
    {
        $config = $this->config('1', ['7:CONNECTIONS' => '{"42": false, "43": true}']);

        self::assertFalse($config->viewsShownFor(7, $this->server(42), McpViewChannel::Chat));
        self::assertTrue($config->viewsShownFor(7, $this->server(43), McpViewChannel::Chat));
        self::assertTrue($config->viewsShownFor(7, $this->server(44), McpViewChannel::Chat));
        self::assertTrue($this->config('1', ['7:CONNECTIONS' => 'not json'])->viewsShownFor(7, $this->server(42), McpViewChannel::Chat));
    }

    /**
     * @param array<string, string> $rows "<owner>:<setting>" of group MCP_APPS
     */
    private function config(?string $env, array $rows): McpAppsConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => McpAppsConfig::GROUP === $group ? ($rows[$owner.':'.$setting] ?? null) : null,
        );

        return new McpAppsConfig($repository, $env);
    }

    private function server(int $id): McpServerConfig
    {
        $server = new McpServerConfig();
        (new \ReflectionProperty($server, 'id'))->setValue($server, $id);

        return $server;
    }
}
