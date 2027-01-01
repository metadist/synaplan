<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Service\AiFacade;
use App\Controller\OpenAICompatibleController;
use App\Entity\ApiKey;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Security\ApiKeyScope;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Api\OpenAiChatProviderOptions;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

final class OpenAICompatibleControllerAliasTest extends TestCase
{
    use OpenAiGatewayDoubles;

    public function testListModelsAppendsAssistantAlias(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $aliases = $this->createMock(AssistantAliasResolver::class);
        $aliases->expects(self::once())->method('listAliases')->with($user)->willReturn([
            [
                'id' => 'assistant:contract-review',
                'object' => 'model',
                'created' => 1700000000,
                'owned_by' => 'synaplan',
            ],
        ]);

        $models = $this->createMock(ModelRepository::class);
        $models->method('findActiveByTag')->willReturn([]);

        $controller = new OpenAICompatibleController(
            $this->chatRunner($this->createMock(AiFacade::class), $this->createMock(OpenAiGatewayToolLoop::class)),
            $this->gatewayModels($models, $this->createMock(ModelConfigService::class)),
            $this->modelList($models, $this->createMock(OpenAiToolCallingGate::class)),
            $this->turnMeter($this->createMock(RateLimitService::class)),
            $this->createMock(MessagesGatewayConfig::class),
            $this->createMock(MessageBusInterface::class),
            $this->createMock(LoggerInterface::class),
            new OpenAiChatProviderOptions($this->createMock(OpenAiToolCallingGate::class), 'test-secret'),
            $aliases,
        );

        $response = $controller->listModels(new Request(), $user);
        $data = json_decode((string) $response->getContent(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('assistant:contract-review', $data['data'][0]['id']);

        $byAKeyForModels = new Request(attributes: ['api_key' => (new ApiKey())->setScopes([ApiKeyScope::MODELS])]);
        self::assertSame([], json_decode((string) $controller->listModels($byAKeyForModels, $user)->getContent(), true)['data']);
    }
}
