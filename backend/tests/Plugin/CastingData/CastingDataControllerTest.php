<?php

declare(strict_types=1);

namespace App\Tests\Plugin\CastingData;

use App\Entity\User;
use App\Service\PluginDataService;
use PHPUnit\Framework\TestCase;
use Plugin\CastingData\Controller\CastingDataController;
use Plugin\CastingData\Service\CastingApiClient;
use Plugin\CastingData\Service\CastingApiUrlPolicy;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class CastingDataControllerTest extends TestCase
{
    private const OWNER = 5;

    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    /** @var list<array<string, mixed>> */
    private array $saved = [];

    private int $connectionTests = 0;

    public function testAnotherAccountGetsNoConfig(): void
    {
        $this->stored = ['api_url' => 'https://backstage.example.com', 'api_key' => 'sk_live_1234567890', 'enabled' => true];

        $response = $this->controller()->getConfig(self::OWNER + 1, $this->user(self::OWNER));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => 'Unauthorized'], $this->body($response));
    }

    public function testAFreshAccountSeesAnEmptyConfig(): void
    {
        $response = $this->controller()->getConfig(self::OWNER, $this->user(self::OWNER));

        self::assertSame(
            ['api_url' => '', 'api_key_masked' => '', 'enabled' => false, 'has_api_key' => false],
            $this->body($response),
        );
    }

    public function testTheStoredKeyLeavesOnlyMasked(): void
    {
        $this->stored = ['api_url' => 'https://backstage.example.com', 'api_key' => 'sk_live_1234567890', 'enabled' => true];

        $body = $this->body($this->controller()->getConfig(self::OWNER, $this->user(self::OWNER)));

        self::assertSame('sk_l...****', $body['api_key_masked']);
        self::assertTrue($body['has_api_key']);
        self::assertStringNotContainsString('1234567890', (string) json_encode($body));
    }

    public function testSavingTheMaskedKeyKeepsTheStoredOne(): void
    {
        $this->stored = ['api_url' => 'https://backstage.example.com', 'api_key' => 'sk_live_1234567890', 'enabled' => false];
        $request = Request::create('/', 'PUT', content: (string) json_encode(['api_key' => 'sk_l...****', 'enabled' => true]));

        $response = $this->controller()->updateConfig($request, self::OWNER, $this->user(self::OWNER));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['api_url' => 'https://backstage.example.com', 'api_key' => 'sk_live_1234567890', 'enabled' => true]],
            $this->saved,
        );
    }

    public function testTheConnectionTestWaitsForAnAddressAndAKey(): void
    {
        $this->stored = ['api_url' => 'https://backstage.example.com', 'api_key' => '', 'enabled' => true];

        $body = $this->body($this->controller()->testConnection(self::OWNER, $this->user(self::OWNER)));

        self::assertSame(['success' => false, 'message' => 'API URL and API Key must be configured first'], $body);
        self::assertSame(0, $this->connectionTests);
    }

    private function controller(): CastingDataController
    {
        $pluginData = $this->createStub(PluginDataService::class);
        $pluginData->method('get')->willReturnCallback(fn (): ?array => $this->stored);
        $pluginData->method('set')->willReturnCallback(function (int $userId, string $plugin, string $type, string $key, array $data): void {
            $this->saved[] = $data;
        });

        $apiClient = $this->createStub(CastingApiClient::class);
        $apiClient->method('testConnection')->willReturnCallback(function (): bool {
            ++$this->connectionTests;

            return true;
        });

        $controller = new CastingDataController($pluginData, $apiClient, new NullLogger(), $this->createStub(CastingApiUrlPolicy::class));
        $controller->setContainer(new Container());

        return $controller;
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
