<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\Message;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentPinResolver;
use App\Service\Agent\Exception\AgentArchivedException;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Capability\TopicIntentRule;
use App\Service\Message\MessageClassifier;
use App\Service\Message\Processing\TurnClassificationResolver;
use App\Service\Message\Processing\TurnStatus;
use App\Service\ModelConfigService;
use App\Service\Prompt\PromptService;
use App\Service\Runtime\RuntimeProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A turn on an assistant's own fixed prompt skips the classifier, which is
 * where a pinned turn gets its profile. It gets the profile with the pin, so
 * the steps of an assistant's schedule run as the assistant from the first
 * one (#4095). Every other fixed-prompt turn stays as it was.
 */
final class FixedPromptAgentProfileTest extends TestCase
{
    private const AGENT_ID = 4;

    private AgentPinResolver&Stub $pins;
    private bool $agentsEnabled = true;

    protected function setUp(): void
    {
        $this->pins = $this->createStub(AgentPinResolver::class);
    }

    public function testTheAssistantsOwnFixedPromptBringsItsProfile(): void
    {
        $profile = self::profile('agent:reporter');
        $this->pins->method('resolve')->willReturn($profile);

        $options = $this->resolver()->pinAgent(self::request(), ['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID]);
        $classification = $this->resolver()->fixedPromptForBufferedTurn(self::request(), $options, self::turnStatus());

        self::assertSame($profile, $options['runtime_profile']);
        self::assertSame($profile, $classification['runtime_profile']);
        self::assertSame(self::AGENT_ID, $classification['agent_id']);
        self::assertSame(8, $classification['agent_version_id']);
        self::assertSame(12, $classification['prompt_id']);
        self::assertSame(31, $classification['model_id']);
        // The prompt still answers: the topic and the source are the fixed prompt's.
        self::assertSame('agent:reporter', $classification['topic']);
        self::assertSame('api', $classification['source']);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('turnsThatAskNoProfile')]
    public function testOtherTurnsAskForNoProfile(array $options, bool $agentsEnabled, bool $keepsThePin): void
    {
        $this->agentsEnabled = $agentsEnabled;
        $pins = $this->createMock(AgentPinResolver::class);
        $pins->expects(self::never())->method('resolve');

        $pinned = $this->resolver($pins)->pinAgent(self::request(), $options);

        self::assertArrayNotHasKey('runtime_profile', $pinned);
        self::assertSame($keepsThePin, isset($pinned['agentId']));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: bool, 2: bool}>
     */
    public static function turnsThatAskNoProfile(): iterable
    {
        yield 'a Task Prompt that is not an assistant\'s owns the turn' => [['fixed_task_prompt' => 'support', 'agentId' => self::AGENT_ID], true, false];
        yield 'agents are turned off for the account' => [['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID], false, false];
        yield 'a pinned chat: the classifier resolves the profile' => [['agentId' => self::AGENT_ID], true, true];
        yield 'a fixed prompt without a pin' => [['fixed_task_prompt' => 'agent:reporter'], true, false];
    }

    public function testAPinThatNamesAnotherAssistantBringsNoProfile(): void
    {
        $this->pins->method('resolve')->willReturn(self::profile('agent:translator'));

        $options = $this->resolver()->pinAgent(self::request(), ['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID]);
        $classification = $this->resolver()->fixedPromptForBufferedTurn(self::request(), $options, self::turnStatus());

        self::assertArrayNotHasKey('runtime_profile', $options);
        self::assertArrayNotHasKey('runtime_profile', $classification);
        self::assertArrayNotHasKey('agent_id', $classification);
        self::assertSame('agent:reporter', $classification['topic']);
    }

    public function testAnAccountWithoutAProfileForThePinAnswersFromThePrompt(): void
    {
        $this->pins->method('resolve')->willReturn(null);

        $options = $this->resolver()->pinAgent(self::request(), ['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID]);

        self::assertArrayNotHasKey('runtime_profile', $options);
        self::assertSame(self::AGENT_ID, $options['agentId']);
    }

    public function testAnAssistantThatCannotActStopsTheTurnLikeAnyPinnedTurn(): void
    {
        $this->pins->method('resolve')->willThrowException(AgentArchivedException::forId(self::AGENT_ID));

        $this->expectException(AgentArchivedException::class);

        $this->resolver()->pinAgent(self::request(), ['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID]);
    }

    public function testAFixedPromptTurnWithoutAPinCarriesNoProfileEvenWhenTheOptionsHoldOne(): void
    {
        $classification = $this->resolver()->fixedPromptForBufferedTurn(
            self::request(),
            ['fixed_task_prompt' => 'support', 'runtime_profile' => self::profile('agent:reporter')],
            self::turnStatus(),
        );

        self::assertArrayNotHasKey('runtime_profile', $classification);
        self::assertArrayNotHasKey('model_id', $classification);
    }

    private function resolver(?AgentPinResolver $pins = null): TurnClassificationResolver
    {
        $agents = $this->createStub(AgentConfig::class);
        $agents->method('isEnabled')->willReturn($this->agentsEnabled);

        return new TurnClassificationResolver(
            $this->createStub(MessageClassifier::class),
            $this->createStub(ModelConfigService::class),
            $agents,
            $this->createStub(PromptService::class),
            new TopicIntentRule(new SystemCapabilityRegistry()),
            new NullLogger(),
            $pins ?? $this->pins,
        );
    }

    private static function request(): Message
    {
        $request = new Message();
        $request->setUserId(9);
        $request->setLanguage('en');
        $request->setText('Send the morning report');

        return $request;
    }

    private static function turnStatus(): TurnStatus
    {
        return new TurnStatus(null, new NullLogger());
    }

    private static function profile(string $topic): RuntimeProfile
    {
        return new RuntimeProfile(
            promptId: 12,
            promptTopic: $topic,
            systemPrompt: 'Start every answer with the word REPORT.',
            modelIds: ['chat' => 31],
            ragScopes: [],
            toolFlags: ['tool_internet' => false],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: self::AGENT_ID,
            agentVersionId: 8,
        );
    }
}
