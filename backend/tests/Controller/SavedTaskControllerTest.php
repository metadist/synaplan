<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Agent;
use App\Entity\File;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Entity\SavedTask;
use App\Entity\Share;
use App\Entity\User;
use App\Entity\Widget;
use App\Repository\ConfigRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\AssistantKind;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class SavedTaskControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testOwnerCanDeleteTaskAndRuns(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-del-owner@synaplan.internal');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-del', 'Delete Me');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Delete Me');
        $taskId = $task->getId();
        self::assertNotNull($taskId);
        $this->authenticateClient($this->client, $owner);

        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$taskId);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertTrue($this->json()['success'] ?? false);
        $this->em->clear();
        self::assertNull($this->em->find(SavedTask::class, $taskId));
    }

    /** "Schedule this" makes a topic for the task; nobody chose to have it, so it goes with the task. */
    public function testTheTopicMadeForATaskGoesWithIt(): void
    {
        [$owner, $prompt] = $this->scheduledFromChat('task-topic-gone', 'saved-1766990000001');
        $meta = (new PromptMeta())->setPrompt($prompt)->setPromptId((int) $prompt->getId())->setMetaKey('tool_files')->setMetaValue('1');
        $this->em->persist($meta);
        $promptId = (int) $prompt->getId();
        $task = $this->createTask((int) $owner->getId(), $promptId, 'Weekly weather');

        self::assertFalse($this->topicStaysAfterDeleting($owner, $task, $prompt));
        self::assertSame([], $this->em->getRepository(PromptMeta::class)->findBy(['promptId' => $promptId]));
    }

    public function testTheLastCopyInAnotherAccountLeavesTheTopicToItsOwner(): void
    {
        [, $prompt] = $this->scheduledFromChat('task-topic-lender', 'saved-1766990000009');
        $member = $this->createUser('task-topic-borrower@synaplan.internal');
        $copy = $this->createTask((int) $member->getId(), (int) $prompt->getId(), 'My copy');

        self::assertTrue($this->topicStaysAfterDeleting($member, $copy, $prompt));
    }

    /** @param \Closure(self, User, Prompt): void $use */
    #[DataProvider('topicsInUse')]
    public function testATopicThatIsUsedOtherwiseStays(string $name, string $topic, \Closure $use): void
    {
        [$owner, $prompt] = $this->scheduledFromChat($name, $topic);
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Weekly weather');
        $use($this, $owner, $prompt);
        $this->em->flush();

        self::assertTrue($this->topicStaysAfterDeleting($owner, $task, $prompt));
    }

    /** @return iterable<string, array{string, string, \Closure(self, User, Prompt): void}> */
    public static function topicsInUse(): iterable
    {
        yield 'one the person made' => ['task-topic-own', 'saved-recipes', static function (): void {}];
        yield 'one the person edited' => ['task-topic-edited', 'saved-1766990000005', static function (self $test, User $owner, Prompt $prompt): void {
            $test->em->persist((new PromptMeta())->setPrompt($prompt)->setPromptId((int) $prompt->getId())->setMetaKey('aiModel')->setMetaValue('0'));
        }];
        yield 'one a step of another task names' => ['task-topic-step', 'saved-1766990000006', static function (self $test, User $owner, Prompt $prompt): void {
            $other = $test->createPrompt((int) $owner->getId(), 'task-topic-step-other', 'Other');
            $test->createTask((int) $owner->getId(), (int) $other->getId(), 'Other')->setGraph(['nodes' => [['id' => 'n1', 'capability' => 'chat', 'params' => ['topic_id' => $prompt->getTopic()]]]]);
        }];
        yield 'one an agent answers with' => ['task-topic-agent', 'saved-1766990000007', static function (self $test, User $owner, Prompt $prompt): void {
            $test->em->persist(new Agent((int) $owner->getId(), (int) $prompt->getId(), 'weather-'.uniqid(), 'Weather', []));
        }];
        yield 'one a widget answers with' => ['task-topic-widget', 'saved-1766990000008', static function (self $test, User $owner, Prompt $prompt): void {
            $widget = new Widget();
            $widget->setOwnerId((int) $owner->getId());
            $widget->setOwner($owner);
            $widget->setName('Weather');
            $widget->setTaskPromptTopic($prompt->getTopic());
            $test->em->persist($widget);
        }];
        yield 'one a task of another account runs on' => ['task-topic-copied', 'saved-1766990000002', static function (self $test, User $owner, Prompt $prompt): void {
            $member = $test->createUser('task-topic-copied-member@synaplan.internal');
            $test->createTask((int) $member->getId(), (int) $prompt->getId(), 'My copy');
        }];
        yield 'one that is shared' => ['task-topic-shared', 'saved-1766990000003', static function (self $test, User $owner, Prompt $prompt): void {
            $member = $test->createUser('task-topic-shared-member@synaplan.internal');
            $test->em->persist((new Share())->setResourceKind(AssistantKind::KEY)->setResourceId((string) $prompt->getId())->setSubjectType(Share::SUBJECT_USER)->setSubjectId((int) $member->getId())->setPermission(Permission::Use->value)->setGrantedBy((int) $owner->getId()));
        }];
        yield 'one with files' => ['task-topic-files', 'saved-1766990000004', static function (self $test, User $owner, Prompt $prompt): void {
            $file = (new File())->setUserId((int) $owner->getId())->setFilePath('')->setFileType('txt')->setFileName('prices.txt')->setFileSize(1)->setFileMime('text/plain')->setGroupKey(AssistantKind::knowledgeFolder($prompt->getTopic()));
            $test->em->persist($file);
        }];
    }

    public function testForeignTaskDeleteIs404(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-del-priv-owner@synaplan.internal');
        $other = $this->createUser('task-del-priv-other@synaplan.internal');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-del-priv', 'Private delete');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Private delete');
        $this->authenticateClient($this->client, $other);

        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$task->getId());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->em->clear();
        self::assertInstanceOf(SavedTask::class, $this->em->find(SavedTask::class, $task->getId()));
    }

    public function testForeignTaskIs404(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-priv-owner@synaplan.internal');
        $other = $this->createUser('task-priv-other@synaplan.internal');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-priv', 'Task Priv');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Private task');
        $this->authenticateClient($this->client, $other);

        $this->client->request('GET', '/api/v1/saved-tasks/'.$task->getId().'/runs');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAdminCannotSeeForeignRuns(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-c8-owner@synaplan.internal');
        $admin = $this->createAdmin('task-c8-admin@synaplan.internal');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-c8', 'Task C8');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'C8 task');
        $this->authenticateClient($this->client, $admin);

        $this->client->request('GET', '/api/v1/saved-tasks/'.$task->getId().'/runs');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testCopyCreatesPausedOwnedTask(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-copy-owner@synaplan.internal');
        $member = $this->createUser('task-copy-member@synaplan.internal');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-copy-asst', 'Copy Assistant');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Weekly report');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'daily', 'at' => '07:00']);
        $task->setAllowUnattended(true);
        $this->em->flush();

        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/shares', [
            'kind' => 'saved_task',
            'resource' => (string) $task->getId(),
            'subjectType' => 'user',
            'subjectId' => (int) $member->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson('/api/v1/shares', [
            'kind' => 'assistant',
            'resource' => (string) $prompt->getId(),
            'subjectType' => 'user',
            'subjectId' => (int) $member->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->authenticateClient($this->client, $member);
        $this->client->request('POST', '/api/v1/saved-tasks/'.$task->getId().'/copy');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $body = $this->json();
        $copy = $body['task'];
        self::assertNotSame($task->getId(), $copy['id']);
        self::assertSame('schedule', $copy['triggerType']);
        self::assertFalse($copy['enabled']);
        self::assertFalse($copy['allowUnattended']);
        self::assertNull($copy['chatId']);
        self::assertSame((int) $prompt->getId(), $copy['promptId']);
        self::assertSame([], $body['checklist']);
    }

    public function testCopyWithoutAssistantAccessReturnsChecklist(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-409-owner@synaplan.internal');
        $member = $this->createUser('task-409-member@synaplan.internal');
        $this->createPrompt((int) $member->getId(), 'task-409-mine', 'My Assistant');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-409-asst', 'Hidden Assistant');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Needs assistant');

        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/shares', [
            'kind' => 'saved_task',
            'resource' => (string) $task->getId(),
            'subjectType' => 'user',
            'subjectId' => (int) $member->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->authenticateClient($this->client, $member);
        $this->client->request('POST', '/api/v1/saved-tasks/'.$task->getId().'/copy');

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $body = $this->json();
        self::assertFalse($body['task']['enabled']);
        self::assertContains('needsAssistant', array_column($body['checklist'], 'code'));
    }

    /**
     * A task that no longer passes the checks of a save: its schedule would
     * send on its own, "runs on its own" is not confirmed, and approvals are
     * off for its owner by now. Stopping it is never refused (#4131).
     */
    public function testATaskThatCanNoLongerBeSavedCanStillBeTurnedOff(): void
    {
        $task = $this->taskThatCanNoLongerBeSaved('task-off-broken@synaplan.internal');

        $this->patchJson('/api/v1/saved-tasks/'.$task->getId(), ['enabled' => false]);

        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->json()['task']['enabled']);
        $this->em->clear();
        self::assertFalse($this->em->find(SavedTask::class, $task->getId())?->isEnabled(), 'The task is still turned on.');
    }

    public function testTurningSuchATaskOnIsRefusedWithTheReason(): void
    {
        $task = $this->taskThatCanNoLongerBeSaved('task-on-broken@synaplan.internal');
        $task->setEnabled(false);
        $this->em->flush();

        $this->patchJson('/api/v1/saved-tasks/'.$task->getId(), ['enabled' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('runs on its own', (string) $this->json()['error']);
        $this->em->clear();
        self::assertFalse($this->em->find(SavedTask::class, $task->getId())?->isEnabled(), 'A refused change turned the task on.');
    }

    public function testAStoppedTaskCanBeRenamedWhateverItBroke(): void
    {
        $task = $this->taskThatCanNoLongerBeSaved('task-rename-broken@synaplan.internal');
        $task->setEnabled(false);
        $this->em->flush();

        $this->patchJson('/api/v1/saved-tasks/'.$task->getId(), ['name' => 'Send the weekly report']);

        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('Send the weekly report', $this->json()['task']['name']);
    }

    public function testResumingSuchATaskIsRefusedWithTheReasonNotWithAServerError(): void
    {
        $task = $this->taskThatCanNoLongerBeSaved('task-resume-broken@synaplan.internal');
        $task->setEnabled(false);
        $this->em->flush();

        $this->postJson('/api/v1/saved-tasks/'.$task->getId().'/resume', []);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('runs on its own', (string) $this->json()['error']);
    }

    public function testRunNowSaysWhyItWasRefusedInTheAccountLanguage(): void
    {
        $this->enableSharing();
        $owner = $this->createUser('task-run-refused-de@synaplan.internal');
        $owner->setUserDetails(['language' => 'de'] + $owner->getUserDetails());
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-run-refused', 'Weekly writer');
        $task = $this->createTask((int) $owner->getId(), (int) $prompt->getId(), 'Weekly report');
        $agent = new Agent((int) $owner->getId(), (int) $prompt->getId(), 'agent-'.bin2hex(random_bytes(4)), 'Weekly writer', ['schema' => 'agent.v1']);
        $agent->setStatus(Agent::STATUS_PAUSED);
        $this->em->persist($agent);
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);

        $this->postJson('/api/v1/saved-tasks/'.$task->getId().'/run', []);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, (string) $this->client->getResponse()->getContent());
        self::assertSame('Dieser Agent ist pausiert.', $this->json()['error']);
    }

    public function testAStoppedTaskDoesNotTakeAScheduleThatCannotBeRead(): void
    {
        $task = $this->taskThatCanNoLongerBeSaved('task-garbage-schedule@synaplan.internal');
        $task->setEnabled(false);
        $this->em->flush();

        $this->patchJson('/api/v1/saved-tasks/'.$task->getId(), [
            'triggerType' => 'schedule',
            'triggerConfig' => ['kind' => 'cron', 'expression' => 'not a schedule', 'tz' => 'UTC'],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $this->client->getResponse()->getContent());
    }

    private function taskThatCanNoLongerBeSaved(string $email): SavedTask
    {
        $this->enableSharing();
        $owner = $this->createUser($email);
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '0');
        $prompt = $this->createPrompt((int) $owner->getId(), 'task-'.bin2hex(random_bytes(3)), 'Weekly report');
        $task = new SavedTask((int) $owner->getId(), (int) $prompt->getId(), 'Weekly report');
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC']);
        $task->setGraph(['version' => 1, 'trigger' => ['type' => SavedTask::TRIGGER_SCHEDULE], 'nodes' => [
            ['id' => 'step_1', 'capability' => 'outbound_webhook', 'depends_on' => [], 'params' => []],
        ]]);
        $task->setAllowUnattended(false);
        $this->em->persist($task);
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);

        return $task;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function patchJson(string $uri, array $payload): void
    {
        $this->client->request('PATCH', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
    }

    private function enableSharing(): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_GROUPS_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_SHARING_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_USER_SEARCH_ENABLED, '1');
        $config->setValue(0, \App\Service\SavedTask\SavedTaskConfig::CONFIG_GROUP, \App\Service\SavedTask\SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
    }

    private function createAdmin(string $email): User
    {
        $user = $this->createUser($email);
        $user->setUserLevel('ADMIN');
        $this->em->flush();

        return $user;
    }

    private function createUser(string $email): User
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }

        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('task-share-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** @return array{User, Prompt} */
    private function scheduledFromChat(string $name, string $topic): array
    {
        $this->enableSharing();
        $owner = $this->createUser($name.'@synaplan.internal');

        return [$owner, $this->createPrompt((int) $owner->getId(), $topic, 'Weekly weather')];
    }

    private function topicStaysAfterDeleting(User $owner, SavedTask $task, Prompt $prompt): bool
    {
        [$taskId, $promptId] = [$task->getId(), $prompt->getId()];
        $this->authenticateClient($this->client, $owner);
        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$taskId);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->em->clear();
        self::assertNull($this->em->find(SavedTask::class, $taskId));

        return $this->em->find(Prompt::class, $promptId) instanceof Prompt;
    }

    private function createPrompt(int $ownerId, string $topic, string $name): Prompt
    {
        $existing = $this->em->getRepository(Prompt::class)->findOneBy([
            'ownerId' => $ownerId,
            'topic' => $topic,
        ]);
        if ($existing instanceof Prompt) {
            return $existing;
        }

        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic($topic);
        $prompt->setShortDescription($name);
        $prompt->setPrompt('You help with '.$name.'.');
        $this->em->persist($prompt);
        $this->em->flush();

        return $prompt;
    }

    private function createTask(int $ownerId, int $promptId, string $name): SavedTask
    {
        $task = new SavedTask($ownerId, $promptId, $name);
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postJson(string $uri, array $payload): void
    {
        $this->client->request(
            'POST',
            $uri,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }
}
