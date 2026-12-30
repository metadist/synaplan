<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Agent;
use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Iam\IamConfig;
use App\Service\SavedTask\SavedTaskConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AgentPublishFlowTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, AgentConfig::CONFIG_GROUP, AgentConfig::KEY_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_GROUPS_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_SHARING_ENABLED, '1');
        $config->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_USER_SEARCH_ENABLED, '1');
        $this->em->flush();
    }

    public function testPublishShareGalleryCloneAndArchive(): void
    {
        $owner = $this->createUser('agent-pub-owner@synaplan.internal');
        $member = $this->createUser('agent-pub-member@synaplan.internal');
        $outsider = $this->createUser('agent-pub-out@synaplan.internal');
        $admin = $this->createUser('agent-pub-admin@synaplan.internal');
        $admin->setUserLevel('ADMIN');
        $this->em->flush();

        $group = new Group();
        $group->setName('Legal');
        $group->setSlug('legal-'.uniqid());
        $this->em->persist($group);
        $this->em->flush();
        $this->em->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        $this->em->flush();

        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Contract review']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = (int) $this->json()['agent']['id'];

        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First published cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(1, $this->json()['version']['version']);

        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'unchanged']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('nothing_changed', $this->json()['error']);

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['description' => 'Now stricter'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $this->postJson('/api/v1/shares', [
            'kind' => 'agent',
            'resource' => (string) $id,
            'subjectType' => 'group',
            'subjectId' => (int) $group->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->authenticateClient($this->client, $member);
        $this->client->request('GET', '/api/v1/agents/gallery');
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $shared = array_values(array_filter($this->json()['cards'], static fn (array $c): bool => 'Contract review' === ($c['name'] ?? null)));
        self::assertCount(1, $shared);
        self::assertSame('shared', $shared[0]['origin']);
        self::assertSame(1, $shared[0]['version']);
        self::assertArrayNotHasKey('draft', $shared[0]);
        self::assertFalse($shared[0]['canEdit']);
        self::assertTrue($shared[0]['canStartChat']);

        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertArrayNotHasKey('draft', $this->json()['agent']);

        $this->client->request('POST', '/api/v1/agents/'.$id.'/clone');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $clone = $this->json()['agent'];
        self::assertSame('draft', $clone['status']);
        self::assertSame($id, $clone['parentId']);
        self::assertSame('Now stricter', $clone['description']);

        $this->authenticateClient($this->client, $outsider);
        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request('POST', '/api/v1/agents/'.$id.'/clone');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->authenticateClient($this->client, $admin);
        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->authenticateClient($this->client, $owner);
        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['status' => 'archived'], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('archived', $this->json()['agent']['status']);

        $this->authenticateClient($this->client, $member);
        $this->client->request('GET', '/api/v1/agents/gallery');
        foreach ($this->json()['cards'] as $card) {
            self::assertNotSame('Contract review', $card['name']);
        }

        $this->authenticateClient($this->client, $owner);
        $this->client->request('DELETE', '/api/v1/agents/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->em->clear();
        self::assertSame(
            [],
            $this->em->getRepository(Share::class)->findBy([
                'resourceKind' => 'agent',
                'resourceId' => (string) $id,
            ]),
        );
    }

    /**
     * The task a schedule of an agent makes stays the agent's task when its
     * owner changes when it runs (#4119): the next publish writes the same
     * task, and archiving the agent turns it off.
     */
    public function testTheTaskOfAScheduleStaysWithItsAgentWhenItsTimeIsChanged(): void
    {
        $owner = $this->createUser('agent-task-link-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);

        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        $tasks = $this->tasksOfTheOwner();
        self::assertCount(1, $tasks);
        $taskId = (int) $tasks[0]['id'];
        $link = ['agentId' => $id, 'agentTrigger' => 'daily-briefing:morning'];
        self::assertSame($link, array_intersect_key($tasks[0]['triggerConfig'], $link));

        // What the tasks page sends when its owner picks another time.
        $this->patchJson('/api/v1/saved-tasks/'.$taskId, [
            'triggerType' => 'schedule',
            'triggerConfig' => ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'],
            'allowUnattended' => true,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame(
            ['kind' => 'daily', 'at' => '08:00', 'tz' => 'Europe/Berlin'] + $link,
            $this->tasksOfTheOwner()[0]['triggerConfig'],
        );

        // The agent gets another time and is published again: the same task, and no second one.
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('30 6 * * *')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'Earlier']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $tasks = $this->tasksOfTheOwner();
        self::assertCount(1, $tasks, 'The publish wrote a second task for the same schedule.');
        self::assertSame($taskId, (int) $tasks[0]['id']);
        self::assertSame('30 6 * * *', $tasks[0]['triggerConfig']['expression'] ?? null);
        self::assertTrue($tasks[0]['enabled']);

        $this->patchJson('/api/v1/saved-tasks/'.$taskId, [
            'triggerType' => 'schedule',
            'triggerConfig' => ['kind' => 'interval', 'every_minutes' => 60],
            'allowUnattended' => true,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        // The way the app archives an agent.
        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'archived']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $tasks = $this->tasksOfTheOwner();
        self::assertCount(1, $tasks);
        self::assertFalse($tasks[0]['enabled'], 'The task of an archived agent is still turned on.');
        self::assertSame($link, array_intersect_key($tasks[0]['triggerConfig'], $link));
    }

    /**
     * The trigger list says what will happen: "off" while the task of a
     * schedule is turned off. Restoring the agent turns the task on again,
     * the way a publish does (#4130).
     */
    public function testAfterArchiveAndRestoreTheScheduleRunsAgainAndTheListSaysSo(): void
    {
        $owner = $this->createUser('agent-restore-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('on', $this->scheduleRow($id)['status']);
        self::assertSame($this->tasksOfTheOwner()[0]['nextRunAt'], $this->scheduleRow($id)['nextRunAt'], 'The page cannot say when the agent runs next.');

        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'archived']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->tasksOfTheOwner()[0]['enabled']);
        self::assertSame('off', $this->scheduleRow($id)['status'], 'The list says "on" for a schedule whose task is turned off.');
        self::assertNull($this->scheduleRow($id)['nextRunAt'], 'The page names a next run that will not happen.');
        self::assertSame(['Morning briefing'], $this->json()['startsOnRestore'], 'The page cannot say what a restore starts.');

        // The way the app restores an agent.
        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'published']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        $tasks = $this->tasksOfTheOwner();
        self::assertCount(1, $tasks, 'The restore wrote a second task for the same schedule.');
        self::assertTrue($tasks[0]['enabled'], 'The schedule of a restored agent stays off and never runs.');
        self::assertNotNull($tasks[0]['nextRunAt'] ?? null, 'The restored schedule has no next run.');
        self::assertSame('on', $this->scheduleRow($id)['status']);
    }

    /** The page names the tasks a publish turns on again before the person confirms it. */
    public function testTheListSaysWhichTasksAPublishTurnsOnAgain(): void
    {
        $owner = $this->createUser('agent-starts-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        $this->patchJson('/api/v1/saved-tasks/'.$this->tasksOfTheOwner()[0]['id'], ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        self::assertTrue($this->scheduleRow($id)['live']);
        self::assertFalse($this->json()['unpublishedChanges'], 'This publish is refused and turns nothing on.');

        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('0 8 * * *')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('off', $this->scheduleRow($id)['status']);
        self::assertTrue($this->json()['unpublishedChanges']);
        self::assertSame(['Morning briefing'], $this->json()['startsOnPublish']);

        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'Later']);
        self::assertTrue($this->tasksOfTheOwner()[0]['enabled']);

        $off = $this->dailyAt('0 8 * * *');
        $off['schedules'][0]['enabled'] = false;
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $off]]);
        self::assertTrue($this->scheduleRow($id)['live'], 'Switched off in the draft only.');
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'Off']);
        self::assertFalse($this->scheduleRow($id)['live']);
    }

    /**
     * The list says how the newest run that ended went. The failure count
     * does not say it: a run of a task that is turned off is not counted, and
     * turning the task on starts the count anew.
     */
    public function testTheTriggerListSaysHowTheLastRunWent(): void
    {
        $owner = $this->createUser('agent-last-run-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertNull($this->scheduleRow($id)['lastRun'], 'A schedule that never ran has a last run.');
        $task = $this->em->getRepository(SavedTask::class)->find((int) $this->tasksOfTheOwner()[0]['id']);
        self::assertInstanceOf(SavedTask::class, $task);

        // Turned off, then tried by hand: the run failed and is not counted.
        $task->setEnabled(false);
        $this->endedRun($task, failed: true);
        self::assertSame(0, $task->getConsecutiveFailures());
        self::assertSame('failed', $this->scheduleRow($id)['lastRun']['status'], 'A failed try of a task that is off reads as fine.');

        // Turned on again: the count starts anew, the last run stays failed.
        $task->setEnabled(true);
        $this->em->flush();
        self::assertSame('failed', $this->scheduleRow($id)['lastRun']['status']);

        $this->endedRun($task, failed: false);
        // A run that still works says nothing about the last one.
        $running = new SavedTaskRun((int) $task->getId(), SavedTask::TRIGGER_SCHEDULE);
        $running->markRunning();
        $this->em->persist($running);
        $this->em->flush();
        self::assertSame('ok', $this->scheduleRow($id)['lastRun']['status']);

        // The run that waited for an approval was made first and ends last:
        // it is the last run, whatever was started after it.
        $ended = new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC'));
        $waited = $this->endedRun($task, failed: true, finished: $ended);
        $later = $this->endedRun($task, failed: false, finished: $ended->modify('-30 seconds'));
        self::assertLessThan($later->getId(), $waited->getId());
        $last = $this->scheduleRow($id)['lastRun'];
        self::assertSame('failed', $last['status'], 'The run that was made last is read as the one that ended last.');
        self::assertSame($ended->getTimestamp(), $last['at'], 'The time is the one of the same run.');
    }

    private function endedRun(SavedTask $task, bool $failed, ?\DateTimeImmutable $finished = null): SavedTaskRun
    {
        $run = new SavedTaskRun((int) $task->getId(), SavedTask::TRIGGER_MANUAL);
        $run->markRunning();
        if ($failed) {
            $run->markFailed('The step did not complete.');
            $task->recordFailure();
        } else {
            $run->markCompleted(null, null);
            $task->recordSuccess();
        }
        if (null !== $finished) {
            (new \ReflectionProperty(SavedTaskRun::class, 'finished'))->setValue($run, $finished);
        }
        $this->em->persist($run);
        $this->em->flush();

        return $run;
    }

    /**
     * A change in the draft that is not published changes nothing that runs,
     * and the list does not say it did.
     */
    public function testAScheduleTurnedOffInTheDraftReadsOnUntilItIsPublished(): void
    {
        $owner = $this->createUser('agent-draft-off-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        $off = $this->dailyAt('0 7 * * *');
        $off['schedules'][0]['enabled'] = false;
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $off]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertTrue($this->tasksOfTheOwner()[0]['enabled']);
        self::assertSame('on', $this->scheduleRow($id)['status'], 'The list says "off" for a schedule that still runs.');
        self::assertSame('daily', $this->cardParams($id)['when'], 'The card hides a schedule that still runs.');

        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'Without the morning run']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->tasksOfTheOwner()[0]['enabled']);
        self::assertSame('off', $this->scheduleRow($id)['status']);
        self::assertSame(['when' => 'chat', 'reads' => 'knowledge', 'saves' => 'reply'], $this->cardParams($id));
    }

    /** The card and the agent's page read the same task: turned off on the tasks page, neither says that it runs. */
    public function testTheGalleryCardSaysWhenOnlyTheTaskIsOff(): void
    {
        $owner = $this->createUser('agent-card-task-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame(['when' => 'daily', 'at' => '07:00', 'tz' => 'Europe/Berlin', 'reads' => 'knowledge', 'saves' => 'reply'], $this->cardParams($id));

        $this->patchJson('/api/v1/saved-tasks/'.$this->tasksOfTheOwner()[0]['id'], ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        self::assertSame('off', $this->scheduleRow($id)['status']);
        self::assertSame(['when' => 'chat', 'reads' => 'knowledge', 'saves' => 'reply', 'task' => 'off'], $this->cardParams($id));

        // A colleague who may only use the agent learns what runs, not how the owner's task is.
        $colleague = $this->createUser('agent-card-colleague-'.uniqid().'@synaplan.internal');
        $this->postJson('/api/v1/shares', [
            'kind' => 'agent',
            'resource' => (string) $id,
            'subjectType' => 'user',
            'subjectId' => (int) $colleague->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->authenticateClient($this->client, $colleague);
        self::assertSame(['when' => 'chat', 'reads' => 'knowledge', 'saves' => 'reply'], $this->cardParams($id));
    }

    public function testTheGalleryCardNamesNoScheduleWhileSavedTasksAreSwitchedOff(): void
    {
        $owner = $this->createUser('agent-card-switch-'.uniqid().'@synaplan.internal');
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertSame('daily', $this->cardParams($id)['when']);

        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '0');
        static::getContainer()->get('doctrine')->getManager()->flush();

        self::assertSame(['when' => 'chat', 'reads' => 'knowledge', 'saves' => 'reply'], $this->cardParams($id));
    }

    /**
     * Only a mail rule is carried out by a Saved Task. An event that was a
     * mail rule once keeps its id; the task of the old rule is turned off and
     * still stored, and says nothing about the channel the event is now.
     */
    public function testAChannelDoesNotReadTheTaskOfTheMailRuleItOnceWas(): void
    {
        $owner = $this->createUser('agent-retired-rule-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Front desk', 'draft' => ['triggers' => [
            'events' => [['id' => 'inbox', 'kind' => 'whatsapp']],
            'schedules' => [],
        ]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $id = (int) $this->json()['agent']['id'];
        $agent = $this->em->find(Agent::class, $id);
        self::assertInstanceOf(Agent::class, $agent);
        $retired = new SavedTask((int) $owner->getId(), $agent->getPromptId(), 'Mail · the old rule');
        $retired->setTrigger(SavedTask::TRIGGER_INBOUND_EMAIL, ['agentId' => $id, 'agentTrigger' => $agent->getSlug().':inbox']);
        $retired->setEnabled(false);
        $this->em->persist($retired);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/agents/'.$id.'/triggers');
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $rows = array_column($this->json()['rows'], null, 'id');

        self::assertSame(
            ['kind' => 'whatsapp', 'status' => 'on', 'lastRun' => null, 'savedTaskId' => null],
            array_intersect_key($rows['inbox'], ['kind' => 0, 'status' => 0, 'lastRun' => 0, 'savedTaskId' => 0]),
        );
    }

    /** @return array<string, string> what the gallery card of the agent says */
    private function cardParams(int $agentId): array
    {
        $this->client->request('GET', '/api/v1/agents/gallery');
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        foreach ($this->json()['cards'] as $card) {
            if ($agentId === $card['id']) {
                return $card['summary']['params'];
            }
        }
        self::fail('The gallery holds no card of the agent.');
    }

    /** @return array<string, mixed> */
    private function scheduleRow(int $agentId): array
    {
        $this->client->request('GET', '/api/v1/agents/'.$agentId.'/triggers');
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        foreach ($this->json()['rows'] as $row) {
            if ('schedule' === $row['kind']) {
                return $row;
            }
        }
        self::fail('The trigger list holds no schedule.');
    }

    /** The text under "Ask it to" was stored and never reached a run. */
    public function testAScheduleRunsWhatItsOwnerAskedFor(): void
    {
        $owner = $this->createUser('agent-asked-'.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $this->postJson('/api/v1/agents/'.(int) $this->json()['agent']['id'].'/publish', ['changelog' => 'First cut']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        $task = $this->tasksOfTheOwner()[0];

        $this->postJson('/api/v1/saved-tasks/'.$task['id'].'/run', []);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $run = $this->json()['run'];
        self::assertSame('completed', $run['status'], (string) $run['error']);
        $asked = $this->em->find(Message::class, $run['messageId']);
        self::assertSame('Prepare the briefing of the day.', $asked?->getText());
    }

    /**
     * Publishing twice and deleting once used to leave tasks nobody could
     * tell apart: the next publish made the deleted one again.
     */
    public function testADeletedTaskStaysDeletedUntilItsScheduleIsTurnedOnAgain(): void
    {
        $id = $this->publishedBriefing('agent-once-');
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('0 8 * * *')]]);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'Later']);
        $tasks = $this->tasksOfTheOwner();
        self::assertCount(1, $tasks, 'A second publish made a second task.');
        self::assertSame(['id' => $id, 'name' => 'Daily briefing', 'hasTrigger' => true], $tasks[0]['agent']);

        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$tasks[0]['id']);
        self::assertResponseIsSuccessful();
        self::assertSame('off', $this->scheduleRow($id)['status'], 'The agent says "on" for a schedule nothing runs.');
        self::assertFalse($this->draftSchedule($id)['enabled']);
        $this->scheduleRow($id);
        self::assertFalse($this->json()['unpublishedChanges'], 'The page asks to apply what is in effect already.');

        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'archived']);
        self::assertResponseIsSuccessful();
        $this->scheduleRow($id);
        self::assertSame([], $this->json()['startsOnRestore']);
        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'published']);
        self::assertSame([], $this->tasksOfTheOwner(), 'The restore brought the deleted task back.');

        $this->greet($id);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'After the delete']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->tasksOfTheOwner(), 'The publish brought the deleted task back.');

        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('0 8 * * *')]]);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'On again']);
        self::assertCount(1, $this->tasksOfTheOwner());
    }

    /** Then the draft equals the published version again, and still a publish has something to do. */
    public function testAScheduleIsTurnedOnAgainRightAfterItsTaskWasDeleted(): void
    {
        $id = $this->publishedBriefing('agent-again-');
        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$this->tasksOfTheOwner()[0]['id']);

        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $this->scheduleRow($id);
        self::assertTrue($this->json()['unpublishedChanges']);
        self::assertSame(['Morning briefing'], $this->json()['startsOnPublish']);

        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => '']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertTrue($this->tasksOfTheOwner()[0]['enabled']);
        $this->scheduleRow($id);
        self::assertFalse($this->json()['unpublishedChanges']);
    }

    /** Removed on the page of the agent, not published, and then the task was deleted. */
    public function testARestoreDoesNotBringBackATaskWhoseScheduleIsGone(): void
    {
        $id = $this->publishedBriefing('agent-gone-');
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => ['events' => [], 'schedules' => []]]]);
        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$this->tasksOfTheOwner()[0]['id']);
        self::assertResponseIsSuccessful();

        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'archived']);
        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'published']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->tasksOfTheOwner());
    }

    /** The tasks page and the page of the agent hold one choice, and a publish does not undo it. */
    public function testWhereTheResultOfAScheduleGoesIsOneChoice(): void
    {
        $id = $this->publishedBriefing('agent-delivery-');
        $task = $this->tasksOfTheOwner()[0];
        self::assertSame('reply', $task['delivery']);

        $this->patchJson('/api/v1/saved-tasks/'.$task['id'], ['delivery' => 'email']);
        self::assertResponseIsSuccessful();
        self::assertSame('email', $this->draftSchedule($id)['delivery']);
        $this->scheduleRow($id);
        self::assertFalse($this->json()['unpublishedChanges'], 'It is in effect already.');

        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'archived']);
        $this->patchJson('/api/v1/agents/'.$id, ['status' => 'published']);
        self::assertSame('email', $this->tasksOfTheOwner()[0]['delivery'], 'The restore undid the choice.');

        $this->greet($id);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'By mail']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('email', $this->tasksOfTheOwner()[0]['delivery']);
    }

    public function testNothingIsLeftToApplyAfterATaskWithAnotherDeliveryWasDeleted(): void
    {
        $id = $this->publishedBriefing('agent-chosen-');
        $task = $this->tasksOfTheOwner()[0]['id'];
        $this->patchJson('/api/v1/saved-tasks/'.$task, ['delivery' => 'email']);
        $this->client->request('DELETE', '/api/v1/saved-tasks/'.$task);
        self::assertResponseIsSuccessful();

        $this->scheduleRow($id);
        self::assertFalse($this->json()['unpublishedChanges']);
    }

    public function testNothingIsLeftToApplyAfterATaskThatIsOffGotAnotherDelivery(): void
    {
        $id = $this->publishedBriefing('agent-off-');
        $off = $this->dailyAt('0 7 * * *');
        $off['schedules'][0]['enabled'] = false;
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $off]]);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'A pause']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $task = $this->tasksOfTheOwner()[0];
        self::assertFalse($task['enabled']);

        $this->patchJson('/api/v1/saved-tasks/'.$task['id'], ['delivery' => 'email']);

        $this->scheduleRow($id);
        self::assertFalse($this->json()['unpublishedChanges']);
    }

    /** Back to what the published version says, which the task no longer does. */
    public function testTheChoiceIsTakenBackOnThePageOfTheAgent(): void
    {
        $id = $this->publishedBriefing('agent-back-');
        $this->patchJson('/api/v1/saved-tasks/'.$this->tasksOfTheOwner()[0]['id'], ['delivery' => 'email']);

        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => '']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('reply', $this->tasksOfTheOwner()[0]['delivery']);
    }

    /** A schedule that was removed on the agent leaves its task, turned off. The task says so. */
    public function testATaskSaysThatItsAgentNoLongerHasTheSchedule(): void
    {
        $id = $this->publishedBriefing('agent-leftover-');
        $this->patchJson('/api/v1/agents/'.$id, ['draft' => ['triggers' => ['events' => [], 'schedules' => []]]]);
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'No schedule']);

        $task = $this->tasksOfTheOwner()[0];
        self::assertFalse($task['enabled']);
        self::assertFalse($task['agent']['hasTrigger']);
    }

    private function publishedBriefing(string $mail): int
    {
        $owner = $this->createUser($mail.uniqid().'@synaplan.internal');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '1');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Daily briefing', 'draft' => ['triggers' => $this->dailyAt('0 7 * * *')]]);
        $id = (int) $this->json()['agent']['id'];
        $this->postJson('/api/v1/agents/'.$id.'/publish', ['changelog' => 'First cut']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $id;
    }

    /** Another change to publish, with the triggers left as they are. */
    private function greet(int $agentId): void
    {
        $this->draftSchedule($agentId);
        $draft = $this->json()['agent']['draft'];
        $draft['behaviour']['greeting'] = 'Good morning.';
        $this->patchJson('/api/v1/agents/'.$agentId, ['draft' => $draft]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    /** @return array<string, mixed> */
    private function draftSchedule(int $agentId): array
    {
        $this->client->request('GET', '/api/v1/agents/'.$agentId);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->json()['agent']['draft']['triggers']['schedules'][0];
    }

    /**
     * @return array{events: list<mixed>, schedules: list<array<string, mixed>>}
     */
    private function dailyAt(string $cron): array
    {
        return ['events' => [], 'schedules' => [[
            'id' => 'morning',
            'name' => 'Morning briefing',
            'cron' => $cron,
            'tz' => 'Europe/Berlin',
            'instruction' => 'Prepare the briefing of the day.',
            'allowUnattended' => true,
            'enabled' => true,
        ]]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tasksOfTheOwner(): array
    {
        $this->client->request('GET', '/api/v1/saved-tasks');
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());

        return array_values($this->json()['tasks']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function patchJson(string $uri, array $payload): void
    {
        $this->client->request('PATCH', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
    }

    public function testDraftCanBeShared(): void
    {
        $owner = $this->createUser('agent-draft-share@synaplan.internal');
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Unpublished']);
        $id = (int) $this->json()['agent']['id'];

        $other = $this->createUser('agent-draft-target@synaplan.internal');
        $this->postJson('/api/v1/shares', [
            'kind' => 'agent',
            'resource' => (string) $id,
            'subjectType' => 'user',
            'subjectId' => (int) $other->getId(),
            'permission' => 'use',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postJson(string $uri, array $payload): void
    {
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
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

    private function createUser(string $email): User
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }

        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('agent-pub-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
