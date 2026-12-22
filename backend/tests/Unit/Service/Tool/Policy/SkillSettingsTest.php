<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Policy;

use App\Entity\Config;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Skill\SkillCatalog;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\AssistantPolicyProviderInterface;
use App\Service\Tool\Policy\GroupPolicyProviderInterface;
use App\Service\Tool\Policy\NullGroupPolicyProvider;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Policy\SkillChoices;
use App\Service\Tool\Policy\SkillSettings;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\SkillCatalogFactory;
use PHPUnit\Framework\TestCase;

/**
 * A person decides for each skill that sends or saves: ask first, always
 * allow, or off. The choice holds in chats and in tasks, and it never
 * loosens what an administrator blocked.
 */
final class SkillSettingsTest extends TestCase
{
    private const USER = 7;

    /** @var array<int, array<string, string>> owner => setting => value */
    private array $rows = [];

    private ?string $pinned = null;

    protected function setUp(): void
    {
        $this->rows = [0 => [ToolsConfig::KEY_APPROVALS_ENABLED => '1']];
        $this->pinned = null;
    }

    public function testASkillAsksUntilItsOwnerDecides(): void
    {
        $row = $this->row('calendar_event');

        self::assertSame('ask', $row['choice']);
        self::assertSame(['ask', 'always', 'off'], $row['choices']);
        self::assertNull($row['lockedBy']);
        self::assertSame(PolicyOutcome::Approve, $this->decide('calendar_event', PolicyContext::Unattended));
    }

    public function testAlwaysAllowRunsItInAChatAndInATaskThatDoesNotRunOnItsOwn(): void
    {
        $this->settings()->choose($this->user(), 'calendar_event', 'always');

        self::assertSame('always', $this->row('calendar_event')['choice']);
        self::assertSame(PolicyOutcome::Auto, $this->decide('calendar_event', PolicyContext::Interactive));
        self::assertSame(PolicyOutcome::Auto, $this->decide('calendar_event', PolicyContext::Unattended));
        self::assertSame(PolicyOutcome::Approve, $this->decide('save_to_folder', PolicyContext::Unattended), 'the other skills keep asking');
    }

    public function testOffRefusesItEvenWithApprovalsOffAndForAnApprovedCall(): void
    {
        $this->settings()->choose($this->user(), 'save_to_folder', 'off');
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';

        self::assertSame(PolicyOutcome::Block, $this->decide('save_to_folder', PolicyContext::Interactive));
        foreach ([false, true] as $alreadyApproved) {
            $decision = $this->gate()->inspect(self::USER, 'skill:save_to_folder', [], $this->user(), PolicyContext::Interactive, 'chat_run:1', alreadyApproved: $alreadyApproved);
            self::assertSame(PolicyOutcome::Block, $decision['outcome']);
            self::assertStringContainsString('/skills', (string) $decision['refusal']);
        }
        self::assertNull($this->gate()->switchedOffRefusal(self::USER, 'skill:calendar_event', 'en'));
        self::assertNull($this->gate()->switchedOffRefusal(self::USER, 'custom:crm', 'en'));
    }

