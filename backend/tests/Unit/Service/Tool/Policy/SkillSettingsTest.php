<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Policy;

use App\Entity\Config;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\UserRepository;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillCatalog;
use App\Service\Multitask\Skill\SwitchedOffSkillsNote;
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
use App\Service\Tool\ToolSourceInterface;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\SkillCatalogFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A person decides for each skill that sends or saves: ask first, always
 * allow, or off. The choice holds in chats and in tasks, and it never
 * loosens what an administrator blocked.
 */
final class SkillSettingsTest extends TestCase
{
    private const USER = 7;

    private const ADMINISTRATOR_OFF = 'I cannot do that. An administrator has turned this off.';

    /** @var array<int, array<string, string>> owner => setting => value */
    private array $rows = [];

    private ?string $pinned = null;

    private ?\Throwable $failingWrite = null;

    protected function setUp(): void
    {
        $this->rows = [0 => [ToolsConfig::KEY_APPROVALS_ENABLED => '1']];
        $this->pinned = null;
        $this->failingWrite = null;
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

        foreach ([$this->step('email_me', deliversToOwner: true), $this->step('email_me', approved: true)] as $result) {
            self::assertNotNull($result);
            self::assertStringContainsString('switched this skill off', (string) $result->error);
            self::assertTrue($result->isExplainedFailure(), 'the reply carries the sentence, and no second answer replaces it');
        }
        self::assertNull($this->step('calendar_event'), 'a skill that is on runs');
    }

    public function testTheOffCheckOfAStepNeverAsksTheRegistry(): void
    {
        $source = $this->createMock(ToolSourceInterface::class);
        $source->expects(self::never())->method('describe');
        $registry = new ToolRegistry([$source]);
        $this->settings()->choose($this->user(), 'save_to_folder', 'off');

        self::assertStringContainsString('switched this skill off', (string) $this->gate(registry: $registry)->switchedOffRefusal(self::USER, 'skill:save_to_folder', 'en'));
        self::assertNull($this->gate(registry: $registry)->switchedOffRefusal(self::USER, 'skill:calendar_event', 'en'));
        self::assertNull($this->gate(registry: $registry)->switchedOffRefusal(self::USER, 'custom:crm', 'en'));
        self::assertNotNull($this->step('save_to_folder', registry: $registry));
        // A chat step, a mail to the owner and an approved step of a skill that is on: none loads the tools.
        self::assertNull($this->step('calendar_event', registry: $registry));
        self::assertNull($this->step('email_me', deliversToOwner: true, registry: $registry));
        self::assertNull($this->step('calendar_event', ['saved_task' => true], approved: true, registry: $registry));
    }

    public function testASkillSwitchedOffIsNotPlanned(): void
    {
        $catalog = new SkillCatalog(SkillCatalogFactory::runners(), null, $this->choices());
        self::assertStringContainsString('"calendar_event"', $catalog->renderCapabilityList(self::USER));

        $this->settings()->choose($this->user(), 'calendar_event', 'off');

        $list = $catalog->renderCapabilityList(self::USER);
        self::assertStringNotContainsString('"calendar_event"', $list);
        self::assertStringContainsString('"calendar_event"', $catalog->renderCapabilityList(8), 'another account still has it');
        // The planner is told, so the reply can say why nothing was entered.
        self::assertStringContainsString('NOT available: `calendar_event` (calendar entry).', $list);
        self::assertStringContainsString('[Skills](/skills)', $list);
        self::assertStringNotContainsString('Switched off', $catalog->renderCapabilityList(8));
    }

    public function testTheNoteNamesEverySkillThatIsOffAndOnlyWhatTheTurnMayPlan(): void
    {
        $catalog = new SkillCatalog(SkillCatalogFactory::runners(), null, $this->choices());
        self::assertStringNotContainsString('Switched off', $catalog->renderCapabilityList(self::USER));

        $this->settings()->choose($this->user(), 'email_me', 'off');
        $this->settings()->choose($this->user(), 'calendar_event', 'off');

        self::assertStringContainsString('NOT available: `calendar_event` (calendar entry), `email_me` (send mail).', $catalog->renderCapabilityList(self::USER));
        self::assertStringContainsString('NOT available: `email_me` (send mail).', $catalog->renderCapabilityList(self::USER, ['hiddenCapabilities' => ['calendar_event']]));
        self::assertStringNotContainsString('Switched off', $catalog->renderCapabilityList(self::USER, ['allowedCapabilities' => ['chat', 'summarize']]));
    }

