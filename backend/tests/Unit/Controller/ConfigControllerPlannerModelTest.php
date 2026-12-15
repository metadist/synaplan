<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ConfigController;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Model\RoutingModelsService;
use App\Service\ModelConfigService;
use App\Tests\Unit\Controller\Support\BuildsConfigController;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;

/**
 * Coverage for the planner model route (#1143). Since §0 #20 the planner,
 * reader and checker are instance settings: the route names the models a
 * run takes, and refuses what an older client tries to save.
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

    public function testGetNamesThePlannerARunTakesAndNeverAReaderOrChecker(): void
    {
        // A personal row, a retired model and the group allow-list are the
        // resolver's business ({@see ModelConfigServiceTest}); the route asks it.
        $this->configRepository->expects($this->never())->method('findOneBy');
        $this->modelConfigService
            ->method('getConfiguredDefaultModel')
            ->willReturnCallback(static fn (string $slot, ?int $userId): ?int => 7 === $userId
                ? ['PLAN' => 30, 'READ' => 40][$slot] ?? null
                : null);
        $this->modelConfigService->method('getDefaultModel')->with('SORT', 7)->willReturn(9);

        $response = $this->controller->getPlannerModel($this->makeUser(7));
        $payload = $this->decode($response);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertTrue($payload['success']);
        $this->assertSame(30, $payload['modelId']);
        $this->assertSame(9, $payload['fallbackModelId']);
        // An old instance row for the reader is never read again (§0 #212).
        $this->assertNull($payload['readingModelId']);
        $this->assertNull($payload['checkingModelId']);
    }

    public function testGetReturnsNullWhenNothingIsConfigured(): void
    {
        $this->modelConfigService->method('getConfiguredDefaultModel')->willReturn(null);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $payload = $this->decode($this->controller->getPlannerModel($this->makeUser(7)));

        $this->assertNull($payload['modelId']);
        $this->assertNull($payload['fallbackModelId']);
    }

    public function testSaveRejectsUnauthenticatedRequest(): void
    {
        $response = $this->controller->savePlannerModel(null);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function testSaveIsRefusedAndStoresNothing(): void
    {
        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('remove');
        $this->em->expects($this->never())->method('flush');

        $response = $this->controller->savePlannerModel($this->makeUser(7));
        $body = $this->decode($response);

        $this->assertSame(Response::HTTP_GONE, $response->getStatusCode());
        $this->assertSame('instance_setting', $body['code']);
        $this->assertArrayNotHasKey('success', $body);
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
}
