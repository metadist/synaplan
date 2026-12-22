<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Notion;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpOAuthState;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Notion\NotionConnectionService;
use App\Service\Mcp\Notion\NotionGateway;
use App\Service\Mcp\Notion\NotionSaveStep;
use App\Service\Mcp\Notion\NotionSharing;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Security\EncryptionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class NotionSaveStepTest extends TestCase
{
    /** @return iterable<string, array{bool, string, bool, string}> */
    public static function accounts(): iterable
    {
        yield 'connected and allowed to act' => [true, McpOAuthState::STATUS_CONNECTED, true, NotionSaveStep::READY];
        yield 'acting is off' => [false, McpOAuthState::STATUS_CONNECTED, true, NotionSaveStep::ACT_OFF];
        yield 'sign-in expired' => [true, McpOAuthState::STATUS_REAUTH_REQUIRED, true, NotionSaveStep::NOT_CONNECTED];
        yield 'connection switched off' => [true, McpOAuthState::STATUS_CONNECTED, false, NotionSaveStep::NOT_CONNECTED];
    }

    #[DataProvider('accounts')]
    public function testStateFollowsWhatTheStepChecks(bool $act, string $oauthStatus, bool $enabled, string $expected): void
    {
        $encryption = new EncryptionService('test-secret', new NullLogger());
        $server = (new McpServerConfig())
            ->setUserId(4)
            ->setName('Notion')
            ->setUrl(NotionConnectionService::MCP_URL)
            ->setAuthMode(McpServerConfig::AUTH_MODE_OAUTH)
            ->setEnabled($enabled);
        $server->setDecryptedOAuthState(new McpOAuthState(status: $oauthStatus, accessToken: 'at'), $encryption);

        self::assertSame($expected, $this->saveStep([$server], $act, $encryption)->state(4));
    }

    public function testAnAccountWithoutAConnectionIsNotConnected(): void
    {
        self::assertSame(NotionSaveStep::NOT_CONNECTED, $this->saveStep([], true, new EncryptionService('test-secret', new NullLogger()))->state(4));
    }

    /** @param list<McpServerConfig> $connections */
    private function saveStep(array $connections, bool $act, EncryptionService $encryption): NotionSaveStep
    {
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByUser')->willReturn($connections);
        $routing = $this->createStub(MultitaskRoutingConfig::class);
        $routing->method('isFeatureEnabled')->willReturnCallback(
            static fn (string $setting, ?int $userId, bool $default): bool => MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED === $setting && 4 === $userId ? $act : $default,
        );

        return new NotionSaveStep($routing, new NotionGateway(
            $servers,
            $encryption,
            $this->createStub(McpClient::class),
            $this->createStub(McpToolRegistry::class),
            $this->createStub(NotionSharing::class),
        ));
    }
}
