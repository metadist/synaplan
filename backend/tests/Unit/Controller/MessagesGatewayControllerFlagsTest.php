<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Credential\UserProviderKeyResolver;
use App\AI\Messages\AppChatCredential;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\WebSearchTool;
use App\Controller\MessagesGatewayController;
use App\Entity\AuditLogEntry;
use App\Entity\Config;
use App\Entity\User;
use App\Repository\AuditLogEntryRepository;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\AuditLogWriter;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The settings endpoint behind Manage → Developer & devices → Coding clients.
 * It writes one BCONFIG row
 * per submitted setting, so an unnoticed type slip would silently persist
 * garbage that only surfaces on the next gateway request.
 */
final class MessagesGatewayControllerFlagsTest extends TestCase
{
    private ConfigRepository&MockObject $configRepository;
    private MessagesGatewayConfig&MockObject $config;
    private WebSearchTool&MockObject $webSearchTool;
    private AnalyzeImageTool&MockObject $analyzeImageTool;
    private MessagesGatewayController $controller;

    /** @var list<AuditLogEntry> */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->config = $this->createMock(MessagesGatewayConfig::class);
        $this->webSearchTool = $this->createMock(WebSearchTool::class);
        $this->analyzeImageTool = $this->createMock(AnalyzeImageTool::class);
        $auditRepository = $this->createMock(AuditLogEntryRepository::class);
        $auditRepository->method('save')->willReturnCallback(function (AuditLogEntry $entry): void {
            $this->auditEntries[] = $entry;
        });
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static function (callable $callback): mixed {
                return $callback();
            }
        );

        $this->controller = new MessagesGatewayController(
            $this->config,
            $this->createStub(UserProviderKeyResolver::class),
            $this->createStub(ProviderKeyStore::class),
            $this->configRepository,
            $this->createStub(RateLimitService::class),
            new PremiumFeatureGate(new BillingService('', new StripePriceMap([]))),
            $this->webSearchTool,
            $this->analyzeImageTool,
            $this->createStub(GatewayToolCatalog::class),
            $this->createStub(McpServerConfigRepository::class),
            new NullLogger(),
            $this->createStub(AppChatCredential::class),
            new AuditLogWriter($auditRepository),
            $entityManager,
        );

        $this->grantAdmin(true);
    }

    public function testRejectsNonAdmin(): void
    {
        $this->grantAdmin(false);

        $response = $this->controller->putFlags($this->request(['enabled' => true]), $this->makeUser());

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame([], $this->auditEntries);
    }

    public function testWritesEveryValueKind(): void
    {
        $this->webSearchTool->method('isAvailable')->willReturn(true);
        $written = [];
        $this->configRepository->method('setValue')
            ->willReturnCallback(function (int $ownerId, string $group, string $setting, string $value) use (&$written): Config {
                $this->assertSame(0, $ownerId);
                $this->assertSame(MessagesGatewayConfig::CONFIG_GROUP, $group);
                $written[$setting] = $value;

                return new Config();
            });

        $response = $this->controller->putFlags($this->request([
            'mcp_tools_enabled' => true,
            'session_summary_enabled' => false,
            'mcp_max_iterations' => 12,
            'vision_max_images' => 4,
            'vision_mode' => 'OFF',
            'vision_image_detail' => 'low',
            'web_search_mode' => 'synaplan',
        ]), $this->makeUser());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame([
            'MCP_TOOLS_ENABLED' => '1',
            'SESSION_SUMMARY_ENABLED' => '0',
            'WEB_SEARCH_MODE' => 'synaplan',
            'VISION_MODE' => 'off',
            'VISION_IMAGE_DETAIL' => 'low',
            'MCP_MAX_ITERATIONS' => '12',
            'VISION_MAX_IMAGES' => '4',
        ], $written);

        $payload = $this->decode($response);
        $this->assertTrue($payload['success']);
        $this->assertSame(12, $payload['updated']['mcp_max_iterations']);
        $this->assertSame('off', $payload['updated']['vision_mode']);
        $this->assertFalse($payload['updated']['session_summary_enabled']);
    }

    public function testOmittedSettingsAreLeftAlone(): void
    {
        $this->configRepository->expects($this->once())->method('setValue');

        $response = $this->controller->putFlags($this->request(['enabled' => true]), $this->makeUser());

        $this->assertSame(['enabled' => true], $this->decode($response)['updated']);
    }

    public function testEmptyFlagUpdateEmitsAnObjectNotAnArray(): void
    {
        $this->configRepository->expects($this->never())->method('setValue');

        $response = $this->controller->putFlags($this->request([]), $this->makeUser());

        $raw = (string) $response->getContent();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('"updated":{}', $raw);
        $decoded = json_decode($raw, false, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsObject($decoded);
        $this->assertTrue($decoded->success);
        $this->assertIsObject($decoded->updated);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'unknown vision mode' => [['vision_mode' => 'sometimes'], 'vision_mode must be one of'];
        yield 'unknown image detail' => [['vision_image_detail' => 'ultra'], 'vision_image_detail must be one of'];
        yield 'unknown web search mode' => [['web_search_mode' => 'maybe'], 'web_search_mode must be one of'];
        yield 'iterations out of range' => [['mcp_max_iterations' => 999], 'mcp_max_iterations must be an integer'];
        yield 'search rounds out of range' => [['web_search_max_rounds' => 9], 'web_search_max_rounds must be an integer'];
        yield 'fetch cap out of range' => [['web_fetch_max_per_turn' => 11], 'web_fetch_max_per_turn must be an integer'];
        yield 'unknown knowledge tools' => [['knowledge_tools' => 'everyone'], 'knowledge_tools must be one of'];
        yield 'negative image cap' => [['vision_max_images' => -1], 'vision_max_images must be an integer'];
        yield 'non-numeric image cap' => [['vision_max_images' => 'lots'], 'vision_max_images must be an integer'];
        yield 'non-boolean flag' => [['enabled' => 'perhaps'], 'enabled must be a boolean'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidValues')]
    public function testInvalidValuesAreRejectedWithoutWriting(array $body, string $expectedError): void
    {
        $this->configRepository->expects($this->never())->method('setValue');

        $response = $this->controller->putFlags($this->request($body), $this->makeUser());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertStringContainsString($expectedError, $this->decode($response)['error']);
    }

    public function testSynaplanModesNeedTheCapabilityToBeConfigured(): void
    {
        $this->webSearchTool->method('isAvailable')->willReturn(false);
        $this->analyzeImageTool->method('isAvailable')->willReturn(false);
        $this->configRepository->expects($this->never())->method('setValue');

        $search = $this->controller->putFlags(
            $this->request(['web_search_mode' => 'synaplan']),
            $this->makeUser(),
        );
        $vision = $this->controller->putFlags(
            $this->request(['vision_mode' => 'synaplan']),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $search->getStatusCode());
        $this->assertStringContainsString(
            'requires a configured web search provider',
            $this->decode($search)['error'],
        );
        $this->assertSame(Response::HTTP_BAD_REQUEST, $vision->getStatusCode());
        $this->assertStringContainsString(
            'requires a configured Synaplan vision',
            $this->decode($vision)['error'],
        );
    }

    public function testInvalidJsonIsRejected(): void
    {
        $response = $this->controller->putFlags(
            new Request(server: ['CONTENT_TYPE' => 'application/json'], content: 'not json'),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame([], $this->auditEntries);
    }

    public function testFlagUpdateWritesAnAuditRowWithOldAndNewValues(): void
    {
        $this->configRepository->method('getValue')->willReturn('0');

        $response = $this->controller->putFlags($this->request(['enabled' => true]), $this->makeUser());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->auditEntries);
        $entry = $this->auditEntries[0];
        $this->assertSame('messages_gateway.flags', $entry->getAction());
        $this->assertSame('messages_gateway', $entry->getResourceKind());
        $subject = $entry->getSubject();
        $this->assertIsArray($subject);
        $this->assertSame(['old' => '0', 'new' => '1'], $subject['changes']['ENABLED']);
        $encoded = json_encode($subject);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('sk-', $encoded);
    }

    public function testUpstreamUpdateWritesOneRedactedAuditRow(): void
    {
        $this->config->method('upstreamUrl')->willReturnOnConsecutiveCalls(
            'https://old.example/v1?api_key=sk-old',
            'https://api.example:8443/v1?token=sk-new',
            'https://api.example:8443/v1?token=sk-new',
        );
        $this->config->expects($this->once())->method('setUpstreamUrl')->with('https://api.example:8443/v1?token=sk-new', 7);

        $response = $this->controller->putUpstream(
            $this->request(['upstream_url' => 'https://api.example:8443/v1?token=sk-new']),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->auditEntries);
        $entry = $this->auditEntries[0];
        $this->assertSame('messages_gateway.upstream', $entry->getAction());
        $subject = $entry->getSubject();
        $this->assertIsArray($subject);
        $this->assertSame(
            ['old' => 'https://old.example/v1', 'new' => 'https://api.example:8443/v1'],
            $subject['changes']['UPSTREAM_URL'],
        );
        $encoded = json_encode($subject);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('sk-', $encoded);
    }

    public function testRejectedUpstreamWritesNoAuditRow(): void
    {
        $this->config->method('upstreamUrl')->willReturn('https://api.anthropic.com');
        $this->config->method('setUpstreamUrl')->willThrowException(new \InvalidArgumentException('Upstream URL is not a valid absolute URL.'));

        $response = $this->controller->putUpstream($this->request(['upstream_url' => 'not a url']), $this->makeUser());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame([], $this->auditEntries);
    }

    public function testAliasUpdateWritesOneAuditRowWithOldAndNewMaps(): void
    {
        $this->config->method('modelAliases')->willReturn(['claude-3' => 'old-model']);

        $response = $this->controller->putAliases(
            $this->request(['model_aliases' => ['claude-3' => 'new-model', '' => 'drop-me']]),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->auditEntries);
        $entry = $this->auditEntries[0];
        $this->assertSame('messages_gateway.aliases', $entry->getAction());
        $subject = $entry->getSubject();
        $this->assertIsArray($subject);
        $this->assertSame(
            ['old' => ['claude-3' => 'old-model'], 'new' => ['claude-3' => 'new-model']],
            $subject['changes']['MODEL_ALIASES'],
        );
    }

    public function testRejectedAliasWriteCreatesNoAuditRow(): void
    {
        $response = $this->controller->putAliases($this->request(['model_aliases' => 'nope']), $this->makeUser());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame([], $this->auditEntries);
    }

    public function testASettingTheEnvironmentPinsIsRefusedAndNothingIsWritten(): void
    {
        $this->config->method('pinnedSettings')->willReturn(['enabled' => 'FEATURE_MESSAGES_GATEWAY_ENABLED']);
        $this->configRepository->expects($this->never())->method('setValue');

        $response = $this->controller->putFlags(
            $this->request(['mcp_max_iterations' => 4, 'enabled' => false]),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame(
            'enabled is set by the environment variable FEATURE_MESSAGES_GATEWAY_ENABLED, so this change was not saved. Change or remove that variable in your deployment to manage the setting here.',
            $this->decode($response)['error'],
        );
        $this->assertSame([], $this->auditEntries);
    }

    public function testASettingNextToAPinnedOneIsStillWritten(): void
    {
        $this->config->method('pinnedSettings')->willReturn(['enabled' => 'FEATURE_MESSAGES_GATEWAY_ENABLED']);
        $this->configRepository->expects($this->once())->method('setValue')
            ->with(0, MessagesGatewayConfig::CONFIG_GROUP, 'MCP_MAX_ITERATIONS', '4')
            ->willReturn(new Config());

        $response = $this->controller->putFlags($this->request(['mcp_max_iterations' => 4]), $this->makeUser());

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testAPinnedAliasMapIsRefusedAndNothingIsWritten(): void
    {
        $refusal = 'model_aliases is set by the environment variable CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES, so this change was not saved.';
        $this->config->expects($this->once())->method('pinnedRefusal')->with(MessagesGatewayConfig::KEY_MODEL_ALIASES)->willReturn($refusal);
        $this->configRepository->expects($this->never())->method('setValue');

        $response = $this->controller->putAliases(
            $this->request(['model_aliases' => ['claude-3' => 'new-model']]),
            $this->makeUser(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame($refusal, $this->decode($response)['error']);
        $this->assertSame([], $this->auditEntries);
    }

    private function grantAdmin(bool $granted): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($granted);

        $container = new Container();
        $container->set('security.authorization_checker', $checker);
        $this->controller->setContainer($container);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        return new Request(
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    private function makeUser(): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
