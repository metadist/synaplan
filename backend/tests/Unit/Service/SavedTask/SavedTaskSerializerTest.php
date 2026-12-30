<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Service\SavedTask\Graph\SavedTaskSummary;
use App\Service\SavedTask\SavedTaskSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class SavedTaskSerializerTest extends TestCase
{
    private PromptRepository&MockObject $prompts;
    private AgentRepository&Stub $agents;
    private SavedTaskSerializer $serializer;

    protected function setUp(): void
    {
        $this->prompts = $this->createMock(PromptRepository::class);
        $this->agents = $this->createStub(AgentRepository::class);
        $this->serializer = new SavedTaskSerializer(new SavedTaskSummary(), $this->prompts, $this->agents);
    }

    public function testTaskIncludesTheStartOfTheInstruction(): void
    {
        $this->prompts->method('find')->willReturn(
            $this->prompt('Erstelle ein realistisches Bild einer Katze, weiches natürliches Licht, scharfe Details'),
        );

        $data = $this->serializer->task(new SavedTask(1, 12, 'Katzenbild'));

        self::assertSame(
            'Erstelle ein realistisches Bild einer Katze, weiches natürli…',
            $data['instructionPreview'],
        );
    }

    public function testAnAgentsScheduleShowsWhatItIsAskedNotWhoTheAgentIs(): void
    {
        $this->prompts->method('find')->willReturn($this->prompt('You are a friendly news editor.'));
        $task = new SavedTask(1, 12, 'Morning news');
        $task->setGraph(['version' => 1, 'instruction' => 'Mail me the open-source news.', 'nodes' => []]);

        self::assertSame('Mail me the open-source news.', $this->serializer->task($task)['instructionPreview']);
    }

    #[DataProvider('agentsOfATask')]
    public function testATaskSaysHowItsAgentIsStopped(?string $agentStatus, ?string $expected): void
    {
        // The agent is looked up as the scheduler finds it: on the task's prompt, of the task's owner.
        $this->agents->method('findByPromptIdAndOwner')->willReturnCallback(
            static fn (int $promptId, int $ownerId): ?Agent => 12 === $promptId && 1 === $ownerId && null !== $agentStatus
                ? (new Agent(1, 12, 'briefing', 'Briefing', []))->setStatus($agentStatus)
                : null,
        );
        $task = new SavedTask(1, 12, 'Briefing');

        $data = $this->serializer->task($task);

        self::assertSame($expected, $data['stoppedAgent']);
        self::assertTrue($data['enabled'], 'a stopped agent does not turn its task off');
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function agentsOfATask(): iterable
    {
        yield 'paused' => [Agent::STATUS_PAUSED, 'paused'];
        yield 'archived' => [Agent::STATUS_ARCHIVED, 'archived'];
        yield 'published' => [Agent::STATUS_PUBLISHED, null];
        yield 'draft' => [Agent::STATUS_DRAFT, null];
        yield 'no agent' => [null, null];
    }

    public function testShortInstructionIsNotTruncated(): void
    {
        $this->prompts->method('find')->willReturn($this->prompt("Summarize   my\ninbox"));

        $data = $this->serializer->task(new SavedTask(1, 12, 'Inbox'));

        self::assertSame('Summarize my inbox', $data['instructionPreview']);
    }

    public function testWebhookTriggerNeverExposesTheHmacSecret(): void
    {
        $this->prompts->method('find')->willReturn(null);
        $task = new SavedTask(1, 12, 'From n8n');
        $task->setTrigger(SavedTask::TRIGGER_WEBHOOK, [
            'token' => 'public-token',
            'hmacSecret' => 'super-secret',
        ]);

        $data = $this->serializer->task($task);
        $config = $data['triggerConfig'];

        self::assertIsArray($config);
        self::assertSame('public-token', $config['token']);
        self::assertTrue($config['hmacConfigured']);
        self::assertArrayNotHasKey('hmacSecret', $config);
        self::assertArrayNotHasKey('webhookSecret', $data);
    }

    public function testFreshHmacSecretIsRevealedOnlyWhenAskedFor(): void
    {
        $this->prompts->method('find')->willReturn(null);
        $task = new SavedTask(1, 12, 'From n8n');
        $task->setTrigger(SavedTask::TRIGGER_WEBHOOK, [
            'token' => 'public-token',
            'hmacSecret' => 'super-secret',
        ]);

        $revealed = $this->serializer->task($task, 'super-secret');

        self::assertSame('super-secret', $revealed['webhookSecret']);
        self::assertArrayNotHasKey('hmacSecret', $revealed['triggerConfig']);
        self::assertArrayNotHasKey('webhookSecret', $this->serializer->task($task));
    }

    public function testAnEmptyTriggerConfigStoredEarlierGoesOutAsNull(): void
    {
        $this->prompts->method('find')->willReturn(null);
        $task = new SavedTask(1, 12, 'Briefing');
        (new \ReflectionProperty(SavedTask::class, 'triggerConfig'))->setValue($task, []);

        self::assertNull($this->serializer->task($task)['triggerConfig']);
    }

    public function testOutboundStepSecretsNeverLeaveTheServer(): void
    {
        $this->prompts->method('find')->willReturn(null);
        $task = new SavedTask(1, 12, 'Outbound');
        $task->setGraph(['version' => 1, 'trigger' => ['type' => 'manual'], 'nodes' => [
            ['id' => 'n1', 'capability' => 'outbound_webhook', 'depends_on' => [], 'params' => ['url' => 'https://hooks.example/in', 'secret' => 'shh']],
            ['id' => 'n2', 'capability' => 'outbound_webhook', 'depends_on' => [], 'params' => ['url' => 'https://hooks.example/open']],
            ['id' => 'n3', 'capability' => 'chat', 'depends_on' => [], 'params' => ['secret' => 'not-an-outbound-step']],
        ]]);

        $graph = $this->serializer->task($task)['graph'];

        self::assertIsArray($graph);
        self::assertSame(['url' => 'https://hooks.example/in', 'secretConfigured' => true], $graph['nodes'][0]['params']);
        self::assertSame(['url' => 'https://hooks.example/open', 'secretConfigured' => false], $graph['nodes'][1]['params']);
        self::assertSame(['secret' => 'not-an-outbound-step'], $graph['nodes'][2]['params']);
        self::assertStringNotContainsString('shh', json_encode($graph, \JSON_THROW_ON_ERROR));
    }

    public function testMissingPromptYieldsNullPreview(): void
    {
        $this->prompts->method('find')->willReturn(null);

        $data = $this->serializer->task(new SavedTask(1, 999, 'Orphan'));

        self::assertNull($data['instructionPreview']);
    }

    private function prompt(string $text): Prompt
    {
        $prompt = new Prompt();
        $prompt->setPrompt($text);

        return $prompt;
    }
}
