<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Api\ApiModelDirectory;
use App\Service\Api\OpenAiToolCallingGate;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\TestCase;

final class ApiModelDirectoryTest extends TestCase
{
    use OpenAiGatewayDoubles;

    private int $lastModelId = 0;

    public function testAChatModelCarriesItsFactsAndOtherKindsOnlyTheirOwn(): void
    {
        $directory = $this->directory([
            'chat' => [$this->model('gpt-test', 'chat', ['reasoning', 'vision', 'tool_use'], 200000)],
            'text2pic' => [$this->model('image-test', 'text2pic', ['vision', 'tool_use'], null)],
        ], $this->createStub(AssistantAliasResolver::class));

        self::assertSame([
            [
                'id' => 'gpt-test',
                'kind' => 'chat',
                'name' => 'Name of gpt-test',
                'provider' => 'OpenAI',
                'contextWindow' => 200000,
                'reasoning' => true,
                'vision' => true,
                'tools' => true,
            ],
            [
                'id' => 'image-test',
                'kind' => 'image',
                'name' => 'Name of image-test',
                'provider' => 'OpenAI',
                'contextWindow' => null,
                'reasoning' => false,
                'vision' => false,
                'tools' => false,
            ],
        ], $directory->forUser($this->user())['models']);
    }

    public function testAPublishedAssistantIsListedByItsApiAlias(): void
    {
        $user = $this->user();
        $assistants = $this->createMock(AssistantAliasResolver::class);
        $assistants->expects(self::once())
            ->method('listAssistants')
            ->with($user, [AssistantAliasResolver::EVENT_API])
            ->willReturn([['slug' => 'support-bot', 'name' => 'Support bot', 'description' => null, 'version' => 3, 'origin' => 'mine']]);

        $result = $this->directory([], $assistants)->forUser($user);

        self::assertSame([['id' => 'assistant:support-bot', 'name' => 'Support bot']], $result['assistants']);
        self::assertSame([], $result['models']);
    }

    /**
     * @param array<string, list<Model>> $byTag
     */
    private function directory(array $byTag, AssistantAliasResolver $assistants): ApiModelDirectory
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturnCallback(static fn (string $tag): array => $byTag[$tag] ?? []);

        $gate = $this->createStub(OpenAiToolCallingGate::class);
        $gate->method('allows')->willReturnCallback(static fn (Model $model): bool => $model->hasFeature('tool_use'));

        return new ApiModelDirectory($this->modelList($models, $gate), $assistants);
    }

    /**
     * @param list<string> $features
     */
    private function model(string $providerId, string $tag, array $features, ?int $contextWindow): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(++$this->lastModelId);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getName')->willReturn('Name of '.$providerId);
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getTag')->willReturn($tag);
        $model->method('getContextWindowTokens')->willReturn($contextWindow);
        $model->method('hasFeature')->willReturnCallback(static fn (string $feature): bool => in_array($feature, $features, true));

        return $model;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }
}
