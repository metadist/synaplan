<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\Approval;
use App\Entity\File;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedPrompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Entity\UserMemory;
use App\Repository\ConfigRepository;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Tool\ToolsConfig;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Uid\Ulid;

/**
 * A second signed-in account cannot read or change another account's
 * assistants, task prompts, saved tasks, saved prompts, MCP connections,
 * memories and the approvals a chat run waits for by putting their ids into
 * the path. Each row asks as the stranger
 * first, who is refused and sees none of the owner's text, then as the owner
 * on the same records, who gets the row's status. The owner's answer proves
 * the records were valid, so the refusal came from the ownership check.
 *
 * A row with a second id is also asked with the stranger's own first record
 * and the owner's second id.
 *
 * A row whose owner status is an error names in a comment why that error
 * comes after the ownership check. The database writes are rolled back after
 * each test (DAMA).
 */
final class OwnedRecordsAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    /**
     * Route name => method, path, JSON body, the owner's status, whether the
     * owner's answer shows the owner's text, the statuses that count as a
     * refusal.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: int, 4: bool, 5?: list<int>}>
     */
    private const MATRIX = [
        'api_agents_get' => ['GET', '/api/v1/agents/{agent}', null, 200, true],
        'api_agents_update' => ['PATCH', '/api/v1/agents/{agent}', '{}', 200, true],
        'api_agents_clone' => ['POST', '/api/v1/agents/{agent}/clone', null, 201, true],
        'api_agents_export' => ['GET', '/api/v1/agents/{agent}/export', null, 200, true],
        'api_agents_publish' => ['POST', '/api/v1/agents/{agent}/publish', '{}', 200, false],
        'api_agents_triggers' => ['GET', '/api/v1/agents/{agent}/triggers', null, 200, false],
        'api_agents_usage' => ['GET', '/api/v1/agents/{agent}/usage', null, 200, false],
        'api_agents_versions' => ['GET', '/api/v1/agents/{agent}/versions', null, 200, false],
        'api_agents_version' => ['GET', '/api/v1/agents/{agent}/versions/1', null, 200, true],
        // 400: a published assistant must be archived before it is deleted; the access check comes first.
        'api_agents_delete' => ['DELETE', '/api/v1/agents/{agent}', null, 400, false],
        'api_prompts_get' => ['GET', '/api/v1/prompts/{prompt}', null, 200, true],
        'api_prompts_update' => ['PUT', '/api/v1/prompts/{prompt}', '{}', 200, true],
        'api_prompts_files' => ['GET', '/api/v1/prompts/{topic}/files', null, 200, false],
        // 400: the fixture file has no text; the owner check on the file comes first.
        'api_prompts_summarize_file' => ['POST', '/api/v1/prompts/{topic}/files/{file}/summarize', null, 400, false],
        'api_prompts_delete' => ['DELETE', '/api/v1/prompts/{prompt}', null, 200, false],
        'api_saved_tasks_runs' => ['GET', '/api/v1/saved-tasks/{task}/runs', null, 200, false],
        'api_saved_tasks_update' => ['PATCH', '/api/v1/saved-tasks/{task}', '{}', 200, true],
        'api_saved_tasks_copy' => ['POST', '/api/v1/saved-tasks/{task}/copy', null, 201, true],
        'api_saved_tasks_run' => ['POST', '/api/v1/saved-tasks/{task}/run', null, 200, true],
        'api_saved_tasks_resume' => ['POST', '/api/v1/saved-tasks/{task}/resume', null, 200, true],
        // 400: the body names no approval; the run is matched to the task first.
        'api_saved_tasks_resume_run' => ['POST', '/api/v1/saved-tasks/{task}/runs/{run}/resume', '{}', 400, false],
        'api_saved_tasks_delete' => ['DELETE', '/api/v1/saved-tasks/{task}', null, 200, false],
        'api_saved_prompts_update' => ['PUT', '/api/v1/saved-prompts/{saved}', '{"name":"Renamed","command":"renamed","body":"Renamed body"}', 200, false],
        'api_saved_prompts_delete' => ['DELETE', '/api/v1/saved-prompts/{saved}', null, 200, false],
        'api_mcp_servers_update' => ['PATCH', '/api/v1/mcp-servers/{server}', '{"enabled":false}', 200, true],
        'api_mcp_servers_test' => ['POST', '/api/v1/mcp-servers/{server}/test', null, 200, false],
        // 403: OAuth connectors are off for the installation, or MCP calls are off for the account (the fixture turns
        // them off); the server is looked up first, a stranger gets 404.
        'api_mcp_servers_oauth_start' => ['POST', '/api/v1/mcp-servers/{server}/oauth/start', '{}', 403, false, [404]],
        'api_mcp_servers_oauth_disconnect' => ['POST', '/api/v1/mcp-servers/{server}/oauth/disconnect', null, 200, false],
        'api_mcp_tool_permissions_list' => ['GET', '/api/v1/mcp-servers/{server}/tools', null, 200, false],
        'api_mcp_tool_permissions_dismiss_notice' => ['POST', '/api/v1/mcp-servers/{server}/tool-permissions/notice/dismiss', null, 200, false],
        'api_mcp_servers_delete' => ['DELETE', '/api/v1/mcp-servers/{server}', null, 200, false],
        'app_usermemory_getmemory' => ['GET', '/api/v1/user/memories/{memory}', null, 200, true],
        // An unknown memory answers 400 "Memory not found" here, 404 on read.
        'app_usermemory_updatememory' => ['PUT', '/api/v1/user/memories/{memory}', '{"value":"Changed value"}', 200, false, [400, 404]],
        'app_usermemory_deletememory' => ['DELETE', '/api/v1/user/memories/{memory}', null, 200, false, [400, 404]],
        'api_approvals_show' => ['GET', '/api/v1/approvals/{approval}', null, 200, true],
        // Approving or declining another account's card would run or stop that account's action.
        'api_approvals_approve' => ['POST', '/api/v1/approvals/{approval}/approve', '{}', 200, true],
        'api_approvals_reject' => ['POST', '/api/v1/approvals/{approval}/reject', '{"reason":"Not this one"}', 200, true],
    ];

    /** Statuses that refuse a stranger unless a row names its own. */
    private const REFUSED = [403, 404];

    /**
     * Placeholders that name a record of the account, not a number inside it.
     * The topic is left out: summarize ignores it, so the stranger's topic
     * with the owner's file asks what the main row already asks.
     */
    private const RECORD_IDS = ['{agent}', '{prompt}', '{file}', '{task}', '{run}', '{saved}', '{server}', '{memory}', '{approval}'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return array_keys(self::MATRIX);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rows(): iterable
    {
        foreach (array_keys(self::MATRIX) as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('rows')]
    public function testAStrangerIsRefusedAndTheOwnerIsNot(string $route): void
    {
        $row = self::MATRIX[$route];
        self::assertNotContains($row[3], $row[5] ?? self::REFUSED, 'The owner\'s status is also a refusal, so the row proves nothing.');
        // Approvals are off by default; only the approval rows need them on.
        $approvals = str_contains($row[1], '{approval}');
        $owner = $this->account('owner', $approvals);
        $stranger = $this->account('stranger', $approvals);

        $this->send($route, $owner['ids'], $stranger['user']);
        $this->assertRefused($row[5] ?? self::REFUSED, $owner['marker']);

        $this->send($route, $owner['ids'], $owner['user']);
        $this->assertAnswered($row[3], $row[4] ? $owner['marker'] : null);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rowsWithASecondId(): iterable
    {
        foreach (self::MATRIX as $route => [, $path]) {
            if (\count(self::recordIds($path)) > 1) {
                yield $route => [$route];
            }
        }
    }

    #[DataProvider('rowsWithASecondId')]
    public function testTheStrangersOwnRecordDoesNotCarryTheOwnersSecondId(string $route): void
    {
        $row = self::MATRIX[$route];
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');
        $outer = self::recordIds($row[1])[0];

        $this->send($route, [$outer => $stranger['ids'][$outer]] + $owner['ids'], $stranger['user']);
        $this->assertRefused($row[5] ?? self::REFUSED, $owner['marker']);

        $this->send($route, $stranger['ids'], $stranger['user']);
        $this->assertAnswered($row[3], null);
    }

    /**
     * Summarize falls back to a chat attachment when the id is no file of the
     * caller. Neither account owns a file here, so both calls reach that
     * fallback: the stranger must not get past its owner check, the owner
     * gets past it and stops at the empty text.
     */
    public function testAStrangerCannotSummarizeAnotherAccountsAttachment(): void
    {
        $owner = $this->createUser('owned-records-attachment-owner');
        $stranger = $this->createUser('owned-records-attachment-stranger');
        $attachment = $this->persistEntity((new Message())
            ->setUserId((int) $owner->getId())
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setFile(1)
            ->setFilePath('probe/attachment.txt')
            ->setFileText('')
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText('Attachment')
            ->setDirection('IN')
            ->setStatus('complete'));
        $ids = ['{topic}' => 'probe', '{file}' => (string) $attachment->getId()];

        $this->send('api_prompts_summarize_file', $ids, $stranger);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'The stranger reached another account\'s attachment.');

        $this->send('api_prompts_summarize_file', $ids, $owner);
        $this->assertAnswered(400, 'No text content found in file');
    }

    /**
     * @param array<string, string> $ids
     */
    private function send(string $route, array $ids, User $as): void
    {
        [$method, $path, $body] = self::MATRIX[$route];
        $this->authenticateClient($this->client, $as);
        $uri = strtr($path, $ids);
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : strtr($body, $ids));

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$uri.' reached another route than its row.');
    }

    /**
     * @param list<int> $statuses
     */
    private function assertRefused(array $statuses, string $ownersText): void
    {
        $status = $this->client->getResponse()->getStatusCode();
        $body = $this->client->getInternalResponse()->getContent();

        self::assertContains($status, $statuses, 'The stranger was not refused: '.$status.' '.$body);
        if (400 === $status) {
            self::assertStringContainsString('not found', $body, 'A 400 counts as a refusal only when it says the record was not found.');
        }
        self::assertStringNotContainsString($ownersText, $body, 'The refusal shows the owner\'s text.');
    }

    private function assertAnswered(int $status, ?string $text): void
    {
        $body = $this->client->getInternalResponse()->getContent();

        self::assertSame($status, $this->client->getResponse()->getStatusCode(), 'The owner\'s own call failed, so the fixture proves nothing: '.$body);
        if (null !== $text) {
            self::assertStringContainsString($text, $body, 'The owner\'s answer does not show the owner\'s record.');
        }
    }

    /**
     * @return list<string>
     */
    private static function recordIds(string $path): array
    {
        preg_match_all('/\{[a-z]+\}/', $path, $matches);

        return array_values(array_intersect($matches[0], self::RECORD_IDS));
    }

    /**
     * One of each record, all showing one text no other account has. The
     * account's MCP client is off, so no row calls a connection. With
     * approvals on, the approval routes answer the stranger from their
     * ownership check, not from a switched-off feature.
     *
     * @return array{user: User, marker: string, ids: array<string, string>}
     */
    private function account(string $name, bool $approvals = false): array
    {
        $user = $this->createUser('owned-records-'.$name);
        $userId = (int) $user->getId();
        $marker = 'probe-'.$name.'-'.bin2hex(random_bytes(6));
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue($userId, 'MCP', 'CLIENT_ENABLED', '0');
        if ($approvals) {
            $config->setValue($userId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '1');
        }

        $prompt = $this->prompt($userId, 'probe-'.bin2hex(random_bytes(5)), 'Instruction '.$marker);
        $agentPrompt = $this->prompt($userId, 'probe-agent-'.bin2hex(random_bytes(5)), 'Agent instruction '.$marker);
        $definition = AgentDefinition::defaults()->toArray();
        $agent = $this->persistEntity(new Agent($userId, (int) $agentPrompt->getId(), 'probe-'.bin2hex(random_bytes(5)), 'Agent '.$marker, $definition));
        $version = $this->persistEntity(new AgentVersion((int) $agent->getId(), 1, $definition, 'Published instruction '.$marker, $userId));
        // Published but not shared: only the access check stops a stranger's
        // clone. A draft is also refused after that check, so a dropped check
        // would go unnoticed. Export answers the owner 200 only when published.
        $agent->setPublishedVersionId($version->getId())->setStatus(Agent::STATUS_PUBLISHED);
        $this->em->flush();

        $file = $this->persistEntity((new File())
            ->setUserId($userId)
            ->setFilePath('probe/'.$marker.'.txt')
            ->setFileType('txt')
            ->setFileName($marker.'.txt')
            ->setFileSize(0)
            ->setFileMime('text/plain')
            ->setFileText('')
            ->setStatus('extracted')
            ->setCreatedAt(time()));

        $task = $this->persistEntity(new SavedTask($userId, 0, 'Task '.$marker));
        $run = $this->persistEntity(new SavedTaskRun((int) $task->getId(), 'manual'));

        $saved = $this->persistEntity((new SavedPrompt())
            ->setUserId($userId)
            ->setName('Saved '.$marker)
            ->setCommand('probe'.bin2hex(random_bytes(4)))
            ->setBody('Saved body '.$marker));

        $server = $this->persistEntity((new McpServerConfig())
            ->setUserId($userId)
            ->setName('Server '.$marker)
            ->setUrl('https://mcp.invalid/'.$marker));

        $memoryId = (int) (microtime(true) * 1000) * 1000 + random_int(0, 999);
        $this->persistEntity(new UserMemory($memoryId, $userId, 'work', 'probe_key', 'Memory '.$marker, 'user_created'));

        // A card a chat run waits for. No run is stored, so a decision moves nothing further.
        $approval = new Approval($userId, ChatRunApprovals::requestedBy((string) new Ulid()), 'mcp__probe__add_note', 'write', time() + 3600);
        $approval->setPreview('Approval '.$marker);
        $this->persistEntity($approval);

        return ['user' => $user, 'marker' => $marker, 'ids' => [
            '{agent}' => (string) $agent->getId(),
            '{prompt}' => (string) $prompt->getId(),
            '{topic}' => $prompt->getTopic(),
            '{file}' => (string) $file->getId(),
            '{task}' => (string) $task->getId(),
            '{run}' => (string) $run->getId(),
            '{saved}' => (string) $saved->getId(),
            '{server}' => (string) $server->getId(),
            '{memory}' => (string) $memoryId,
            '{approval}' => (string) $approval->getId(),
        ]];
    }

    private function prompt(int $ownerId, string $topic, string $text): Prompt
    {
        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic($topic);
        $prompt->setShortDescription('Probe '.$topic);
        $prompt->setPrompt($text);

        return $this->persistEntity($prompt);
    }
}
