<?php

declare(strict_types=1);

namespace App\Tests\Integration\Config;

use App\Entity\Config;
use App\Entity\Group;
use App\Entity\GroupConfig;
use App\Entity\GroupMember;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\AgentTemplate\AgentPublishReview;
use App\Service\Chat\ChatActionPolicy;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Desktop\DesktopAgentConfig;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Feature\FeatureFlagEnv;
use App\Service\Iam\Policy\PolicyAllowList;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\WorkflowsConfig;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every feature switch a group policy may set, read through the class the
 * product asks, against real BCONFIG and BGROUPCONFIG rows. The order is the
 * one docs/FEATURE_FLAGS.md and docs/ADMIN.md promise: environment pin,
 * personal row, group policy, instance row, code default. A locked instance
 * row beats personal and group rows while group policies are on.
 */
final class FeatureFlagChainTest extends KernelTestCase
{
    use CreatesTestEntities;

    /**
     * Whether `FEATURE_<GROUP>_<SETTING>` pins the switch, and its value when
     * no row exists. The multi-step block switches take the default from
     * their caller, so theirs is null.
     *
     * @var array<string, array{envPin: bool, default: bool|null}>
     */
    private const SWITCHES = [
        'SAVEDTASKS.ENABLED' => ['envPin' => true, 'default' => false],
        'DESKTOP_AGENT.ENABLED' => ['envPin' => true, 'default' => false],
        'DOCUMENT_TOOLS.ENABLED' => ['envPin' => true, 'default' => false],
        'MULTITASK.ROUTING_ENABLED' => ['envPin' => true, 'default' => true],
        'MULTITASK.PARALLEL_ENABLED' => ['envPin' => true, 'default' => false],
        'MULTITASK.URL_FETCH_ENABLED' => ['envPin' => true, 'default' => null],
        'MULTITASK.MCP_FETCH_ENABLED' => ['envPin' => true, 'default' => null],
        'MULTITASK.MCP_ACTION_ENABLED' => ['envPin' => true, 'default' => null],
        'MULTITASK.EMAIL_SEARCH_ENABLED' => ['envPin' => true, 'default' => null],
        'MULTITASK.RESEARCH_ENABLED' => ['envPin' => true, 'default' => null],
        'TOOLS.REGISTRY_ENABLED' => ['envPin' => true, 'default' => true],
        'TOOLS.APPROVALS_ENABLED' => ['envPin' => true, 'default' => false],
        'TOOLS.CUSTOM_HTTP_ENABLED' => ['envPin' => true, 'default' => false],
        'TOOLS.HUB_ENABLED' => ['envPin' => true, 'default' => true],
        'WORKFLOWS.BUILDER_ENABLED' => ['envPin' => true, 'default' => false],
        'CHAT.EXPORT_ENABLED' => ['envPin' => false, 'default' => true],
        'CHAT.SHARE_ENABLED' => ['envPin' => false, 'default' => true],
        'AGENTS.PUBLISH_REVIEW' => ['envPin' => false, 'default' => false],
    ];

    private ConfigRepository $config;

    /** @var array{group: string, setting: string, row: array{value: string, blocked: bool}|null}|null */
    private ?array $instanceBefore = null;

