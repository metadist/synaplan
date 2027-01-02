<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\ModelConfigService;
use App\Service\Office\Assistant\EditorAssistantModels;
use PHPUnit\Framework\TestCase;

final class EditorAssistantModelsTest extends TestCase
{
    private ?string $mine = 'mine';
    private string $ofInstallation = 'installation';
    /** @var list<string> */
    private array $takeTools = ['mine', 'installation', 'best', 'second'];
    /** @var list<string> */
    private array $refused = [];
    /** @var list<string> */
    private array $notSetUp = [];
    /** @var array<string, string> id => the provider of the row the gateway picks for it */
    private array $pickedFrom = [];

    public function testThePersonsOwnDefaultAnswers(): void
    {
        self::assertSame('mine', $this->models()->chat(4));
    }

    /** The editor sends its tools with every question, so such a model would refuse each of them. */
    public function testADefaultWithoutToolsIsPassedOver(): void
    {
        $this->takeTools = ['installation', 'best', 'second'];
        self::assertSame('installation', $this->models()->chat(4));

        $this->takeTools = ['best', 'second'];
        self::assertSame('best', $this->models()->chat(4));
    }

    public function testAModelThePersonMayNotUseIsPassedOver(): void
    {
        $this->mine = null;
        $this->refused = ['installation', 'mine'];
        $this->notSetUp = ['best'];

        self::assertSame('second', $this->models()->chat(4));
    }

    public function testADefaultWhoseProviderDoesNotAnswerIsPassedOver(): void
    {
        $this->notSetUp = ['mine'];
        self::assertSame('installation', $this->models()->chat(4));

        $this->notSetUp = ['mine', 'installation', 'best'];
        self::assertSame('second', $this->models()->chat(4));
    }

    /** Two rows share an id: the list shows the one that works, the gateway picks the other. */
    public function testTheModelTheGatewayPicksIsTheOneThatHasToAnswer(): void
    {
        $this->takeTools = ['best', 'second'];
        $this->pickedFrom = ['best' => 'Down'];

        self::assertSame('second', $this->models()->chat(4));
    }

    public function testWithoutAModelThatTakesToolsThereIsNone(): void
    {
        $this->takeTools = [];

        self::assertNull($this->models()->chat(4));
    }

    public function testThePictureModelIsTheDefaultOrNone(): void
    {
        self::assertSame('painter', $this->models(picture: 'painter')->image(4));
        self::assertNull($this->models()->image(4));
    }

    /** The default stands also when its provider is gone, and every picture would fail. */
    public function testAPictureModelWhoseProviderDoesNotAnswerIsLeftOut(): void
    {
        $this->notSetUp = ['painter'];

        self::assertNull($this->models(picture: 'painter')->image(4));
    }

    private function models(?string $picture = null): EditorAssistantModels
    {
        $gateway = $this->createStub(OpenAiGatewayModels::class);
        $gateway->method('ofChat')->willReturnCallback(fn (?string $id): Model => \in_array($id, $this->refused, true) ? throw OpenAiGatewayException::modelNotFound($id, 'chat') : self::model((string) $id, $this->pickedFrom[(string) $id] ?? 'Test'));
        $gateway->method('resolve')->willReturnCallback(static fn (): Model => null === $picture ? throw OpenAiGatewayException::modelNotFound(null, 'text2pic') : self::model($picture));
        $list = $this->createStub(OpenAiModelList::class);
        $list->method('passesTools')->willReturnCallback(fn (Model $model): bool => \in_array($model->getProviderId(), $this->takeTools, true));
        $list->method('modelsForUser')->willReturn(array_map(static fn (string $id): array => ['id' => $id, 'model' => self::model($id)], ['mine', 'best', 'second']));
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturnCallback(fn (string $capability, ?int $userId = null): ?int => null === $userId ? 2 : (null === $this->mine ? null : 1));
        $rows = $this->createStub(ModelRepository::class);
        $rows->method('find')->willReturnCallback(fn (int $id): Model => self::model((string) (1 === $id ? $this->mine : $this->ofInstallation)));
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('modelAvailability')->willReturnCallback(fn (string $service, string $id): array => ['available' => 'Down' !== $service && !\in_array($id, $this->notSetUp, true), 'reason' => null]);

        return new EditorAssistantModels($gateway, $list, $config, $rows, $readiness);
    }

    private static function model(string $id, string $service = 'Test'): Model
    {
        return (new Model())->setProviderId($id)->setName($id)->setService($service)->setTag('chat');
    }
}
