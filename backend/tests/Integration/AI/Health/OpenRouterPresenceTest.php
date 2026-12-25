<?php

declare(strict_types=1);

namespace App\Tests\Integration\AI\Health;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Health\FailureClassifier;
use App\AI\Health\FailureKind;
use App\AI\Health\ImportedModelListingCheck;
use App\AI\Health\ModelAutoDisabler;
use App\AI\Health\ModelHealthAlerter;
use App\AI\Health\ModelHealthConfig;
use App\AI\Health\ModelHealthEvaluator;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Health\ModelHealthState;
use App\AI\Health\Probe\ModelListProbeRegistry;
use App\AI\Health\Probe\PlatformKeyModelListProbe;
use App\AI\Import\DiscoveryResult;
use App\AI\Import\ModelDiscovererInterface;
use App\AI\Service\OpenRouterServedModels;
use App\AI\Service\ProviderDisplayNames;
use App\Command\ModelHealthCheckCommand;
use App\Entity\Model;
use App\Entity\ModelHealth;
use App\Repository\ConfigRepository;
use App\Repository\ModelHealthRepository;
use App\Repository\ModelRepository;
use App\Service\Email\InternalEmailService;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Usage\UsageFailureLogger;
use App\Tests\Support\OpenRouterStub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:model:health-check` against a stubbed OpenRouter (#4145): a row whose
 * model OpenRouter took away goes offline for good, without a call to the
 * model and without a catalog change, and comes back by itself when
 * OpenRouter serves the model again.
 *
 * Everything but the network is real: the command, the evaluator, the probe,
 * the inventory and the two tables. The test writes inside one transaction
 * and rolls it back, so the OpenRouter rows of the catalog are judged too
 * and stay as they were.
 */
final class OpenRouterPresenceTest extends KernelTestCase
{
    private const MODEL = 'itest-labs/itest-openrouter-k1';

    private EntityManagerInterface $em;
    private ModelRepository $models;
    private ModelHealthRepository $healthRepository;
    private OpenRouterStub $openRouter;
    private ArrayAdapter $cache;
    private Model $chat;
    private Model $vision;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get('doctrine')->getManager();
        $this->models = $container->get(ModelRepository::class);
        $this->healthRepository = $container->get(ModelHealthRepository::class);
        $this->cache = new ArrayAdapter();

        $this->em->getConnection()->beginTransaction();

        $this->openRouter = new OpenRouterStub($this->modelsAlreadyInTheTable());
        $this->chat = $this->seedRow('chat');
        $this->vision = $this->seedRow('pic2text');
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->em->clear();

        parent::tearDown();
    }

    public function testARowWhoseModelOpenRouterTookAwayGoesOfflineAndComesBack(): void
    {
        $output = $this->runHealthCheck();

        foreach ([$this->chat, $this->vision] as $row) {
            $health = $this->healthOf($row);
            self::assertSame(ModelHealthState::Offline, $health->getState(), $output);
            self::assertSame(FailureKind::Permanent->value, $health->getKind());
            self::assertSame(ModelHealth::SOURCE_PROBE, $health->getSource());
            self::assertSame('OpenRouter no longer serves this model.', $health->getMessage());
        }
        self::assertContains(OpenRouterStub::endpointsUrl(self::MODEL), $this->openRouter->urls(), 'the model is asked about at its own address');
        self::assertSame(1, $this->chat->getActive(), 'the check reports; it switches nothing off unless the operator asked for that');

        // OpenRouter serves the model again. The remembered "gone" must not
        // hold the row offline for the rest of the hour.
        $this->openRouter->models[self::MODEL] = 2;

        $this->runHealthCheck();

        foreach ([$this->chat, $this->vision] as $row) {
            $health = $this->healthOf($row);
            self::assertSame(ModelHealthState::Online, $health->getState());
            self::assertNull($health->getKind());
            self::assertNull($health->getMessage());
        }
    }

    public function testAListedModelStaysOnlineAndCostsNoSecondRequest(): void
    {
        $this->openRouter->models[self::MODEL] = 2;

        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Online, $this->healthOf($this->chat)->getState());
        self::assertNotContains(OpenRouterStub::endpointsUrl(self::MODEL), $this->openRouter->urls());
    }

    /**
     * The catalog's own OpenRouter rows are served: none of them is flagged,
     * so the new check takes no working model away.
     */
    public function testNoRowOpenRouterServesIsFlagged(): void
    {
        $this->openRouter->models[self::MODEL] = 2;

        $this->runHealthCheck();

        $rows = $this->models->findBy(['service' => 'OpenRouter', 'active' => 1]);
        self::assertGreaterThanOrEqual(2, count($rows));
        foreach ($rows as $row) {
            self::assertSame(ModelHealthState::Online, $this->healthOf($row)->getState(), $row->getProviderId());
        }
    }

    /**
     * A model OpenRouter knows and that has no host at this moment is not
     * gone: the row is left as it was.
     */
    public function testAModelWithoutAHostRightNowIsNotRetired(): void
    {
        $this->openRouter->unlisted[self::MODEL] = 0;

        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertNotSame(ModelHealthState::Offline, $health->getState());
        self::assertNotSame(FailureKind::Permanent->value, $health->getKind());
    }

    /**
     * A list that cannot be read says nothing: a healthy row is not taken
     * offline by it, and a row OpenRouter took away is not cleared by it.
     */
    public function testAnUnreadableListNeitherRetiresNorClearsARow(): void
    {
        $this->openRouter->models[self::MODEL] = 2;
        $this->openRouter->listStatus = 503;

        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Unknown, $this->healthOf($this->chat)->getState());
        self::assertNull($this->healthOf($this->chat)->getKind());

        $this->openRouter->listStatus = 200;
        unset($this->openRouter->models[self::MODEL]);
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState());

        $this->openRouter->listBody = '{"data":[]}';
        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState(), 'an empty list is no recovery');
        self::assertSame(FailureKind::Permanent->value, $this->healthOf($this->chat)->getKind());
    }

    /**
     * An outage of the key check says nothing about a model. A row OpenRouter
     * took away stays retired through it, and a healthy row is only degraded
     * for the time being.
     */
    public function testAnOutageOfTheKeyCheckKeepsAConfirmedRetirement(): void
    {
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState());
        self::assertSame(FailureKind::Permanent->value, $this->healthOf($this->chat)->getKind());

        $this->openRouter->keyStatus = 503;
        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Offline, $health->getState(), 'an outage is no recovery');
        self::assertSame(FailureKind::Permanent->value, $health->getKind());

        // OpenRouter serves the model again: the first readable run clears it.
        $this->openRouter->keyStatus = 200;
        $this->openRouter->models[self::MODEL] = 2;
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Online, $this->healthOf($this->chat)->getState());
    }

    public function testAnOutageOfTheKeyCheckOnlyDegradesAHealthyRow(): void
    {
        $this->openRouter->models[self::MODEL] = 2;
        $this->openRouter->keyStatus = 503;

        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Degraded, $health->getState());
        self::assertNotSame(FailureKind::Permanent->value, $health->getKind());
    }

    /**
     * A rejected key stays a credential problem of the provider. It is not
     * mistaken for a retired model, and the list is not asked.
     */
    public function testARejectedKeyIsACredentialProblemAndNotARetirement(): void
    {
        $this->openRouter->keyStatus = 401;

        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Offline, $health->getState());
        self::assertSame(FailureKind::Credential->value, $health->getKind());
        self::assertSame([OpenRouterStub::KEY_URL], array_values(array_unique($this->openRouter->urls())));
    }

    private function runHealthCheck(): string
    {
        $container = static::getContainer();
        $config = $container->get(ModelHealthConfig::class);
        $keyCatalog = new ProviderKeyCatalog(ProviderCatalog::builtIn());
        $storedKeys = $this->createStub(ConfigRepository::class);
        $client = $this->openRouter->client();
        $keyStore = $this->openRouter->keyStore($storedKeys);

        $probe = new PlatformKeyModelListProbe(
            $client,
            $keyStore,
            $this->openRouter->inventory($storedKeys),
            new NullLogger(),
            $keyCatalog,
        );

        $evaluator = new ModelHealthEvaluator(
            $this->models,
            $this->healthRepository,
            new ModelListProbeRegistry([$probe]),
            new ModelHealthRecorder(
                $this->cache,
                $config,
                new FailureClassifier(),
                $this->models,
                $this->createStub(UsageFailureLogger::class),
                new NullLogger(),
            ),
            $config,
            new ModelHealthAlerter(
                $this->cache,
                $this->healthRepository,
                $config,
                $this->createStub(InternalEmailService::class),
                $this->createStub(DiscordNotificationService::class),
                new NullLogger(),
            ),
            new ModelAutoDisabler($config, new NullLogger()),
            $this->em,
            $this->cache,
            $container->get(ProviderDisplayNames::class),
            new NullLogger(),
        );

        $tester = new CommandTester(new ModelHealthCheckCommand($evaluator, $config, $this->importCheckThatReachesNothing()));
        $exit = $tester->execute(['--provider' => ['OpenRouter'], '--force' => true]);

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * The command re-checks imported endpoints after the providers. None is
     * part of this test, and none may be reached from it.
     */
    private function importCheckThatReachesNothing(): ImportedModelListingCheck
    {
        $discoverer = new class implements ModelDiscovererInterface {
            public function discover(string $source): DiscoveryResult
            {
                return DiscoveryResult::unreachable('not part of this test');
            }
        };

        return new ImportedModelListingCheck(
            $this->models,
            $discoverer,
            $this->healthRepository,
            new ModelAutoDisabler(static::getContainer()->get(ModelHealthConfig::class), new NullLogger()),
            $this->em,
            new NullLogger(),
            $this->createStub(ModelConfigService::class),
        );
    }

    /**
     * Every OpenRouter model the table already holds, served: the run judges
     * those rows too, and this test is not about them.
     *
     * @return array<string, int>
     */
    private function modelsAlreadyInTheTable(): array
    {
        $served = [];
        foreach ($this->models->findBy(['service' => 'OpenRouter']) as $row) {
            $served[mb_strtolower($row->getProviderId())] = 2;
        }

        return $served;
    }

    private function seedRow(string $tag): Model
    {
        $model = (new Model())
            ->setService('OpenRouter')
            ->setTag($tag)
            ->setProviderId(self::MODEL)
            ->setName('OpenRouter presence test')
            ->setSelectable(1)
            ->setActive(1)
            ->setIsDefault(0)
            ->setJson([]);
        $this->em->persist($model);
        $this->em->flush();

        return $model;
    }

    private function healthOf(Model $model): ModelHealth
    {
        $health = $this->healthRepository->findByModelId((int) $model->getId());
        self::assertInstanceOf(ModelHealth::class, $health);

        return $health;
    }
}
