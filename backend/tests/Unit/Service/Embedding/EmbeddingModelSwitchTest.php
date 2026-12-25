<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Embedding;

use App\AI\Interface\EmbeddingProviderInterface;
use App\AI\Service\ProviderRegistry;
use App\Entity\Model;
use App\Entity\RevectorizeRun;
use App\Entity\User;
use App\Message\ReVectorizeMessage;
use App\Repository\ModelRepository;
use App\Repository\RevectorizeRunRepository;
use App\Service\Embedding\EmbeddingCostEstimator;
use App\Service\Embedding\EmbeddingModelChangeGuard;
use App\Service\Embedding\EmbeddingModelSwitch;
use App\Service\Embedding\Exception\CooldownActiveException;
use App\Service\Embedding\Exception\EmbeddingSwitchRefusedException;
use App\Service\Embedding\Exception\PremiumRequiredException;
use App\Service\Embedding\VectorizeBindingService;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The switch of the embedding model, moved out of its controller (#4146):
 * every refusal keeps its status and body, and nothing is changed before
 * the last check has passed.
 */
final class EmbeddingModelSwitchTest extends TestCase
{
    private const TO = 42;

    /** @var list<string> what the switch did, in order */
    private array $done = [];

    private ?Model $model;
    private ?string $provider = 'cloudflare';
    private bool $providerAvailable = true;
    private bool $providerRegistered = true;
    private ?RevectorizeRun $active = null;
    private ?\Throwable $guardRefuses = null;
    private string $severity = 'normal';

    protected function setUp(): void
    {
        $this->model = new Model();
    }

    public function testASwitchStoresTheModelThenQueuesTheRun(): void
    {
        $started = $this->switch()->start($this->user(), self::TO, RevectorizeRun::SCOPE_DOCUMENTS, false);

        self::assertSame(['bound:42', 'saved', 'dispatched'], $this->done, 'the model is stored before the worker can start');
        $run = $started['run'];
        self::assertSame(7, $run->getUserId());
        self::assertSame(RevectorizeRun::SCOPE_DOCUMENTS, $run->getScope());
        self::assertSame(11, $run->getModelFromId());
        self::assertSame(self::TO, $run->getModelToId());
        self::assertSame(RevectorizeRun::STATUS_QUEUED, $run->getStatus());
        self::assertSame(120, $run->getChunksTotal());
        self::assertSame('normal', $run->getSeverity());
        self::assertSame($this->estimate(), $started['estimate']);
    }

    public function testACriticalSwitchStartsOnceItIsConfirmed(): void
    {
        $this->severity = 'critical';

        $refused = $this->refusal(confirmCritical: false);
        self::assertSame(409, $refused->status);
        self::assertSame('confirmation_required', $refused->body['error']);
        self::assertSame($this->estimate(), $refused->body['estimate']);
        self::assertSame([], $this->done);

        $this->switch()->start($this->user(), self::TO, RevectorizeRun::SCOPE_ALL, true);
        self::assertSame(['bound:42', 'saved', 'dispatched'], $this->done);
    }

    public function testAModelThatDoesNotExistIsNotFound(): void
    {
        $this->model = null;

        $refused = $this->refusal();

        self::assertSame(404, $refused->status);
        self::assertSame(['error' => 'Model not found'], $refused->body);
        self::assertSame([], $this->done);
    }

    public function testAProviderWithoutAKeyRefusesTheSwitchBeforeAnythingChanges(): void
    {
        $this->providerAvailable = false;

        $refused = $this->refusal();

        self::assertSame(400, $refused->status);
        self::assertSame('provider_not_configured', $refused->body['error']);
        self::assertSame('cloudflare', $refused->body['provider']);
        self::assertStringContainsString('"cloudflare" is not configured', $refused->body['message']);
        self::assertSame([], $this->done);
    }

    public function testAProviderThatIsNotRegisteredOrNotNamedDoesNotRefuse(): void
    {
        $this->providerRegistered = false;
        $this->switch()->start($this->user(), self::TO, RevectorizeRun::SCOPE_DOCUMENTS, false);
        self::assertSame(['bound:42', 'saved', 'dispatched'], $this->done);

        $this->done = [];
        $this->provider = null;
        $this->providerRegistered = true;
        $this->providerAvailable = false;
        $this->switch()->start($this->user(), self::TO, RevectorizeRun::SCOPE_DOCUMENTS, false);
        self::assertSame(['bound:42', 'saved', 'dispatched'], $this->done);
    }

    public function testARunInProgressRefusesTheSwitchAndIsHandedOut(): void
    {
        $this->active = new RevectorizeRun();

        $refused = $this->refusal();

        self::assertSame(409, $refused->status);
        self::assertSame('run_in_progress', $refused->body['error']);
        self::assertArrayNotHasKey('activeRun', $refused->body, 'the controller writes the run into the answer');
        self::assertSame($this->active, $refused->activeRun);
        self::assertSame([], $this->done);
    }

    public function testAnAccountThatMayNotChangeIsRefusedWithTheReason(): void
    {
        $this->guardRefuses = new PremiumRequiredException('NEW');
        $refused = $this->refusal();
        self::assertSame(403, $refused->status);
        self::assertSame('requires_premium', $refused->body['error']);
        self::assertSame('NEW', $refused->body['currentLevel']);
        self::assertNull($refused->activeRun);

        $this->guardRefuses = new CooldownActiveException(1_800_000_000, 90);
        $refused = $this->refusal();
        self::assertSame(429, $refused->status);
        self::assertSame('cooldown_active', $refused->body['error']);
        self::assertSame(1_800_000_000, $refused->body['cooldownEndsAt']);
        self::assertSame(90, $refused->body['secondsRemaining']);
        self::assertSame([], $this->done);
    }

    private function refusal(bool $confirmCritical = false): EmbeddingSwitchRefusedException
    {
        try {
            $this->switch()->start($this->user(), self::TO, RevectorizeRun::SCOPE_ALL, $confirmCritical);
        } catch (EmbeddingSwitchRefusedException $refused) {
            return $refused;
        }

        self::fail('the switch was not refused');
    }

    /** @return array<string, mixed> */
    private function estimate(): array
    {
        return [
            'severity' => $this->severity,
            'fromModelId' => 11,
            'totals' => ['chunks' => 120, 'tokensEstimated' => 9_000, 'costEstimatedUsd' => 0.0123],
        ];
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    private function switch(): EmbeddingModelSwitch
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturnCallback(fn (): ?Model => $this->model);

        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getProviderForModel')->willReturnCallback(fn (): ?string => $this->provider);

        $embedding = $this->createStub(EmbeddingProviderInterface::class);
        $embedding->method('isAvailable')->willReturnCallback(fn (): bool => $this->providerAvailable);
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getEmbeddingProvider')->willReturnCallback(fn (): EmbeddingProviderInterface => $this->providerRegistered ? $embedding : throw new \RuntimeException('not registered'));

        $runs = $this->createStub(RevectorizeRunRepository::class);
        $runs->method('findActive')->willReturnCallback(fn (): ?RevectorizeRun => $this->active);
        $runs->method('save')->willReturnCallback(function (): void {
            $this->done[] = 'saved';
        });

        $guard = $this->createStub(EmbeddingModelChangeGuard::class);
        $guard->method('assertCanChange')->willReturnCallback(function (): void {
            if (null !== $this->guardRefuses) {
                throw $this->guardRefuses;
            }
        });

        $estimator = $this->createStub(EmbeddingCostEstimator::class);
        $estimator->method('estimateChange')->willReturnCallback(fn (): array => $this->estimate());

        $binding = $this->createStub(VectorizeBindingService::class);
        $binding->method('setVectorizeModel')->willReturnCallback(function (int $id): void {
            $this->done[] = 'bound:'.$id;
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            self::assertInstanceOf(ReVectorizeMessage::class, $message);
            $this->done[] = 'dispatched';

            return new Envelope($message);
        });

        return new EmbeddingModelSwitch($models, $modelConfig, $registry, $runs, $guard, $estimator, $binding, $bus, new NullLogger());
    }
}
