<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\AI\Provider\TestDescribedAgent;
use App\Entity\Agent;
use App\Entity\InboundEmailHandler;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\Describe\AgentDescriber;
use App\Service\Agent\Describe\DescribedAgent;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\RateLimitService;
use App\Service\SavedTask\SavedTaskConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AgentDescribeControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ConfigRepository $config;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->config = static::getContainer()->get(ConfigRepository::class);
        $this->config->setValue(0, AgentConfig::CONFIG_GROUP, AgentConfig::KEY_ENABLED, '1');
        $this->config->setValue(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
    }

    public function testTheMorningNewsBecomeADraftThatMailsAtSeven(): void
    {
        $user = $this->createUser();

        $answer = $this->describe($user, ['text' => 'Every morning at 7, mail me the open-source news.', 'timezone' => 'Europe/Berlin']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $answer['openPoints']);
        $agent = $this->agent($answer);
        self::assertSame($user->getId(), $agent->getOwnerId());
        self::assertSame(Agent::STATUS_DRAFT, $agent->getStatus());
        self::assertSame('Test news agent', $agent->getName());
        self::assertSame('Collects what was asked for.', $agent->getDescription());
        $prompt = $this->em->find(Prompt::class, $agent->getPromptId());
        self::assertStringStartsWith('You collect news.', (string) $prompt?->getPrompt());
        $draft = $agent->getDraft();
        self::assertSame(['', []], [$draft['behaviour']['greeting'], $draft['behaviour']['starterPrompts']], 'Nobody opens a chat to start it.');
        self::assertSame([], $draft['triggers']['events']);
        $schedule = $draft['triggers']['schedules'][0];
        self::assertSame(
            ['Test news agent', '0 7 * * *', 'Europe/Berlin', 'Collect the news of the last 24 hours.', 'email', true],
            [$schedule['name'], $schedule['cron'], $schedule['tz'], $schedule['instruction'], $schedule['delivery'], $schedule['enabled']],
        );
        self::assertSame([], $this->em->getRepository(SavedTask::class)->findBy(['ownerId' => $user->getId()]), 'Nothing runs before the agent is activated.');
    }

    public function testAnAgentThatAnswersInTheChatOpensItWithAGreeting(): void
    {
        $answer = $this->describe($this->createUser(), ['text' => 'Explain the news I paste']);

        self::assertSame([], $answer['openPoints']);
        $draft = $this->agent($answer)->getDraft();
        self::assertSame('Hi, I collect your news.', $draft['behaviour']['greeting']);
        self::assertSame(['What is new today?'], $draft['behaviour']['starterPrompts']);
        self::assertSame(['events' => [], 'schedules' => []], $draft['triggers']);
    }

    public function testAnUnknownZoneFallsBackToTheAccount(): void
    {
        $user = $this->createUser();
        $user->setUserDetails(['timezone' => 'America/New_York']);
        $this->em->flush();

        $answer = $this->describe($user, ['text' => 'News every day at 9', 'timezone' => 'Mars/Olympus']);

        self::assertSame('America/New_York', $this->agent($answer)->getDraft()['triggers']['schedules'][0]['tz']);
    }

    public function testADescriptionNobodyCouldReadIsKeptAsTheInstructions(): void
    {
        $text = 'Check contracts at 7 '.TestDescribedAgent::MARKER;

        $answer = $this->describe($this->createUser(), ['text' => $text]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([DescribedAgent::AS_TYPED], $answer['openPoints']);
        $agent = $this->agent($answer);
        self::assertSame($text, $this->em->find(Prompt::class, $agent->getPromptId())?->getPrompt());
        self::assertSame([], $agent->getDraft()['triggers']['schedules']);
    }

    public function testWithoutTasksNothingIsPromised(): void
    {
        $this->config->setValue(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '0');

        $answer = $this->describe($this->createUser(), ['text' => 'News every day at 9']);

        self::assertSame([DescribedAgent::NO_SCHEDULES], $answer['openPoints']);
        self::assertSame([], $this->agent($answer)->getDraft()['triggers']['schedules']);
    }

    public function testAMailAgentTakesTheOneMailboxThereIs(): void
    {
        $user = $this->createUser();
        $text = ['text' => 'When a mail arrives with an invoice from Ada, name the amount.'];

        $without = $this->describe($user, $text);
        self::assertSame([DescribedAgent::CONNECT_MAILBOX, DescribedAgent::ADD_SENDER], $without['openPoints']);
        self::assertSame([], $this->agent($without)->getDraft()['triggers']['events']);
        self::assertSame(
            ['instruction' => 'Collect the news of the last 24 hours.', 'from' => [], 'contains' => ['invoice']],
            $without['mail'],
            'The form for the mailbox is filled in with it.',
        );

        $mailbox = $this->mailbox($user);
        $one = $this->describe($user, $text);
        self::assertSame([DescribedAgent::ADD_SENDER], $one['openPoints'], 'Ada has no address a filter could match.');
        $event = $this->agent($one)->getDraft()['triggers']['events'][0];
        self::assertSame($user->getId().':'.$mailbox->getId(), $event['mailbox']);
        self::assertSame(['from' => [], 'contains' => ['invoice'], 'match' => 'any'], $event['rule']);
        self::assertSame('Collect the news of the last 24 hours.', $event['instruction']);
        self::assertNull($one['mail']);

        $this->mailbox($user);
        $two = $this->describe($user, $text);
        self::assertSame([DescribedAgent::CHOOSE_MAILBOX, DescribedAgent::ADD_SENDER], $two['openPoints']);

        $wanted = $this->describe($user, ['text' => 'When a mail arrives with an invoice from Ada, mail me the amount.']);
        self::assertSame([DescribedAgent::CHOOSE_MAILBOX, DescribedAgent::ADD_SENDER, DescribedAgent::RESULT_IN_CHAT], $wanted['openPoints'], 'What a mail starts answers in a chat, and that is not what was asked for.');
    }

    public function testADescriptionCountsAsAMessageAndNoneLeftIsSaid(): void
    {
        $this->config->setValue(0, PlanLimitEnforcement::CONFIG_GROUP, PlanLimitEnforcement::KEY_WITHOUT_BILLING, '1');
        $user = $this->createUser();
        $rates = static::getContainer()->get(RateLimitService::class);
        $before = $rates->checkLimit($user, 'MESSAGES');
        self::assertTrue($before['allowed']);

        $this->describe($user, ['text' => 'News every day at 9']);
        $rates = static::getContainer()->get(RateLimitService::class);
        self::assertSame($before['used'] + 1, $rates->checkLimit($user, 'MESSAGES')['used']);

        for ($left = $rates->checkLimit($user, 'MESSAGES')['remaining']; $left > 0; --$left) {
            $rates->recordUsage($user, 'MESSAGES');
        }
        $answer = $this->describe($user, ['text' => 'News every day at 9']);

        self::assertSame([DescribedAgent::ALLOWANCE_USED], $answer['openPoints']);
        self::assertSame('News every day at 9', $this->em->find(Prompt::class, $this->agent($answer)->getPromptId())?->getPrompt());
    }

    public function testAScriptIsSlowedDown(): void
    {
        $user = $this->createUser();
        for ($i = 0; $i < 10; ++$i) {
            $this->describe($user, ['text' => ' ']);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        }
        $this->describe($user, ['text' => 'News']);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $this->describe($this->createUser(), ['text' => 'News']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testATextIsNeededAndHasALimit(): void
    {
        $user = $this->createUser();

        $this->describe($user, ['text' => '  ']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->describe($user, ['text' => ['a']]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->describe($user, ['text' => str_repeat('x', AgentDescriber::TEXT_MAX + 1)]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame([], $this->em->getRepository(Agent::class)->findBy(['ownerId' => $user->getId()]));
    }

    public function testItIsThereOnlyWithAgentsAndForSomebodySignedIn(): void
    {
        $this->client->request('POST', '/api/v1/agents/describe', server: ['CONTENT_TYPE' => 'application/json'], content: '{"text":"News"}');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->config->setValue(0, AgentConfig::CONFIG_GROUP, AgentConfig::KEY_ENABLED, '0');
        $this->describe($this->createUser(), ['text' => 'News']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function describe(User $user, array $body): array
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('POST', '/api/v1/agents/describe', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function agent(array $answer): Agent
    {
        $agent = $this->em->find(Agent::class, $answer['agentId'] ?? 0);
        self::assertInstanceOf(Agent::class, $agent);

        return $agent;
    }

    private function mailbox(User $user): InboundEmailHandler
    {
        $mailbox = new InboundEmailHandler();
        $mailbox->setUserId((int) $user->getId());
        $mailbox->setName('Office');
        $mailbox->setMailServer('mail.example.org');
        $mailbox->setPort(993);
        $mailbox->setUsername('office@example.org');
        $mailbox->setPassword('not-a-password');
        $mailbox->setStatus('active');
        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }

    private function createUser(): User
    {
        $user = (new User())
            ->setMail(sprintf('agent-describe-%s@synaplan.internal', bin2hex(random_bytes(4))))
            ->setType('WEB')
            ->setProviderId('agent-describe-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
