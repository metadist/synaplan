<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Model;

use App\AI\Credential\ProviderKeyStore;
use App\Entity\Model;
use App\Entity\User;
use App\Model\ModelCatalog;
use App\Repository\ConfigRepository;
use App\Seed\ModelRetirementSeeder;
use App\Seed\ModelSeeder;
use App\Service\Config\LayeredConfigResolver;
use App\Service\ModelConfigService;
use App\Service\Stt\SttModelResolver;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A model binding saved before the model was retired keeps working, on the
 * successor the retirement names.
 *
 * Retirements ship as registry entries, without a data migration: BCONFIG
 * keeps the old BID, {@see ModelRetirementSeeder} stamps BRETIREDON and
 * BSUCCESSORID on the row and switches it off, and every read follows the
 * successor. The real seeders run against the test database here, so the
 * rows are the ones a deploy writes. A local test database can predate the
 * current catalog, which is why setUp seeds rather than trusting it.
 *
 * PHPUnit blanks the cloud keys, and a model whose provider has no key never
 * counts as usable. setUp stores a key for the two providers these cases use,
 * the way the admin page does; no request leaves the test.
 */
final class RetiredModelBindingTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    /** Claude Haiku 4.5, chat. Retired for Claude Haiku 5.5. */
    private const HAIKU_4_5 = 162;

    /** OpenAI whisper-1, speech to text. Retired for GPT Transcribe; old installs still have the row. */
    private const WHISPER_1 = 82;

    /** A live chat model on another provider, bound one layer below to compete with the successor. */
    private const OTHER_CHAT_KEY = 'openai:gpt-6-luna:chat';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ConfigRepository $config;
    private ModelConfigService $models;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->config = $container->get(ConfigRepository::class);
        $this->models = $container->get(ModelConfigService::class);

        $keys = $container->get(ProviderKeyStore::class);
        foreach (['anthropic', 'openai'] as $provider) {
            $keys->saveKey($provider, 'retired-binding-fixture-'.$provider);
        }
        $this->ensureWhisperOneRow($container->get(Connection::class));
        $container->get(ModelSeeder::class)->seed();
        $container->get(ModelRetirementSeeder::class)->seed();
        $this->em->clear();
        $this->forgetCachedState();
    }

    /**
     * The usable-provider snapshot lives in a cache pool that outlasts the
     * rolled-back transaction. Drop it, or the tests after this one would see
     * the fixture keys stored in setUp.
     */
    protected function tearDown(): void
    {
        $this->forgetCachedState();
        parent::tearDown();
    }

    public function testTheDeploySwitchesEveryRetiredRowToItsRegistrySuccessor(): void
    {
        $checked = 0;
        foreach (array_keys(ModelCatalog::retirements()) as $bid) {
            $row = $this->em->find(Model::class, $bid);
            if (!$row instanceof Model) {
                continue;
            }
            ++$checked;
            self::assertTrue($row->isRetired(), "BID $bid carries no retirement date");
            self::assertSame(0, $row->getActive(), "BID $bid is still active");
            self::assertSame(ModelCatalog::successorBid($bid), $row->getSuccessorId(), "BID $bid points at the wrong successor");
        }

        self::assertGreaterThan(0, $checked, 'No retired catalog row exists in the test database.');
    }

    public function testAChatBindingToARetiredModelAnswersOnItsSuccessorOnEveryReadPath(): void
    {
        $successor = $this->successorOf(self::HAIKU_4_5);
        $other = $this->liveModel(self::OTHER_CHAT_KEY);
        $user = $this->createUser('retired-binding-chat@synaplan.internal', 'PRO');
        $this->bind($user->getId(), 'CHAT', self::HAIKU_4_5);
        $this->bind(0, 'CHAT', $other);

        self::assertSame($successor, $this->models->getDefaultModel('CHAT', $user->getId()), 'chat default');
        self::assertSame($successor, $this->models->getConfiguredDefaultModel('CHAT', $user->getId()), 'stored binding (research, speech, gateway)');
        self::assertSame($successor, $this->models->resolveUsableModelId(self::HAIKU_4_5, 'CHAT', $user->getId()), 'a pinned id (widget, prompt, Again)');
    }

    public function testWithoutARecordedSuccessorTheNextBindingAnswers(): void
    {
        $other = $this->liveModel(self::OTHER_CHAT_KEY);
        $user = $this->createUser('retired-binding-no-successor@synaplan.internal', 'PRO');
        $this->bind($user->getId(), 'CHAT', self::HAIKU_4_5);
        $this->bind(0, 'CHAT', $other);

        $haiku = $this->em->find(Model::class, self::HAIKU_4_5);
        self::assertInstanceOf(Model::class, $haiku);
        $haiku->setSuccessorId(null);
        $this->em->flush();
        $this->forgetCachedState();

        self::assertSame($other, $this->models->getDefaultModel('CHAT', $user->getId()));
        self::assertSame($other, $this->models->getConfiguredDefaultModel('CHAT', $user->getId()));
    }

    public function testAnInstallBoundToWhisperOneTranscribesWithItsSuccessor(): void
    {
        $successor = $this->successorOf(self::WHISPER_1);
        $user = $this->createUser('retired-binding-speech@synaplan.internal', 'PRO');
        $this->bind(0, 'SOUND2TEXT', self::WHISPER_1);

        $resolved = static::getContainer()->get(SttModelResolver::class)->resolve(null, $user->getId());

        $expected = $this->em->find(Model::class, $successor);
        self::assertInstanceOf(Model::class, $expected);
        self::assertSame($successor, $resolved['model_id']);
        self::assertSame('openai', $resolved['provider']);
        self::assertSame($expected->getProviderId(), $resolved['providerModelId']);
    }

    public function testTheModelsPageShowsTheSuccessorAndKeepsTheStoredBinding(): void
    {
        $successor = $this->successorOf(self::HAIKU_4_5);
        $member = $this->createUser('retired-binding-member@synaplan.internal', 'PRO');
        $admin = $this->createUser('retired-binding-admin@synaplan.internal', 'ADMIN');
        $this->bind($member->getId(), 'CHAT', self::HAIKU_4_5);
        $this->bind(0, 'CHAT', self::HAIKU_4_5);

        $this->authenticateClient($this->client, $member);
        $mine = $this->getJson('/api/v1/config/models/defaults');
        self::assertSame($successor, $mine['defaults']['CHAT'] ?? null, 'a member sees the model that answers');

        $this->authenticateClient($this->client, $admin);
        $instance = $this->getJson('/api/v1/config/models/defaults?scope=instance');
        self::assertSame($successor, $instance['defaults']['CHAT'] ?? null, 'the admin sees the model that answers');
        self::assertSame(self::HAIKU_4_5, $instance['stored']['CHAT'] ?? null, 'the saved row is left as it was');
    }

    private function successorOf(int $retiredBid): int
    {
        $successor = ModelCatalog::successorBid($retiredBid);
        self::assertNotNull($successor, "BID $retiredBid records no successor");
        $row = $this->em->find(Model::class, $retiredBid);
        self::assertInstanceOf(Model::class, $row);
        self::assertSame($successor, $row->getSuccessorId(), 'the seeder did not stamp the successor');
        self::assertTrue($this->models->isConfiguredModelUsable($successor), 'the successor cannot serve in the test environment');

        return $successor;
    }

    private function liveModel(string $catalogKey): int
    {
        $bid = ModelCatalog::findBidByKey($catalogKey);
        self::assertNotNull($bid, "$catalogKey is not in the catalog");
        self::assertTrue($this->models->isConfiguredModelUsable($bid), "$catalogKey cannot serve in the test environment");

        return $bid;
    }

    private function bind(int $ownerId, string $capability, int $modelId): void
    {
        $this->config->setValue($ownerId, 'DEFAULTMODEL', $capability, (string) $modelId);
        $this->forgetCachedState();
    }

    /**
     * Old installs still hold the whisper-1 row the catalog dropped; a fresh
     * test database does not. Put it back as it was before the retirement.
     * An upsert, because a local database may hold usage rows that point at it.
     */
    private function ensureWhisperOneRow(Connection $db): void
    {
        $statement = $db->prepare(<<<'SQL'
            INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BPROVID, BPRICEIN, BINUNIT,
                BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BACTIVE, BJSON, BRETIREDON, BSUCCESSORID)
            VALUES (:bid, 'OpenAI', 'whisper-1', 'sound2text', 1, 'whisper-1', 0.006, 'permin',
                0, '-', 9, 1, 1, '{"params":{"model":"whisper-1"}}', NULL, NULL)
            ON DUPLICATE KEY UPDATE BSERVICE = VALUES(BSERVICE), BTAG = VALUES(BTAG), BPROVID = VALUES(BPROVID),
                BACTIVE = 1, BRETIREDON = NULL, BSUCCESSORID = NULL
            SQL);
        $statement->bindValue('bid', self::WHISPER_1);
        $statement->executeStatement();
    }

    private function forgetCachedState(): void
    {
        static::getContainer()->get(LayeredConfigResolver::class)->reset();
        $this->models->invalidateUsableProviders();
        $this->models->invalidateModelHealth();
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(string $uri): array
    {
        $this->client->request('GET', $uri);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function createUser(string $email, string $level): User
    {
        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('retired-binding-'.uniqid())
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