    public function testEverySkillAPersonDecidesOnHasANameForThePlanner(): void
    {
        foreach (Capability::cases() as $capability) {
            if (SkillChoices::isSwitchable($capability->value)) {
                self::assertNotNull(SwitchedOffSkillsNote::labelFor($capability->value), $capability->value);
            }
        }
        self::assertStringNotContainsString('"', SwitchedOffSkillsNote::render(['calendar_event']), 'a quoted name is how the list offers a capability');
    }

    public function testAnEarlierAlwaysAllowIsShownForChatsAndDoesNotReachTasks(): void
    {
        $this->rows[self::USER][ToolsConfig::KEY_USER_OVERRIDES] = '{"chat_run":["skill:email_me"]}';

        $mail = $this->row('email_me');
        self::assertSame(['ask', ['ask', 'always', 'off'], true], [$mail['choice'], $mail['choices'], $mail['alwaysInChats']]);
        self::assertFalse($this->row('calendar_event')['alwaysInChats']);
        self::assertSame(PolicyOutcome::Auto, $this->decide('email_me', PolicyContext::Interactive, 'chat_run'));
        self::assertSame(PolicyOutcome::Approve, $this->decide('email_me', PolicyContext::Unattended));
        self::assertArrayNotHasKey(SkillChoices::CONFIG_KEY, $this->rows[self::USER], 'reading the page stores nothing');
    }

    public function testAnEarlierAlwaysAllowIsNotShownWhereItChangesNothing(): void
    {
        $this->rows[self::USER][ToolsConfig::KEY_USER_OVERRIDES] = '{"agent-1":["skill:email_me"],"chat_run":["skill:calendar_event","skill:save_to_folder"]}';
        $this->rows[self::USER][SkillChoices::CONFIG_KEY] = '{"calendar_event":"auto"}';

        self::assertFalse($this->row('email_me')['alwaysInChats'], 'kept for an agent, which no chat reads');
        self::assertFalse($this->row('calendar_event')['alwaysInChats'], 'the choice is "always" already');
        self::assertFalse($this->row('summarize')['alwaysInChats']);
        self::assertTrue($this->row('save_to_folder')['alwaysInChats']);
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';
        self::assertFalse($this->row('save_to_folder')['alwaysInChats'], 'nothing asks while approvals are off');
    }

    public function testAskFirstTakesBackAnEarlierAlwaysAllow(): void
    {
        $this->rows[self::USER][ToolsConfig::KEY_USER_OVERRIDES] = '{"chat_run":["skill:calendar_event","custom:crm"]}';
        self::assertSame(PolicyOutcome::Auto, $this->decide('calendar_event', PolicyContext::Interactive, 'chat_run'));
        self::assertTrue($this->row('calendar_event')['alwaysInChats']);

        $this->settings()->choose($this->user(), 'calendar_event', 'ask');

        self::assertSame(PolicyOutcome::Approve, $this->decide('calendar_event', PolicyContext::Interactive, 'chat_run'));
        self::assertSame(['chat_run' => ['custom:crm']], $this->config()->alwaysAllowed(self::USER));
        self::assertFalse($this->row('calendar_event')['alwaysInChats']);
    }

    public function testAPinnedAskIsNotLoosenedByAnEarlierAlwaysAllow(): void
    {
        $this->rows[self::USER][ToolsConfig::KEY_USER_OVERRIDES] = '{"chat_run":["skill:email_me","skill:calendar_event","custom:crm"]}';
        $this->pinned = '{"email_me":"approve"}';

        self::assertSame(PolicyOutcome::Approve, $this->decide('email_me', PolicyContext::Interactive, 'chat_run'));
        self::assertSame(PolicyOutcome::Approve, $this->decide('calendar_event', PolicyContext::Interactive, 'chat_run'), 'a skill the map leaves out follows the instance default');
        $mail = $this->row('email_me');
        self::assertSame(['ask', [], 'environment', false], [$mail['choice'], $mail['choices'], $mail['lockedBy'], $mail['alwaysInChats']]);
        $custom = new ToolDescriptor('custom:crm', 'CRM', '', [], SideEffect::Write, ToolSource::Custom, 0);
        self::assertSame(PolicyOutcome::Auto, $this->policy()->decide($custom, self::USER, PolicyContext::Interactive, assistantKey: 'chat_run'), 'other tools keep their entry');
        // The entries stay stored and count again when the pin is lifted, but they are not listed as running unasked.
        self::assertSame(['chat_run' => ['skill:email_me', 'skill:calendar_event', 'custom:crm']], $this->config()->alwaysAllowed(self::USER));
        self::assertSame([false, false, true], array_map($this->settings()->earlierAlwaysAllowCounts(...), ['skill:email_me', 'skill:calendar_event', 'custom:crm']));
        $this->pinned = null;
        self::assertSame([true, true, true], array_map($this->settings()->earlierAlwaysAllowCounts(...), ['skill:email_me', 'skill:calendar_event', 'custom:crm']));
        self::assertSame(PolicyOutcome::Auto, $this->decide('email_me', PolicyContext::Interactive, 'chat_run'));
    }