    public function testOffFailsTheStepOfAChatPlanAndAMailToTheOwner(): void
    {
        $this->settings()->choose($this->user(), 'email_me', 'off');
        $users = $this->createStub(\App\Repository\UserRepository::class);
        $users->method('find')->willReturn($this->user());
        $message = $this->createStub(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn(self::USER);

        $result = (new StepApprovalGate($this->gate(), $users))->consult(
            new \App\Service\Multitask\Execution\NodeContext($message, [], self::USER, [], []),
            new \App\Service\Multitask\Plan\TaskNode('n1', Capability::EmailMe),
            'skill:email_me',
            [],
            deliversToOwner: true,
        );

        self::assertNotNull($result);
        self::assertStringContainsString('switched this skill off', (string) $result->error);
    }

    public function testASkillSwitchedOffIsNotPlanned(): void
    {
        $catalog = new SkillCatalog(SkillCatalogFactory::runners(), null, $this->choices());
        self::assertStringContainsString('"calendar_event"', $catalog->renderCapabilityList(self::USER));

        $this->settings()->choose($this->user(), 'calendar_event', 'off');

        self::assertStringNotContainsString('"calendar_event"', $catalog->renderCapabilityList(self::USER));
        self::assertStringContainsString('"calendar_event"', $catalog->renderCapabilityList(8), 'another account still has it');
    }

    public function testAskFirstTakesBackAnEarlierAlwaysAllow(): void
    {
        $this->rows[self::USER][ToolsConfig::KEY_USER_OVERRIDES] = '{"chat_run":["skill:calendar_event","custom:crm"]}';
        self::assertSame(PolicyOutcome::Auto, $this->decide('calendar_event', PolicyContext::Interactive, 'chat_run'));

        $this->settings()->choose($this->user(), 'calendar_event', 'ask');

        self::assertSame(PolicyOutcome::Approve, $this->decide('calendar_event', PolicyContext::Interactive, 'chat_run'));
        self::assertSame(['chat_run' => ['custom:crm']], $this->config()->alwaysAllowed(self::USER));
    }

    public function testAlwaysAllowOnAnApprovalBecomesTheChoiceForTheSkill(): void
    {
        $this->settings()->alwaysAllow($this->user(), 'skill:save_to_notion');
        $this->settings()->alwaysAllow($this->user(), 'custom:crm');
        $this->settings()->alwaysAllow($this->user(), 'skill:share_link');

        self::assertSame(['save_to_notion' => PolicyOutcome::Auto], $this->choices()->all(self::USER));
    }

    public function testAnAdministratorsBlockIsNotLoosened(): void
    {
        $this->rows[self::USER][SkillChoices::CONFIG_KEY] = '{"calendar_event":"auto"}';
        $this->rows[0][ToolsConfig::KEY_POLICY_WRITE] = 'block';

        $row = $this->row('calendar_event');
        self::assertSame(['off', [], 'administrator'], [$row['choice'], $row['choices'], $row['lockedBy']]);
        self::assertSame(PolicyOutcome::Block, $this->decide('calendar_event', PolicyContext::Interactive));
        $this->expectException(\InvalidArgumentException::class);
        $this->settings()->choose($this->user(), 'calendar_event', 'always');
    }

    public function testAGroupThatAsksLeavesNoAlwaysAllow(): void
    {
        $group = $this->createStub(GroupPolicyProviderInterface::class);
        $group->method('outcomeFor')->willReturn(PolicyOutcome::Approve);
        $this->rows[self::USER][SkillChoices::CONFIG_KEY] = '{"calendar_event":"auto"}';

        $row = $this->settings($group)->overview($this->user())['skills'];
        $calendar = array_values(array_filter($row, static fn (array $skill): bool => 'calendar_event' === $skill['skill']))[0];

        self::assertSame('ask', $calendar['choice']);
        self::assertSame(['ask', 'off'], $calendar['choices']);
    }

    public function testWithApprovalsOffNothingCanAsk(): void
    {
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';

        self::assertSame(['always', 'off'], $this->row('calendar_event')['choices']);
        self::assertSame('always', $this->row('calendar_event')['choice']);
        self::assertFalse($this->settings()->overview($this->user())['approvalsEnabled']);
    }

    public function testTheEnvironmentDecidesForEveryAccount(): void
    {
        $this->pinned = '{"calendar_event":"block"}';

        $row = $this->row('calendar_event');
        self::assertSame(['off', [], 'environment'], [$row['choice'], $row['choices'], $row['lockedBy']]);
        self::assertSame(PolicyOutcome::Block, $this->decide('calendar_event', PolicyContext::Interactive));
        $this->expectException(\InvalidArgumentException::class);
        $this->settings()->choose($this->user(), 'calendar_event', 'always');
    }

    public function testOnlySkillsThatSendOrSaveHaveASettingAndPlumbingIsNotListed(): void
    {
        $skills = array_column($this->settings()->overview($this->user())['skills'], null, 'skill');

        self::assertSame(['calendar_event', 'email_me', 'save_to_folder'], array_keys(array_filter($skills, static fn (array $skill): bool => null !== $skill['choice'])));
        self::assertArrayHasKey('summarize', $skills);
        self::assertSame([], $skills['summarize']['choices']);
        foreach (['chat', 'compose_reply', 'extract_text', 'tool_call', 'condition', 'outbound_webhook', 'ask_user'] as $plumbing) {
            self::assertArrayNotHasKey($plumbing, $skills);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->settings()->choose($this->user(), 'summarize', 'off');
    }

    public function testAChoiceThatIsNoSkillOrNoOutcomeIsNotRead(): void
    {
        $this->rows[self::USER][SkillChoices::CONFIG_KEY] = '{"calendar_event":"sometimes","mcp_action":"auto","save_to_folder":"block"}';

        self::assertSame(['save_to_folder' => PolicyOutcome::Block], $this->choices()->all(self::USER));
        self::assertSame([], $this->choices()->all(0));
    }

    /**
     * @return array{skill: string, choice: string|null, choices: list<string>, lockedBy: string|null}
     */
    private function row(string $capability): array
    {
        foreach ($this->settings()->overview($this->user())['skills'] as $skill) {
            if ($capability === $skill['skill']) {
                return $skill;
            }
        }
        self::fail($capability.' is not listed');
    }

    private function decide(string $capability, PolicyContext $context, ?string $assistantKey = null): PolicyOutcome
    {
        return $this->policy()->decide($this->tool($capability), self::USER, $context, assistantKey: $assistantKey);
    }

    private function tool(string $capability): ToolDescriptor
    {
        return new ToolDescriptor(SkillToolSource::nameFor(Capability::from($capability)), $capability, '', [], SideEffect::Write, ToolSource::Skill, 0);
    }

    private function settings(?GroupPolicyProviderInterface $group = null): SkillSettings
    {
        return new SkillSettings(SkillCatalogFactory::real(), $this->choices(), $this->policy($group), $this->config());
    }

    private function gate(): ToolExecutionGate
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturnCallback(fn (int $userId, string $name): ?ToolDescriptor => str_starts_with($name, 'skill:') ? $this->tool(substr($name, 6)) : null);

        return new ToolExecutionGate($this->config(), $registry, $this->policy(), $this->createStub(ApprovalService::class), ApprovalsTranslator::create());
    }

    private function policy(?GroupPolicyProviderInterface $group = null): ApprovalPolicy
    {
        return new ApprovalPolicy(
            $this->config(),
            $group ?? new NullGroupPolicyProvider(),
            $this->createStub(AssistantPolicyProviderInterface::class),
            null,
            $this->choices(),
        );
    }

    private function choices(): SkillChoices
    {
        return new SkillChoices($this->repository());
    }

    private function config(): ToolsConfig
    {
        return new ToolsConfig($this->repository());
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $user->method('getLocale')->willReturn('en');

        return $user;
    }

    private function repository(): ConfigRepository
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('pinned')->willReturnCallback(fn (string $group, string $setting): ?string => SkillChoices::CONFIG_KEY === $setting ? $this->pinned : null);
        $repository->method('getValue')->willReturnCallback(
            fn (int $owner, string $group, string $setting): ?string => SkillChoices::CONFIG_KEY === $setting && null !== $this->pinned
                ? $this->pinned
                : ($this->rows[$owner][$setting] ?? null),
        );
        $repository->method('setValue')->willReturnCallback(function (int $owner, string $group, string $setting, string $value): Config {
            $this->rows[$owner][$setting] = $value;

            return new Config();
        });

        return $repository;
    }
}
