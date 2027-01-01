<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Service\Admin\SystemConfig\DatabaseRow;
use App\Service\Admin\SystemConfig\SystemConfigSchema;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunToolbox;
use App\Service\Iam\Policy\PolicyAllowList;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A switch an administrator flips under System configuration, or a group
 * policy sets for one group, reaches every member on their very next request.
 *
 * Each case saves the switch through the admin API, then asks as a member (or
 * a visitor) in the same process, the way a long-running worker serves them:
 * the feature refuses and the runtime config the web app reads says so.
 * Switching back restores both. The switches come from the schema, so a new
 * boolean setting fails here until it has a probe or a reason it has none.
 *
 * A group policy beats the instance switch for the group's members in both
 * directions. The policy keys come from PolicyAllowList and reuse the probe
 * of the admin switch stored in the same row, so a new key fails here until
 * it has one or a reason it has none.
 */
final class AdminSwitchReachesMembersTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const PASSWORD = 'Switch-Probe-Pass-123!';

    /**
     * field key => what a member sees.
     *
     * `request`: [method, path, JSON body]; `{chat}` is a chat of the member,
     * `{uuid}` a random id, `{email}` the member's address. Without a request
     * the runtime config is the whole member-facing effect.
     * `refuse`: the stored value that takes the feature away ('false' unless
     * the switch is inverted). `off` / `on`: [status, subset of the JSON body;
     * a nested `[]` means an empty list, a top-level `[]` skips the body].
     * `runtime`: dotted path in GET /api/v1/config/runtime that carries the
     * stored value. `loop`: the tool a web chat turn of the member offers the
     * model only while the switch allows it. `needs`: switches that must be
     * on for the probe to matter.
     *
     * @var array<string, array{request?: array{string, string, array<string, string>}, caller?: 'visitor', refuse?: string, off?: array{int, array<string, mixed>}, on?: array{int, array<string, mixed>}, runtime?: string, loop?: string, needs?: array<string, string>}>
     */
    private const PROBES = [
        'SAVEDTASKS_ENABLED' => ['request' => ['GET', '/api/v1/saved-tasks', []], 'off' => [404, []], 'on' => [200, ['tasks' => []]], 'runtime' => 'features.savedTasks'],
        'FEATURE_AGENTS_ENABLED' => ['request' => ['GET', '/api/v1/agents', []], 'off' => [404, []], 'on' => [200, ['success' => true]], 'runtime' => 'features.agentsEnabled'],
        'FEATURE_BUNDLE_ENABLED' => ['request' => ['GET', '/api/v1/bundle/sections', []], 'off' => [404, []], 'on' => [200, ['success' => true]], 'runtime' => 'features.bundleEnabled'],
        'FEATURE_IAM_GROUPS_ENABLED' => ['request' => ['GET', '/api/v1/groups/mine', []], 'off' => [404, []], 'on' => [200, ['groups' => []]], 'runtime' => 'features.iamGroups'],
        'FEATURE_IAM_SHARING_ENABLED' => ['request' => ['GET', '/api/v1/me/shared?kind=conversation', []], 'off' => [404, []], 'on' => [200, ['items' => []]], 'runtime' => 'features.iamSharing', 'needs' => ['FEATURE_IAM_GROUPS_ENABLED' => 'true']],
        'FEATURE_IAM_USER_SEARCH_ENABLED' => ['request' => ['GET', '/api/v1/iam/subjects?q=ab', []], 'off' => [200, ['personScope' => 'shared-group']], 'on' => [200, ['personScope' => 'everyone']], 'needs' => ['FEATURE_IAM_GROUPS_ENABLED' => 'true', 'FEATURE_IAM_SHARING_ENABLED' => 'true']],
        'FEATURE_MULTITASK_URL_FETCH_ENABLED' => ['request' => ['GET', '/api/v1/url-watches', []], 'off' => [404, []], 'on' => [200, ['watches' => []]], 'loop' => 'web_fetch'],
        'FEATURE_TOOLS_REGISTRY_ENABLED' => ['request' => ['GET', '/api/v1/tools', []], 'off' => [404, ['success' => false]], 'on' => [200, ['success' => true]], 'runtime' => 'features.toolsRegistryEnabled', 'loop' => 'web_fetch'],
        'FEATURE_TOOLS_APPROVALS_ENABLED' => ['request' => ['GET', '/api/v1/approvals', []], 'off' => [404, ['success' => false]], 'on' => [200, ['approvals' => []]], 'runtime' => 'features.toolsApprovalsEnabled'],
        'FEATURE_TOOLS_CUSTOM_HTTP_ENABLED' => ['request' => ['GET', '/api/v1/tools/custom', []], 'off' => [404, ['success' => false]], 'on' => [200, ['tools' => []]], 'runtime' => 'features.toolsCustomHttpEnabled'],
        'FEATURE_TOOLS_HUB_ENABLED' => ['request' => ['GET', '/api/v1/hub/tools', []], 'off' => [404, ['success' => false]], 'on' => [200, ['tools' => []]], 'runtime' => 'features.toolsHubEnabled'],
        'FEATURE_DESKTOP_AGENT_ENABLED' => ['request' => ['GET', '/api/v1/desktop/devices', []], 'off' => [404, []], 'on' => [200, ['devices' => []]], 'runtime' => 'features.desktopAgentEnabled'],
        'FEATURE_PLATFORM_LINKS_ENABLED' => ['request' => ['GET', '/api/v1/me/platform-links', []], 'off' => [404, []], 'on' => [200, ['links' => []]], 'runtime' => 'features.platformLinksEnabled'],
        'FEATURE_WORKFLOWS_BUILDER_ENABLED' => ['request' => ['PATCH', '/api/v1/saved-tasks/{task}', ['triggerType' => 'webhook']], 'off' => [400, ['error' => 'Letting another system start this is turned off']], 'on' => [200, ['task' => ['triggerType' => 'webhook']]], 'runtime' => 'features.workflowsBuilderEnabled'],
        'FEATURE_DOCUMENT_TOOLS_ENABLED' => ['runtime' => 'features.documentToolsEnabled', 'loop' => 'edit_document'],
        'CHAT_EXPORT_ENABLED' => ['request' => ['GET', '/api/v1/chats/{chat}/export?format=json', []], 'off' => [403, []], 'on' => [200, []], 'runtime' => 'chatActions.export'],
        'CHAT_SHARE_ENABLED' => ['request' => ['POST', '/api/v1/chats/{chat}/share', ['enable' => 'true']], 'off' => [403, []], 'on' => [200, ['success' => true]], 'runtime' => 'chatActions.share'],
        'MCP_CLIENT_ENABLED' => ['request' => ['GET', '/api/v1/apps/notion', []], 'off' => [404, []], 'on' => [200, ['status' => 'not_connected']], 'needs' => ['MCP_OAUTH_CONNECTORS_ENABLED' => 'true']],
        'MCP_OAUTH_CONNECTORS_ENABLED' => ['request' => ['GET', '/api/v1/apps/notion', []], 'off' => [404, []], 'on' => [200, ['status' => 'not_connected']], 'needs' => ['MCP_CLIENT_ENABLED' => 'true']],
        'M365_ENABLED' => ['request' => ['GET', '/api/v1/connections/m365/status', []], 'off' => [200, ['available' => false]], 'on' => [200, ['available' => true]], 'needs' => ['M365_CLIENT_ID' => 'switch-probe-client', 'M365_CLIENT_SECRET' => 'switch-probe-secret']],
        'DROPBOX_ENABLED' => ['request' => ['GET', '/api/v1/connections/dropbox/status', []], 'off' => [200, ['available' => false]], 'on' => [200, ['available' => true]], 'needs' => ['DROPBOX_APP_KEY' => 'switch-probe-key', 'DROPBOX_APP_SECRET' => 'switch-probe-secret']],
        'REGISTRATION_ENABLED' => ['caller' => 'visitor', 'request' => ['POST', '/api/v1/auth/register', ['email' => '{email}', 'password' => self::PASSWORD]], 'off' => [403, ['code' => 'SIGNUP_CLOSED']], 'on' => [200, ['success' => true]], 'runtime' => 'auth.registrationEnabled'],
        'SIGNUP_PAUSED' => ['caller' => 'visitor', 'refuse' => 'true', 'request' => ['POST', '/api/v1/auth/register', ['email' => '{email}', 'password' => self::PASSWORD]], 'off' => [503, ['code' => 'SIGNUP_PAUSED']], 'on' => [200, ['success' => true]], 'runtime' => 'auth.signupPaused'],
        'GUEST_CHAT_ENABLED' => ['caller' => 'visitor', 'request' => ['GET', '/api/v1/guest/session/{uuid}', []], 'off' => [403, ['code' => 'GUEST_CHAT_DISABLED']], 'on' => [404, []], 'runtime' => 'auth.guestChatEnabled'],
        'CHAT_WELCOME_SHOW_STORE_CARDS' => ['runtime' => 'chatWelcome.showStoreCards'],
        'CHAT_WELCOME_SHOW_WIDGET_PROMO' => ['runtime' => 'chatWelcome.showWidgetPromo'],
        'BRAND_SHOW_POWERED_BY' => ['runtime' => 'branding.showPoweredBy'],
        'USAGE_TAXIMETER_ENABLED' => ['runtime' => 'usageTaximeter.enabled'],
        'PROGRESS_SHOW_STEPS' => ['runtime' => 'progressNarration.steps'],
        'PROGRESS_SHOW_MODELS' => ['runtime' => 'progressNarration.models'],
        'PROGRESS_SHOW_TIMINGS' => ['runtime' => 'progressNarration.timings'],
        'MARKETING_NEWS_ENABLED' => ['caller' => 'visitor', 'runtime' => 'marketingNews.enabled'],
        'CHAT_ARTIFACTS_ENABLED' => ['runtime' => 'modules.chat_artifacts.configured'],
    ];

    /** Boolean settings without a member-facing effect a request can observe. */
    private const NO_MEMBER_PROBE = [
        'FEATURE_IAM_GROUP_POLICIES_ENABLED' => 'Arms the group layer of other switches and the admin group-config routes.',
        'FEATURE_IAM_DIRECTORY_SYNC_ENABLED' => 'Runs only while an OIDC sign-in maps directory groups.',
        'FEATURE_IAM_PARTNERS_ENABLED' => 'Shows pages to administrators, distributors and partner managers only; a member sees nothing either way.',
        'FEATURE_AGENTS_ROUTABLE_ENABLED' => 'Changes which assistant the chat router may pick; no route of its own.',
        'FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED' => 'Takes effect inside Collabora, which the test stack does not run; EditorAssistantTest covers on and off.',
        'FEATURE_DOCUMENT_TOOLS_EDITOR_KNOWLEDGE_ENABLED' => 'Takes effect inside Collabora, which the test stack does not run; EditorKnowledgeTest covers on and off.',
        'FEATURE_SEARCH_AI_ENABLED' => 'Also needs a tools model, which the test stack does not bind; SearchInterpretControllerTest covers off.',
        'PLAN_LIMITS_WITHOUT_BILLING' => 'Billing is configured in the test stack, so plan limits apply either way.',
        'COST_BUDGET_GATE_ENABLED' => 'Stops a turn only after the monthly cost budget is spent; the test stack has none spent.',
        'MEDIA_ASYNC_JOBS_ENABLED' => 'Decides whether chat media runs detached; the reply is the same.',
        'MULTITASK_ROUTING_ENABLED' => 'Chooses the turn dispatcher inside a chat turn.',
        'CONVERSATION_SUMMARY_ENABLED' => 'Background summary refresh only.',
        'DIGEST_ENABLED' => 'Background digest run and memory context only.',
        'COMPUTE_ENABLED' => 'The test stack has no compute sidecar, so turning it on is refused (ComputeSettingGuard).',
        'COMPUTE_WORKSPACES_ENABLED' => 'Needs compute on, which the test stack refuses; the compute module gate answers first.',
        'COMPUTE_EGRESS_ENABLED' => 'Takes effect inside a code run only.',
        'COMPUTE_EGRESS_REQUIRES_APPROVAL' => 'Takes effect inside a code run only.',
    ];

    private const TURN_PLAN_ONLY = 'Decides which steps the planner may use inside a chat turn; the chat loop does not read it, and it has no admin field and no route of its own. FeatureFlagChainTest covers how it resolves.';

    private const GROUP_DECIDES_LOOP = 'No admin field to beat; testAGroupPolicyDecidesWhatTheChatLoopOffers covers the group.';

    /**
     * Group policy keys without an admin field that decide a tool of the
     * member's web chat: policy key => the tool.
     */
    private const GROUP_ONLY_LOOP = [
        'MULTITASK.EMAIL_SEARCH_ENABLED' => 'search_mail',
        'MULTITASK.MCP_ACTION_ENABLED' => 'save_to_notion',
    ];

    /** Group policy keys without a member probe of their own. */
    private const NO_GROUP_PROBE = [
        'MULTITASK.ROUTING_ENABLED' => 'Its admin switch has no member probe either; see NO_MEMBER_PROBE.',
        'MULTITASK.PARALLEL_ENABLED' => self::TURN_PLAN_ONLY,
        'MULTITASK.MCP_FETCH_ENABLED' => 'No admin field to beat; FeatureFlagChainTest covers how it resolves, McpToolPermissionsEnforcedTest what it stops on each path.',
        'MULTITASK.MCP_ACTION_ENABLED' => self::GROUP_DECIDES_LOOP,
        'MULTITASK.EMAIL_SEARCH_ENABLED' => self::GROUP_DECIDES_LOOP,
        'MULTITASK.RESEARCH_ENABLED' => self::TURN_PLAN_ONLY,
        'AGENTS.PUBLISH_REVIEW' => 'A group-only policy with no instance switch to beat; FeatureFlagChainTest covers how it resolves.',
    ];

    /** Module gates hide routes while their module is absent; ModuleRoutesGateContractTest walks every one. */
    private const MODULE_GATE_PREFIX = 'FEATURE_MODULES_GATE_';

    private KernelBrowser $client;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testEveryBooleanAdminSwitchHasAProbeOrAReasonItHasNone(): void
    {
        $unlisted = array_values(array_filter(
            self::booleanSwitches(),
            static fn (string $key): bool => !isset(self::PROBES[$key]) && !isset(self::NO_MEMBER_PROBE[$key]) && !str_starts_with($key, self::MODULE_GATE_PREFIX),
        ));

        self::assertSame([], $unlisted, "Boolean admin switches without a member probe (add one to PROBES, or a reason to NO_MEMBER_PROBE):\n".implode("\n", $unlisted));
    }

    public function testEveryListedKeyIsStillABooleanAdminSwitch(): void
    {
        $listed = [...array_keys(self::PROBES), ...array_keys(self::NO_MEMBER_PROBE)];

        self::assertSame([], array_values(array_diff($listed, self::booleanSwitches())));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function probedSwitches(): iterable
    {
        foreach (array_keys(self::PROBES) as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('probedSwitches')]
    public function testSwitchingOffReachesTheNextRequestAndSwitchingOnRestoresIt(string $key): void
    {
        $probe = self::PROBES[$key];
        $refuse = $probe['refuse'] ?? 'false';
        $allow = 'true' === $refuse ? 'false' : 'true';
        $this->admin = $this->createUser('ADMIN');
        $this->member = $this->createUser('PRO');
        $chatId = $this->createChat($this->member);
        $taskId = str_contains($probe['request'][1] ?? '', '{task}') ? $this->createSavedTask($this->member) : 0;

        foreach ($probe['needs'] ?? [] as $needed => $value) {
            $this->save($needed, $value);
        }

        foreach ([$refuse => $probe['off'] ?? null, $allow => $probe['on'] ?? null] as $stored => $expected) {
            $stored = (string) $stored;
            $this->save($key, $stored);
            $this->assertCallerSees(sprintf('%s=%s', $key, $stored), $probe, $stored, $expected, $chatId, $taskId);
        }
    }

    public function testEveryGroupPolicyKeyWithoutAProbeIsStillAPolicyKeyWithoutOne(): void
    {
        self::assertSame([], array_values(array_diff(array_keys(self::NO_GROUP_PROBE), PolicyAllowList::FEATURE_KEYS)));

        $probedSince = array_values(array_filter(
            array_keys(self::NO_GROUP_PROBE),
            static fn (string $key): bool => isset(self::PROBES[self::adminSwitchStoredAt($key) ?? '']),
        ));
        self::assertSame([], $probedSince, 'These keys have a member probe now; drop them from NO_GROUP_PROBE.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function groupPolicySwitches(): iterable
    {
        foreach (PolicyAllowList::FEATURE_KEYS as $key) {
            if (!isset(self::NO_GROUP_PROBE[$key])) {
                yield $key => [$key];
            }
        }
    }

    /**
     * The instance switch allows and the member's group refuses, then the
     * other way round: the member gets what the group says both times.
     */
    #[DataProvider('groupPolicySwitches')]
    public function testAGroupPolicyBeatsTheInstanceSwitchForItsMembers(string $policyKey): void
    {
        $field = self::adminSwitchStoredAt($policyKey);
        self::assertNotNull($field, sprintf('%s has no boolean admin switch in the same row; add a reason to NO_GROUP_PROBE', $policyKey));
        $probe = self::PROBES[$field] ?? null;
        self::assertNotNull($probe, sprintf('%s (%s) has no member probe; add one to PROBES or a reason to NO_GROUP_PROBE', $policyKey, $field));
        self::assertNotSame('visitor', $probe['caller'] ?? null, sprintf('%s: a group policy has no visitor to reach', $policyKey));

        $refuse = $probe['refuse'] ?? 'false';
        $allow = 'true' === $refuse ? 'false' : 'true';
        $this->admin = $this->createUser('ADMIN');
        $this->member = $this->createUser('PRO');
        $chatId = $this->createChat($this->member);
        $taskId = str_contains($probe['request'][1] ?? '', '{task}') ? $this->createSavedTask($this->member) : 0;

        $this->save('FEATURE_IAM_GROUPS_ENABLED', 'true');
        $this->save('FEATURE_IAM_GROUP_POLICIES_ENABLED', 'true');
        foreach ($probe['needs'] ?? [] as $needed => $value) {
            $this->save($needed, $value);
        }
        $groupId = $this->createGroupWith($this->member);

        foreach ([[$allow, $refuse, $probe['off'] ?? null], [$refuse, $allow, $probe['on'] ?? null]] as [$instance, $group, $expected]) {
            $this->save($field, $instance);
            $this->setGroupPolicy($groupId, $policyKey, $group);
            $this->assertCallerSees(sprintf('%s: group=%s over instance=%s', $policyKey, $group, $instance), $probe, $group, $expected, $chatId, $taskId);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupOnlyLoopSwitches(): iterable
    {
        foreach (self::GROUP_ONLY_LOOP as $key => $tool) {
            yield $key => [$key, $tool];
        }
    }

    /**
     * Searching mail and saving to Notion have no admin field, only a row a
     * group policy sets: the member's web chat offers the tool exactly while
     * their group allows it.
     */
    #[DataProvider('groupOnlyLoopSwitches')]
    public function testAGroupPolicyDecidesWhatTheChatLoopOffers(string $policyKey, string $tool): void
    {
        $this->admin = $this->createUser('ADMIN');
        $this->member = $this->createUser('PRO');
        $chatId = $this->createChat($this->member);
        $this->save('FEATURE_IAM_GROUPS_ENABLED', 'true');
        $this->save('FEATURE_IAM_GROUP_POLICIES_ENABLED', 'true');
        $groupId = $this->createGroupWith($this->member);

        foreach (['true', 'false', 'true'] as $group) {
            $this->setGroupPolicy($groupId, $policyKey, $group);
            $offered = $this->loopTools($chatId);
            self::assertSame('true' === $group, \in_array($tool, $offered, true), sprintf('%s: group=%s: the chat loop offers %s', $policyKey, $group, implode(', ', $offered)));
        }
    }

    /**
     * @param array{request?: array{string, string, array<string, string>}, caller?: 'visitor', refuse?: string, runtime?: string, loop?: string} $probe
     * @param array{int, array<string, mixed>}|null                                                                                               $expected
     */
    private function assertCallerSees(string $label, array $probe, string $stored, ?array $expected, int $chatId, int $taskId): void
    {
        $visitor = 'visitor' === ($probe['caller'] ?? null);

        if (isset($probe['request'], $expected)) {
            [$status, $body] = $this->ask($probe['request'], $visitor, $chatId, $taskId);
            self::assertSame($expected[0], $status, sprintf('%s: %s %s answered %d %s', $label, $probe['request'][0], $probe['request'][1], $status, json_encode($body)));
            self::assertTrue([] === $expected[1] || self::contains($expected[1], $body), sprintf('%s: body %s does not contain %s', $label, json_encode($body), json_encode($expected[1])));
        }

        if (isset($probe['runtime'])) {
            $runtime = $this->runtimeValue($probe['runtime'], $visitor);
            self::assertSame('true' === $stored, $runtime, sprintf('%s: runtime config %s is %s', $label, $probe['runtime'], json_encode($runtime)));
        }

        if (isset($probe['loop'])) {
            $offered = $this->loopTools($chatId);
            $allowed = ($probe['refuse'] ?? 'false') !== $stored;
            self::assertSame($allowed, \in_array($probe['loop'], $offered, true), sprintf('%s: the chat loop offers %s', $label, implode(', ', $offered)));
        }
    }

    /**
     * The tools a web chat turn of the member offers the model, the way the
     * loop asks for them at the start of each step.
     *
     * @return list<string>
     */
    private function loopTools(int $chatId): array
    {
        $chat = static::getContainer()->get('doctrine')->getManager()->find(Chat::class, $chatId);
        self::assertInstanceOf(Chat::class, $chat);
        $declarations = static::getContainer()->get(ChatRunToolbox::class)->declarations(new ChatRunScope($this->member, $chat, null));

        return array_values(array_map(static fn (array $d): string => (string) ($d['function']['name'] ?? $d['name'] ?? ''), $declarations));
    }

    /**
     * The boolean admin switch whose BCONFIG row holds this policy key, if any.
     */
    private static function adminSwitchStoredAt(string $policyKey): ?string
    {
        foreach (static::getContainer()->get(SystemConfigSchema::class)->fields() as $key => $field) {
            if ('boolean' !== $field->type || null === $field->row) {
                continue;
            }
            if (($field->row->group ?? DatabaseRow::DEFAULT_GROUP).'.'.($field->row->key ?? $key) === $policyKey) {
                return $key;
            }
        }

        return null;
    }

    private function createGroupWith(User $member): int
    {
        $this->signIn($this->admin);
        $this->client->request('POST', '/api/v1/admin/groups', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'Switch probe '.uniqid()], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful('creating the group: '.$this->client->getResponse()->getContent());
        $groupId = (int) (json_decode((string) $this->client->getResponse()->getContent(), true)['group']['id'] ?? 0);

        $this->client->request('PUT', sprintf('/api/v1/admin/groups/%d/members/%d', $groupId, (int) $member->getId()), [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['role' => 'member'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful('adding the member: '.$this->client->getResponse()->getContent());

        return $groupId;
    }

    private function setGroupPolicy(int $groupId, string $policyKey, string $value): void
    {
        $this->signIn($this->admin);
        $this->client->request('PUT', sprintf('/api/v1/admin/groups/%d/config', $groupId), [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([$policyKey => 'true' === $value], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful(sprintf('setting %s=%s for the group: %s', $policyKey, $value, $this->client->getResponse()->getContent()));
    }

    /**
     * @return list<string>
     */
    private static function booleanSwitches(): array
    {
        $switches = [];
        foreach (static::getContainer()->get(SystemConfigSchema::class)->fields() as $key => $field) {
            if ('boolean' === $field->type && $field->isStoredInDatabase()) {
                $switches[] = $key;
            }
        }

        return $switches;
    }

    private function save(string $key, string $value): void
    {
        $this->signIn($this->admin);
        $this->client->request('PUT', '/api/v1/admin/config/values', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['key' => $key, 'value' => $value], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful(sprintf('saving %s=%s: %s', $key, $value, $this->client->getResponse()->getContent()));
    }

    /**
     * @param array{string, string, array<string, string>} $request
     *
     * @return array{int, mixed}
     */
    private function ask(array $request, bool $visitor, int $chatId, int $taskId): array
    {
        [$method, $path, $body] = $request;
        $visitor ? $this->client->getCookieJar()->clear() : $this->signIn($this->member);
        $fill = ['{chat}' => (string) $chatId, '{task}' => (string) $taskId, '{uuid}' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xFFFFFFF), random_int(0, 0xFFFFFFFFFF)), '{email}' => (string) $this->member->getMail()];
        $json = array_map(static fn (string $value): string|bool => 'true' === $value ? true : strtr($value, $fill), $body);

        $this->client->request($method, strtr($path, $fill), [], [], ['CONTENT_TYPE' => 'application/json'], [] === $json ? null : json_encode($json, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    private function runtimeValue(string $path, bool $visitor): mixed
    {
        $visitor ? $this->client->getCookieJar()->clear() : $this->signIn($this->member);
        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertResponseIsSuccessful();
        $value = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        foreach (explode('.', $path) as $segment) {
            $value = \is_array($value) ? ($value[$segment] ?? null) : null;
        }

        return $value;
    }

    private static function contains(mixed $expected, mixed $actual): bool
    {
        if (!\is_array($expected)) {
            return $expected === $actual;
        }
        if (!\is_array($actual)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (!\array_key_exists($key, $actual) || ([] === $value ? [] !== $actual[$key] : !self::contains($value, $actual[$key]))) {
                return false;
            }
        }

        return true;
    }

    private function signIn(User $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->authenticateClient($this->client, $user);
    }

    private function createUser(string $level): User
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = (new User())
            ->setMail('switch-probe-'.strtolower($level).'-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('switch-probe-'.uniqid())
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /**
     * A saved task of the member's own, on the default trigger, for the probes
     * that change one.
     */
    private function createSavedTask(User $owner): int
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $prompt = new Prompt();
        $prompt->setOwnerId((int) $owner->getId());
        $prompt->setLanguage('en');
        $prompt->setTopic('switch-probe-'.uniqid());
        $prompt->setShortDescription('Switch probe');
        $prompt->setPrompt('You help with the switch probe.');
        $em->persist($prompt);
        $em->flush();

        $task = new SavedTask((int) $owner->getId(), (int) $prompt->getId(), 'Switch probe');
        $em->persist($task);
        $em->flush();

        return (int) $task->getId();
    }

    private function createChat(User $owner): int
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle('Switch probe');
        $chat->setCreatedAt(new \DateTime());
        $chat->setUpdatedAt(new \DateTime());
        $em->persist($chat);
        $em->flush();

        return (int) $chat->getId();
    }
}