    /** @var list<string> */
    private array $pinnedVars = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->config = static::getContainer()->get(ConfigRepository::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->pinnedVars as $var) {
            unset($_ENV[$var]);
        }
        $this->em->clear();
        $connection = $this->em->getConnection();
        foreach ($this->createdEntities as $entity) {
            if ($entity instanceof User && null !== $entity->getId()) {
                $connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = ?', [$entity->getId()]);
            }
            if ($entity instanceof Group && null !== $entity->getId()) {
                foreach ($this->em->getRepository(GroupMember::class)->findBy(['groupId' => $entity->getId()]) as $membership) {
                    $this->em->remove($membership);
                }
                foreach ($this->em->getRepository(GroupConfig::class)->findBy(['groupId' => $entity->getId()]) as $row) {
                    $this->em->remove($row);
                }
            }
        }
        $this->em->flush();
        $this->removeCreatedEntities();
        $this->restoreInstanceRow();
        parent::tearDown();
    }

    public function testEverySwitchAGroupMayChangeIsCovered(): void
    {
        $covered = array_keys(self::SWITCHES);
        $allowed = PolicyAllowList::FEATURE_KEYS;
        sort($covered);
        sort($allowed);

        self::assertSame($allowed, $covered, 'Add the new group policy switch to SWITCHES and to effective().');
    }

    #[DataProvider('switches')]
    public function testAPersonalRowBeatsTheInstanceRow(string $key): void
    {
        $user = $this->createUser('flag-personal');
        $this->groupPolicies($user, false);

        $this->instance($key, '0');
        $this->personal($user, $key, '1');
        self::assertTrue($this->read($key, $user), 'A personal on did not beat the instance off.');

        $this->instance($key, '1');
        $this->personal($user, $key, '0');
        self::assertFalse($this->read($key, $user), 'A personal off did not beat the instance on.');
    }

    #[DataProvider('switches')]
    public function testAGroupRowBeatsTheInstanceRowForItsMembersOnly(string $key): void
    {
        $member = $this->createUser('flag-member');
        $outsider = $this->createUser('flag-outsider');
        $this->groupPolicies($member, true);
        $this->groupPolicies($outsider, true);
        $groupRow = $this->groupRow([$member], $key, '1');

        $this->instance($key, '0');
        self::assertTrue($this->read($key, $member), 'The group on did not reach its member.');
        self::assertFalse($this->read($key, $outsider), 'The group on reached someone outside the group.');

        $this->instance($key, '1');
        $this->changeGroupRow($groupRow, '0');
        self::assertFalse($this->read($key, $member), 'The group off did not beat the instance on.');
        self::assertTrue($this->read($key, $outsider), 'The group off reached someone outside the group.');
    }

    #[DataProvider('switches')]
    public function testOneGroupTurningTheSwitchOnIsEnough(string $key): void
    {
        $member = $this->createUser('flag-member');
        $this->groupPolicies($member, true);
        $this->groupRow([$member], $key, '0');
        $this->groupRow([$member], $key, '1');

        $this->instance($key, '0');
        self::assertTrue($this->read($key, $member), 'The second group on lost to the first group off.');
    }

    #[DataProvider('switches')]
    public function testAPersonalRowBeatsTheGroupRow(string $key): void
    {
        $member = $this->createUser('flag-member');
        $this->groupPolicies($member, true);
        $groupRow = $this->groupRow([$member], $key, '1');

        $this->instance($key, '0');
        $this->personal($member, $key, '0');
        self::assertFalse($this->read($key, $member), 'The group on beat the personal off.');

        $this->changeGroupRow($groupRow, '0');
        $this->personal($member, $key, '1');
        self::assertTrue($this->read($key, $member), 'The group off beat the personal on.');
    }

    #[DataProvider('switches')]
    public function testWithGroupPoliciesOffTheGroupRowIsIgnored(string $key): void
    {
        $member = $this->createUser('flag-member');
        $this->groupPolicies($member, false);
        $groupRow = $this->groupRow([$member], $key, '1');

        $this->instance($key, '0');
        self::assertFalse($this->read($key, $member), 'The group on applied with group policies off.');

        $this->instance($key, '1');
        $this->changeGroupRow($groupRow, '0');
        self::assertTrue($this->read($key, $member), 'The group off applied with group policies off.');
    }

    #[DataProvider('switches')]
    public function testALockedInstanceRowBeatsPersonalAndGroupRows(string $key): void
    {
        $member = $this->createUser('flag-member');
        $this->groupPolicies($member, true);
        $groupRow = $this->groupRow([$member], $key, '1');

        $this->instance($key, '0', locked: true);
        $this->personal($member, $key, '1');
        self::assertFalse($this->read($key, $member), 'The locked instance off lost to personal and group on.');

        $this->instance($key, '1', locked: true);
        $this->personal($member, $key, '0');
        $this->changeGroupRow($groupRow, '0');
        self::assertTrue($this->read($key, $member), 'The locked instance on lost to personal and group off.');

        $this->instance($key, '0', locked: true);
        $this->personal($member, $key, '1');
        $this->groupPolicies($member, false);
        self::assertTrue($this->read($key, $member), 'The lock applied with group policies off.');
    }

    #[DataProvider('pinnableSwitches')]
    public function testAnEnvironmentPinBeatsEveryRow(string $key): void
    {
        $member = $this->createUser('flag-member');
        $this->groupPolicies($member, true);
        $groupRow = $this->groupRow([$member], $key, '1');

        $this->instance($key, '1', locked: true);
        $this->personal($member, $key, '1');
        $this->pin($key, 'false');
        self::assertFalse($this->read($key, $member), 'The environment pin off lost to the rows.');

        $this->instance($key, '0', locked: true);
        $this->personal($member, $key, '0');
        $this->changeGroupRow($groupRow, '0');
        $this->pin($key, 'true');
        self::assertTrue($this->read($key, $member), 'The environment pin on lost to the rows.');
    }

    #[DataProvider('switches')]
    public function testWithNoRowTheCodeDefaultApplies(string $key): void
    {
        $user = $this->createUser('flag-default');
        $this->groupPolicies($user, true);
        $this->removeInstance($key);
        $default = self::SWITCHES[$key]['default'];

        if (null === $default) {
            self::assertTrue($this->read($key, $user, callerDefault: true), 'The caller default on was not used.');
            self::assertFalse($this->read($key, $user, callerDefault: false), 'The caller default off was not used.');

            return;
        }
        self::assertSame($default, $this->read($key, $user));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function switches(): iterable
    {
        foreach (array_keys(self::SWITCHES) as $key) {
            yield $key => [$key];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pinnableSwitches(): iterable
    {
        foreach (self::SWITCHES as $key => $switch) {
            if ($switch['envPin']) {
                yield $key => [$key];
            }
        }
    }

    private function read(string $key, User $user, bool $callerDefault = false): bool
    {
        $container = static::getContainer();
        $container->get(LayeredConfigResolver::class)->reset();
        $id = (int) $user->getId();
        $routing = $container->get(MultitaskRoutingConfig::class);
        $tools = $container->get(ToolsConfig::class);

        return match ($key) {
            'SAVEDTASKS.ENABLED' => $container->get(SavedTaskConfig::class)->isEnabled($id),
            'DESKTOP_AGENT.ENABLED' => $container->get(DesktopAgentConfig::class)->isEnabled($id),
            'DOCUMENT_TOOLS.ENABLED' => $container->get(DocumentToolsConfig::class)->isEnabled($id),
            'MULTITASK.ROUTING_ENABLED' => $routing->isRoutingEnabled($id),
            'MULTITASK.PARALLEL_ENABLED' => $routing->isParallelEnabled($id),
            'MULTITASK.URL_FETCH_ENABLED' => $routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_URL_FETCH_ENABLED, $id, $callerDefault),
            'MULTITASK.MCP_FETCH_ENABLED' => $routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, $id, $callerDefault),
            'MULTITASK.MCP_ACTION_ENABLED' => $routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $id, $callerDefault),
            'MULTITASK.EMAIL_SEARCH_ENABLED' => $routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_EMAIL_SEARCH_ENABLED, $id, $callerDefault),
            'MULTITASK.RESEARCH_ENABLED' => $routing->isFeatureEnabled(MultitaskRoutingConfig::KEY_RESEARCH_ENABLED, $id, $callerDefault),
            'TOOLS.REGISTRY_ENABLED' => $tools->isRegistryEnabled($id),
            'TOOLS.APPROVALS_ENABLED' => $tools->isApprovalsEnabled($id),
            'TOOLS.CUSTOM_HTTP_ENABLED' => $tools->isCustomHttpEnabled($id),
            'TOOLS.HUB_ENABLED' => $tools->isHubEnabled($id),
            'WORKFLOWS.BUILDER_ENABLED' => $container->get(WorkflowsConfig::class)->isBuilderEnabled($id),
            'CHAT.EXPORT_ENABLED' => $container->get(ChatActionPolicy::class)->canExport($id),
            'CHAT.SHARE_ENABLED' => $container->get(ChatActionPolicy::class)->canShare($id),
            'AGENTS.PUBLISH_REVIEW' => $container->get(AgentPublishReview::class)->required($user),
            default => throw new \LogicException($key.' has no reader in this test.'),
        };
    }

    private function instance(string $key, string $value, bool $locked = false): void
    {
        [$group, $setting] = $this->split($key);
        $this->rememberInstance($group, $setting);
        $this->config->setValue(0, $group, $setting, $value)->setBlocked($locked);
        $this->em->flush();
    }

    private function removeInstance(string $key): void
    {
        [$group, $setting] = $this->split($key);
        $this->rememberInstance($group, $setting);
        $this->config->deleteValue(0, $group, $setting);
    }

    private function personal(User $user, string $key, string $value): void
    {
        [$group, $setting] = $this->split($key);
        $this->config->setValue((int) $user->getId(), $group, $setting, $value);
    }

    private function groupPolicies(User $user, bool $on): void
    {
        $this->config->setValue((int) $user->getId(), 'IAM', 'GROUPS_ENABLED', $on ? '1' : '0');
        $this->config->setValue((int) $user->getId(), 'IAM', 'GROUP_POLICIES_ENABLED', $on ? '1' : '0');
    }

    /**
     * @param list<User> $members
     */
    private function groupRow(array $members, string $key, string $value): GroupConfig
    {
        [$group, $setting] = $this->split($key);
        $team = $this->persistEntity((new Group())->setName('Flag team')->setSlug('flag-team-'.bin2hex(random_bytes(4))));
        foreach ($members as $member) {
            $this->em->persist(new GroupMember((int) $team->getId(), (int) $member->getId()));
        }
        $row = (new GroupConfig())->setGroupId((int) $team->getId())->setGroup($group)->setSetting($setting)->setValue($value);
        $this->em->persist($row);
        $this->em->flush();

        return $row;
    }

    private function changeGroupRow(GroupConfig $row, string $value): void
    {
        $row->setValue($value);
        $this->em->flush();
    }

    private function pin(string $key, string $value): void
    {
        [$group, $setting] = $this->split($key);
        $var = FeatureFlagEnv::envVarFor($group, $setting);
        $_ENV[$var] = $value;
        $this->pinnedVars[] = $var;
    }

    /**
     * @return array{string, string}
     */
    private function split(string $key): array
    {
        $parts = PolicyAllowList::split($key);
        self::assertNotNull($parts, $key.' is not on the group policy allow-list.');

        return [$parts['group'], $parts['setting']];
    }

    private function rememberInstance(string $group, string $setting): void
    {
        if (null !== $this->instanceBefore) {
            return;
        }
        $row = $this->config->findByOwnerGroupAndSetting(0, $group, $setting);
        $this->instanceBefore = [
            'group' => $group,
            'setting' => $setting,
            'row' => $row instanceof Config ? ['value' => $row->getValue(), 'blocked' => $row->isBlocked()] : null,
        ];
    }

    private function restoreInstanceRow(): void
    {
        if (null === $this->instanceBefore) {
            return;
        }
        ['group' => $group, 'setting' => $setting, 'row' => $row] = $this->instanceBefore;
        if (null === $row) {
            $this->config->deleteValue(0, $group, $setting);

            return;
        }
        $this->config->setValue(0, $group, $setting, $row['value'])->setBlocked($row['blocked']);
        $this->em->flush();
    }
}