    public function testAPinnedAskStillLetsATaskRunOnItsOwn(): void
    {
        $this->pinned = '{"email_me":"approve"}';

        self::assertSame(PolicyOutcome::Auto, $this->policy()->decide($this->tool('email_me'), self::USER, PolicyContext::Unattended, null, true));
        self::assertSame(PolicyOutcome::Approve, $this->policy()->decide($this->tool('email_me'), self::USER, PolicyContext::Unattended));
    }

    public function testAlwaysAllowOnAnApprovalBecomesTheChoiceForTheSkill(): void
    {
        self::assertTrue($this->settings()->alwaysAllow($this->user(), 'skill:save_to_notion'));
        self::assertFalse($this->settings()->alwaysAllow($this->user(), 'custom:crm'));
        self::assertFalse($this->settings()->alwaysAllow($this->user(), 'skill:share_link'));

        self::assertSame(['save_to_notion' => PolicyOutcome::Auto], $this->choices()->all(self::USER));
    }

    public function testAlwaysAllowOnAnApprovalNeverSwitchesASkillBackOn(): void
    {
        $this->settings()->choose($this->user(), 'calendar_event', 'off');

        self::assertFalse($this->settings()->alwaysAllow($this->user(), 'skill:calendar_event'));
        self::assertSame(['calendar_event' => PolicyOutcome::Block], $this->choices()->all(self::USER));
    }

    public function testAlwaysAllowOnAnApprovalKeepsNothingUnderAPin(): void
    {
        $this->pinned = '{"calendar_event":"approve"}';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertFalse($this->settings(logger: $logger)->alwaysAllow($this->user(), 'skill:calendar_event'));
    }

    public function testAFailingSaveOfAlwaysAllowIsLoggedAndDoesNotStopTheApprovedRun(): void
    {
        $this->failingWrite = new \RuntimeException('database gone');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        self::assertFalse($this->settings(logger: $logger)->alwaysAllow($this->user(), 'skill:calendar_event'));
    }

    public function testAFailingSaveOnTheSkillsPageIsStillAnError(): void
    {
        $this->failingWrite = new \RuntimeException('database gone');

        $this->expectExceptionMessage('database gone');
        $this->settings()->choose($this->user(), 'calendar_event', 'always');
    }

    public function testAnApprovalOfASkillSaysWhereAlwaysAllowHolds(): void
    {
        $row = ['tool' => 'skill:calendar_event', 'canAlwaysAllow' => true];

        self::assertSame($row + ['alwaysAllowScope' => 'skill'], $this->settings()->decorate($row, $this->user()));
        // Decided already: nothing to offer, but the row still says what it was.
        self::assertSame(
            ['tool' => 'skill:calendar_event', 'canAlwaysAllow' => false, 'alwaysAllowScope' => 'skill'],
            $this->settings()->decorate(['tool' => 'skill:calendar_event', 'canAlwaysAllow' => false], $this->user()),
        );
        foreach (['custom:crm', 'mcp:3:create_issue', 'skill:share_link', 'skill:mcp_action'] as $other) {
            self::assertSame(['tool' => $other, 'canAlwaysAllow' => true], $this->settings()->decorate(['tool' => $other, 'canAlwaysAllow' => true], $this->user()));
        }
    }

