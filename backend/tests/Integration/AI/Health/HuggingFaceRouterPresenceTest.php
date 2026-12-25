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
use App\AI\Service\HuggingFaceRouterPins;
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
use App\Tests\Support\HuggingFaceRouterStub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:model:health-check` against a stubbed HuggingFace router: a row whose
 * partner the router no longer serves goes offline for good, without a call
 * to the model and without a catalog change, and comes back by itself when
 * the router serves the pin again.
 *
 * Everything but the network is real: the command, the evaluator, the probe,
 * the inventory and the two tables. The test writes inside one transaction
 * and rolls it back, so the HuggingFace rows of the catalog are judged too
 * and stay as they were.
 */
final class HuggingFaceRouterPresenceTest extends KernelTestCase
{
    private const MODEL = 'itest-labs/Itest-Router-K1';
    private const PARTNER = 'itest-partner';
    private const PIN = self::MODEL.':'.self::PARTNER;

    private EntityManagerInterface $em;
    private ModelRepository $models;
    private ModelHealthRepository $healthRepository;
    private HuggingFaceRouterStub $router;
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

        $this->router = new HuggingFaceRouterStub($this->pinsAlreadyInTheTable());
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

    public function testARowWhosePartnerTheRouterDroppedGoesOfflineAndComesBack(): void
    {
        // The router still routes the model, through another partner.
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner('itest-other')];

        $output = $this->runHealthCheck();

        foreach ([$this->chat, $this->vision] as $row) {
            $health = $this->healthOf($row);
            self::assertSame(ModelHealthState::Offline, $health->getState(), $output);
            self::assertSame(FailureKind::Permanent->value, $health->getKind());
            self::assertSame(ModelHealth::SOURCE_PROBE, $health->getSource());
            self::assertSame('HuggingFace no longer serves this model.', $health->getMessage());
        }
        self::assertContains(
            HuggingFaceRouterPins::MODELS_URL.'/'.self::MODEL,
            $this->router->urls(),
            'the router is asked about the model in the case the row stores',
        );
        self::assertSame(1, $this->chat->getActive(), 'the check reports; it switches nothing off unless the operator asked for that');

        // The partner serves the model again. The remembered "gone" must not
        // hold the row offline for the rest of the hour.
        $this->router->models[self::MODEL][] = HuggingFaceRouterStub::partner(self::PARTNER);

        $this->runHealthCheck();

        foreach ([$this->chat, $this->vision] as $row) {
            $health = $this->healthOf($row);
            self::assertSame(ModelHealthState::Online, $health->getState());
            self::assertNull($health->getKind());
            self::assertNull($health->getMessage());
        }
    }

    public function testAModelTheRouterNoLongerKnowsGoesOffline(): void
    {
        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState());
        self::assertSame(FailureKind::Permanent->value, $this->healthOf($this->chat)->getKind());
    }

    /**
     * A live partner without a price is left out of the model library. The
     * pin still answers, so the row stays online.
     */
    public function testALivePartnerWithoutAPriceKeepsTheRowOnline(): void
    {
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner(self::PARTNER, priced: false)];

        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Online, $this->healthOf($this->chat)->getState());
        self::assertNotContains(HuggingFaceRouterPins::MODELS_URL.'/'.self::MODEL, $this->router->urls(), 'a listed pin costs no second request');
    }

    /**
     * A list that cannot be read says nothing: a healthy row is not taken
     * offline by it, and a row the router dropped is not cleared by it.
     */
    public function testAnUnreadableListNeitherRetiresNorClearsARow(): void
    {
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner(self::PARTNER)];
        $this->router->listStatus = 503;

        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Unknown, $this->healthOf($this->chat)->getState());
        self::assertNull($this->healthOf($this->chat)->getKind());

        $this->router->listStatus = 200;
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner('itest-other')];
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState());

        $this->router->listStatus = 200;
        $this->router->listBody = '{"object":"list","data":[]}';
        $this->runHealthCheck();

        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState(), 'an empty list is no recovery');
        self::assertSame(FailureKind::Permanent->value, $this->healthOf($this->chat)->getKind());
    }

    /**
     * An outage of the key check says nothing about a model. A row the router
     * dropped stays retired through it, so routing keeps avoiding the pin, and
     * a healthy row is only degraded for the time being.
     */
    public function testAnOutageOfTheKeyCheckKeepsAConfirmedRetirement(): void
    {
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner('itest-other')];
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Offline, $this->healthOf($this->chat)->getState());
        self::assertSame(FailureKind::Permanent->value, $this->healthOf($this->chat)->getKind());

        $this->router->whoamiStatus = 503;
        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Offline, $health->getState(), 'an outage is no recovery');
        self::assertSame(FailureKind::Permanent->value, $health->getKind());

        // The router serves the pin again: the first readable run clears it.
        $this->router->whoamiStatus = 200;
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner(self::PARTNER)];
        $this->runHealthCheck();
        self::assertSame(ModelHealthState::Online, $this->healthOf($this->chat)->getState());
    }

    public function testAnOutageOfTheKeyCheckOnlyDegradesAHealthyRow(): void
    {
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner(self::PARTNER)];
        $this->router->whoamiStatus = 503;

        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Degraded, $health->getState());
        self::assertNotSame(FailureKind::Permanent->value, $health->getKind());
    }

    /**
     * A rejected token stays a credential problem of the provider. It is not
     * mistaken for a retired model, and the router is not asked.
     */
    public function testARejectedTokenIsACredentialProblemAndNotARetirement(): void
    {
        $this->router->models[self::MODEL] = [HuggingFaceRouterStub::partner('itest-other')];
        $this->router->whoamiStatus = 401;

        $this->runHealthCheck();

        $health = $this->healthOf($this->chat);
        self::assertSame(ModelHealthState::Offline, $health->getState());
        self::assertSame(FailureKind::Credential->value, $health->getKind());
        self::assertSame([HuggingFaceRouterStub::WHOAMI_URL], array_values(array_unique($this->router->urls())));
    }

    private function runHealthCheck(): string
    {
        $container = static::getContainer();
        $config = $container->get(ModelHealthConfig::class);
        $keyCatalog = new ProviderKeyCatalog(ProviderCatalog::builtIn());
        $storedKeys = $this->createStub(ConfigRepository::class);
        $client = $this->router->client();
        $keyStore = $this->router->keyStore($storedKeys);

        $probe = new PlatformKeyModelListProbe(
            $client,
            $keyStore,
            $this->router->inventory($storedKeys),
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
        $exit = $tester->execute(['--provider' => ['HuggingFace'], '--force' => true]);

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
     * Every HuggingFace pin the table already holds, served live: the run
     * judges those rows too, and this test is not about them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function pinsAlreadyInTheTable(): array
    {
        $served = [];
        foreach ($this->models->findBy(['service' => 'HuggingFace']) as $row) {
            $id = $row->getProviderId();
            $colon = strrpos($id, ':');
            if (false === $colon) {
                continue;
            }
            $served[substr($id, 0, $colon)][] = HuggingFaceRouterStub::partner(substr($id, $colon + 1));
        }

        return $served;
    }

    private function seedRow(string $tag): Model
    {
        $model = (new Model())
            ->setService('HuggingFace')
            ->setTag($tag)
            ->setProviderId(self::PIN)
            ->setName('Router presence test')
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
