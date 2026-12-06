<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Prompt;
use App\Entity\User;
use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use App\Seed\ModelRetirementSeeder;
use App\Seed\ModelSeeder;
use App\Seed\RetiredPromptModelSeeder;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A prompt pinned to a model that was later retired can still be saved, and
 * every such pin moves to the successor on deploy.
 *
 * The case that broke: an admin turning on MCP tools for a system prompt
 * pinned to Gemini 2.5 Pro (BID 61). The page sends the whole metadata map,
 * the stale pin came back with it, and the save failed with "model 61 is
 * not available". setUp runs the real model seeders so BID 61 is retired
 * with its successor recorded, as a deploy leaves it.
 */
final class PromptRetiredModelPinTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    /** Gemini 2.5 Pro, chat. Retired for Gemini 3.8 Flash. */
    private const GEMINI_2_5_PRO = 61;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private int $successorId;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $container->get(ModelSeeder::class)->seed();
        $container->get(ModelRetirementSeeder::class)->seed();
        $this->em->clear();

        $successorId = ModelCatalog::successorBid(self::GEMINI_2_5_PRO);
        self::assertNotNull($successorId, 'BID 61 must record a successor');
        $this->successorId = $successorId;
    }

    public function testAnAdminCanTurnOnMcpForASystemPromptPinnedToARetiredModel(): void
    {
        $prompt = $this->promptPinnedTo(0, self::GEMINI_2_5_PRO);
        $this->authenticateClient($this->client, $this->user('ADMIN'));

        $this->client->request('PUT', '/api/v1/prompts/'.$prompt->getId(), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'metadata' => ['aiModel' => self::GEMINI_2_5_PRO, 'tool_mcp' => true],
        ], JSON_THROW_ON_ERROR));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame((string) $this->successorId, $this->storedMeta($prompt, 'aiModel'));
        self::assertSame('1', $this->storedMeta($prompt, 'tool_mcp'));
    }

    public function testTheSeederMovesEveryPinOffTheRetiredModel(): void
    {
        $system = $this->promptPinnedTo(0, self::GEMINI_2_5_PRO);
        $personal = $this->promptPinnedTo($this->user('NEW')->getId() ?? 0, self::GEMINI_2_5_PRO);
        $seeder = static::getContainer()->get(RetiredPromptModelSeeder::class);

        $first = $seeder->seed();

        self::assertGreaterThanOrEqual(2, $first->updated);
        self::assertSame((string) $this->successorId, $this->storedMeta($system, 'aiModel'));
        self::assertSame((string) $this->successorId, $this->storedMeta($personal, 'aiModel'));
        self::assertSame(0, $seeder->seed()->updated, 'A re-run finds nothing to repoint');
    }

    /**
     * An operator can switch a retired row back on. It is still retired, so
     * the walk passes over it to the next live model.
     */
    public function testARetiredSuccessorSwitchedBackOnIsSkipped(): void
    {
        $liveId = ModelCatalog::findBidByKey('openai:gpt-6-luna:chat');
        self::assertNotNull($liveId);
        $this->connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = 1, BRETIREDON = ?, BSUCCESSORID = ? WHERE BID = ?',
            ['2026-12-01', $liveId, $this->successorId],
        );

        $resolved = static::getContainer()->get(ModelRepository::class)->findLiveSuccessorId(self::GEMINI_2_5_PRO);

        self::assertSame($liveId, $resolved);
    }

    private function promptPinnedTo(int $ownerId, int $modelId): Prompt
    {
        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic('retired_pin_'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription('Pinned to a retired model');
        $prompt->setPrompt('Answer briefly.');
        $this->em->persist($prompt);
        $this->em->flush();

        $this->connection->insert('BPROMPTMETA', [
            'BPROMPTID' => $prompt->getId(),
            'BMETAKEY' => 'aiModel',
            'BMETAVALUE' => (string) $modelId,
            'BCREATED' => time(),
        ]);

        return $prompt;
    }

    private function storedMeta(Prompt $prompt, string $key): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT BMETAVALUE FROM BPROMPTMETA WHERE BPROMPTID = ? AND BMETAKEY = ?',
            [$prompt->getId(), $key],
        );

        return false === $value ? null : (string) $value;
    }

    private function user(string $level): User
    {
        $user = (new User())
            ->setMail('retired-pin-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('retired-pin-'.uniqid())
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