    public function testAnApprovalOffersAlwaysAllowOnlyWhileItWouldChangeSomething(): void
    {
        $row = ['tool' => 'skill:calendar_event', 'canAlwaysAllow' => true];
        $group = $this->createStub(GroupPolicyProviderInterface::class);
        $group->method('outcomeFor')->willReturn(PolicyOutcome::Approve);
        self::assertFalse($this->settings($group)->decorate($row, $this->user())['canAlwaysAllow'], 'a group asks: the choice is not the person\'s');

        $this->settings()->choose($this->user(), 'calendar_event', 'off');
        self::assertFalse($this->settings()->decorate($row, $this->user())['canAlwaysAllow'], 'a card that outlived the switch does not switch it back on');

        $this->settings()->choose($this->user(), 'calendar_event', 'always');
        self::assertFalse($this->settings()->decorate($row, $this->user())['canAlwaysAllow'], 'it is "always" already');

        $this->rows[self::USER] = [];
        $this->pinned = '{"calendar_event":"approve"}';
        self::assertFalse($this->settings()->decorate($row, $this->user())['canAlwaysAllow'], 'the environment decides');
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

    public function testAnAdministratorsBlockRefusesItWithApprovalsOffAndForAnApprovedCall(): void
    {
        $this->rows[self::USER][SkillChoices::CONFIG_KEY] = '{"calendar_event":"auto"}';
        $this->rows[0][ToolsConfig::KEY_POLICY_WRITE] = 'block';
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';

        foreach ([false, true] as $alreadyApproved) {
            $decision = $this->gate()->inspect(self::USER, 'skill:calendar_event', [], $this->user(), PolicyContext::Interactive, 'chat_run:1', alreadyApproved: $alreadyApproved);
            self::assertSame([PolicyOutcome::Block, self::ADMINISTRATOR_OFF], [$decision['outcome'], $decision['refusal']]);
        }
    }

    public function testAnAdministratorsBlockFailsAChatPlanStepAMailToTheOwnerAndAnApprovedStep(): void
    {
        $this->rows[0][ToolsConfig::KEY_POLICY_WRITE] = 'block';

        $results = [
            $this->step('save_to_folder'),
            $this->step('email_me', ['saved_task' => true, 'saved_task_run_id' => 9], deliversToOwner: true),
            $this->step('calendar_event', ['saved_task' => true, 'saved_task_run_id' => 9], approved: true),
        ];
        foreach ($results as $result) {
            self::assertSame(self::ADMINISTRATOR_OFF, $result?->error);
        }
    }

    public function testAGroupThatBlocksSwitchesTheSkillOffInEveryPath(): void
    {
        $group = $this->createStub(GroupPolicyProviderInterface::class);
        $group->method('outcomeFor')->willReturn(PolicyOutcome::Block);
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';

        $calendar = array_column($this->settings($group)->overview($this->user())['skills'], null, 'skill')['calendar_event'];
        self::assertSame(['off', [], 'administrator'], [$calendar['choice'], $calendar['choices'], $calendar['lockedBy']]);
        self::assertSame(self::ADMINISTRATOR_OFF, $this->gate($group)->inspect(self::USER, 'skill:calendar_event', [], $this->user(), PolicyContext::Interactive, 'chat_run:1')['refusal']);
        self::assertSame(self::ADMINISTRATOR_OFF, $this->step('calendar_event', group: $group)?->error);
    }

    public function testABlockThatIsNotThePersonsOwnIsNotCalledTheirs(): void
    {
        $this->settings()->choose($this->user(), 'calendar_event', 'off');
        $this->rows[0][ToolsConfig::KEY_POLICY_WRITE] = 'block';
        self::assertSame(self::ADMINISTRATOR_OFF, $this->gate()->switchedOffRefusal(self::USER, 'skill:calendar_event', 'en'), 'the administrator is named before the owner');

        $this->rows = [0 => [ToolsConfig::KEY_APPROVALS_ENABLED => '1']];
        $this->pinned = '{"calendar_event":"block"}';
        self::assertSame(self::ADMINISTRATOR_OFF, $this->gate()->switchedOffRefusal(self::USER, 'skill:calendar_event', 'en'), 'the page shows a pinned row as locked');
    }

    public function testOtherToolsKeepTheRuleOfTheApprovalsFlag(): void
    {
        $this->rows[0][ToolsConfig::KEY_POLICY_WRITE] = 'block';
        $this->rows[0][ToolsConfig::KEY_APPROVALS_ENABLED] = '0';

        self::assertSame(PolicyOutcome::Auto, $this->gate()->inspect(self::USER, 'skill:mcp_action', [], $this->user(), PolicyContext::Interactive, 'chat_run:1')['outcome']);
        self::assertNull($this->gate()->switchedOffRefusal(self::USER, 'skill:mcp_action', 'en'));
        self::assertNull($this->gate()->switchedOffRefusal(self::USER, 'custom:crm', 'en'));
    }

    public function testThePageShowsWhatTheGateDoesInEveryCombination(): void
    {
        $shown = ['off' => PolicyOutcome::Block, 'ask' => PolicyOutcome::Approve, 'always' => PolicyOutcome::Auto];
        foreach (['1', '0'] as $approvals) {
            foreach (['auto', 'approve', 'block'] as $default) {
                foreach ([null, PolicyOutcome::Approve, PolicyOutcome::Block] as $groupSays) {
                    foreach ([null, 'auto', 'approve', 'block'] as $own) {
                        $this->rows = [0 => [ToolsConfig::KEY_APPROVALS_ENABLED => $approvals, ToolsConfig::KEY_POLICY_WRITE => $default]];
                        if (null !== $own) {
                            $this->rows[self::USER][SkillChoices::CONFIG_KEY] = json_encode(['save_to_folder' => $own], \JSON_THROW_ON_ERROR);
                        }
                        $group = $this->createStub(GroupPolicyProviderInterface::class);
                        $group->method('outcomeFor')->willReturn($groupSays);
                        $case = sprintf('approvals %s, default %s, group %s, own %s', $approvals, $default, $groupSays->value ?? 'none', $own ?? 'none');

                        $choice = array_column($this->settings($group)->overview($this->user())['skills'], null, 'skill')['save_to_folder']['choice'];
                        $decision = $this->gate($group)->inspect(self::USER, 'skill:save_to_folder', [], $this->user(), PolicyContext::Interactive, 'chat_run:1');

                        self::assertSame($shown[$choice], $decision['outcome'], $case);
                        // A chat that runs as a plan cannot ask, so only "off" is compared there.
                        self::assertSame('off' === $choice, null !== $this->step('save_to_folder', group: $group), $case);
                    }
                }
            }
        }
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
     * @return array{skill: string, choice: string|null, choices: list<string>, lockedBy: string|null, alwaysInChats: bool}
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

    private function settings(?GroupPolicyProviderInterface $group = null, ?LoggerInterface $logger = null): SkillSettings
    {
        return new SkillSettings(SkillCatalogFactory::real(), $this->choices(), $this->policy($group), $this->config(), $logger ?? new NullLogger());
    }

    private function gate(?GroupPolicyProviderInterface $group = null, ?ToolRegistry $registry = null): ToolExecutionGate
    {
        if (null === $registry) {
            $registry = $this->createStub(ToolRegistry::class);
            $registry->method('get')->willReturnCallback(fn (int $userId, string $name): ?ToolDescriptor => str_starts_with($name, 'skill:') ? $this->tool(substr($name, 6)) : null);
        }

        return new ToolExecutionGate($this->config(), $registry, $this->policy($group), $this->createStub(ApprovalService::class), ApprovalsTranslator::create());
    }

    /**
     * The gate of one step of a plan: a chat step, or a step of a Saved Task
     * when the options say so.
     *
     * @param array<string, mixed> $options
     */
    private function step(
        string $capability,
        array $options = [],
        bool $approved = false,
        bool $deliversToOwner = false,
        ?GroupPolicyProviderInterface $group = null,
        ?ToolRegistry $registry = null,
    ): ?NodeResult {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->user());
        $message = $this->createStub(Message::class);
        $message->method('getUserId')->willReturn(self::USER);
        $context = new NodeContext($message, [], self::USER, [], $options);
        if ($approved) {
            $context->markApproved('n1');
        }

        return (new StepApprovalGate($this->gate($group, $registry), $users))->consult(
            $context,
            new TaskNode('n1', Capability::from($capability)),
            SkillToolSource::nameFor(Capability::from($capability)),
            [],
            deliversToOwner: $deliversToOwner,
        );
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
            if (null !== $this->failingWrite) {
                throw $this->failingWrite;
            }
            $this->rows[$owner][$setting] = $value;

            return new Config();
        });

        return $repository;
    }
}
