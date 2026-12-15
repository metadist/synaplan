<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ConfigController;
use App\Entity\Config;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Model\RoutingModelsService;
use App\Service\ModelConfigService;
use App\Tests\Unit\Controller\Support\BuildsConfigController;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Coverage for the planner model route (#1143). Since §0 #20 the planner,
 * reader and checker are instance settings: the route reads the instance
 * rows, still checks what an older client sends, and stores nothing.
 */
final class ConfigControllerPlannerModelTest extends TestCase
{
    use BuildsConfigController;

    private EntityManagerInterface&MockObject $em;
    private ConfigRepository&MockObject $configRepository;
    private ModelRepository&MockObject $modelRepository;
    private ModelConfigService&MockObject $modelConfigService;
    private ConfigController $controller;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->modelRepository = $this->createMock(ModelRepository::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);

        $this->controller = $this->buildConfigController(
            routingModels: new RoutingModelsService($this->em, $this->configRepository, $this->modelRepository, $this->modelConfigService),
        );

        $this->controller->setContainer(new Container());
    }

    public function testGetRejectsUnauthenticatedRequest(): void
    {
        $response = $this->controller->getPlannerModel(null);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testGetReturnsTheInstanceModelAndIgnoresAPersonalRow(): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria): ?Config {
                if ('PLAN' !== ($criteria['setting'] ?? null)) {
                    return null;
                }

                return match ($criteria['ownerId'] ?? null) {
                    7 => $this->makeConfig(7, 'PLAN', '12'),
                    0 => $this->makeConfig(0, 'PLAN', '30'),
                    default => null,
                };
            });

        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeActiveModel($id));
        $this->modelConfigService->method('getDefaultModel')->willReturn(7);

        $response = $this->controller->getPlannerModel($this->makeUser(7));
        $payload = $this->decode($response);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertTrue($payload['success']);
        $this->assertSame(30, $payload['modelId']);
        $this->assertSame(7, $payload['fallbackModelId']);
    }

    public function testGetReturnsNullWhenNoOverrideConfigured(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(null);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $response = $this->controller->getPlannerModel($this->makeUser(7));
        $payload = $this->decode($response);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertNull($payload['modelId']);
        $this->assertNull($payload['fallbackModelId']);
    }

    public function testGetIgnoresAnInactiveInstanceModel(): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria): ?Config {
                if (0 === ($criteria['ownerId'] ?? null) && 'PLAN' === ($criteria['setting'] ?? null)) {
                    return $this->makeConfig(0, 'PLAN', '99');
                }

                return null;
            });

        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeInactiveModel($id));
        $this->modelConfigService->method('getDefaultModel')->willReturn(7);

        $response = $this->controller->getPlannerModel($this->makeUser(7));
        $payload = $this->decode($response);

        $this->assertNull($payload['modelId']);
    }

    public function testSaveRejectsUnauthenticatedRequest(): void
    {
        $response = $this->controller->savePlannerModel($this->makeRequest(['modelId' => 12]), null);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testSaveRejectsPayloadWithoutModelIdKey(): void
    {
        $response = $this->controller->savePlannerModel($this->makeRequest(['foo' => 1]), $this->makeUser(7));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testSaveStoresNothingAndAnswersWithTheInstanceSelection(): void
    {
        $this->configRepository
            ->method('findOneBy')
            // An old instance row for the reader is never read again (§0 #212).
            ->willReturnCallback(fn (array $criteria): ?Config => 0 === ($criteria['ownerId'] ?? null) && 'READ' === ($criteria['setting'] ?? null)
                ? $this->makeConfig(0, 'READ', '40')
                : null);
        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeActiveModel($id));

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('remove');
        $this->em->expects($this->never())->method('flush');

        foreach ([['modelId' => 12], ['modelId' => null], ['readingModelId' => 15, 'checkingModelId' => 22]] as $payload) {
            $response = $this->controller->savePlannerModel($this->makeRequest($payload), $this->makeUser(7));
            $body = $this->decode($response);

            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) json_encode($payload));
            $this->assertNull($body['modelId']);
            $this->assertNull($body['readingModelId']);
            $this->assertNull($body['checkingModelId']);
        }
    }

    public function testSaveRejectsInactiveModel(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(null);
        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeInactiveModel($id));

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');

        $response = $this->controller->savePlannerModel(
            $this->makeRequest(['modelId' => 12]),
            $this->makeUser(7),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testSaveRejectsModelThatIsNotAChatModel(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(null);
        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeActiveModel($id, 'pic2text'));

        $this->em->expects($this->never())->method('persist');

        $response = $this->controller->savePlannerModel(
            $this->makeRequest(['readingModelId' => 12]),
            $this->makeUser(7),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame('Model is not a chat model', $this->decode($response)['error']);
    }

    public function testSaveRejectsModelOutsideTheGroupAllowList(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(null);
        $this->modelRepository->method('find')->willReturnCallback(fn (int $id): Model => $this->makeActiveModel($id));

        $groupPolicy = $this->createMock(GroupPolicyService::class);
        $groupPolicy
            ->expects($this->exactly(2))
            ->method('isModelAllowed')
            ->willReturnCallback(static fn (?int $userId, int $modelId): bool => 7 === $userId && 53 !== $modelId);
        $controller = $this->buildConfigController(
            routingModels: new RoutingModelsService(
                $this->em,
                $this->configRepository,
                $this->modelRepository,
                $this->modelConfigService,
                groupPolicyService: $groupPolicy,
            ),
        );
        $controller->setContainer(new Container());

        $this->em->expects($this->never())->method('persist');

        $response = $controller->savePlannerModel(
            $this->makeRequest(['modelId' => 12, 'checkingModelId' => 53]),
            $this->makeUser(7),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame('Model is not allowed for this account', $this->decode($response)['error']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function makeRequest(array $payload): Request
    {
        return Request::create(
            '/api/v1/config/routing/planner-model',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function makeUser(int $id): User
    {
        $user = new User();
        $reflection = new \ReflectionClass(User::class);
        $idProperty = $reflection->getProperty('id');
        $idProperty->setValue($user, $id);

        return $user;
    }

    private function makeConfig(int $ownerId, string $setting, string $value): Config
    {
        $config = new Config();
        $config->setOwnerId($ownerId);
        $config->setGroup('DEFAULTMODEL');
        $config->setSetting($setting);
        $config->setValue($value);

        return $config;
    }

    private function makeActiveModel(int $id, string $tag = 'chat'): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn($tag);

        return $model;
    }

    private function makeInactiveModel(int $id): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getActive')->willReturn(0);

        return $model;
    }
}
