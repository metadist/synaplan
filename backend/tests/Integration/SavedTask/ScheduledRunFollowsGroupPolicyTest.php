<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Config;
use App\Entity\Group;
use App\Entity\GroupConfig;
use App\Entity\GroupMember;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\ConfigRepository;
use App\Service\SavedTask\SavedTaskConfig;
use App\Tests\Trait\CreatesTestEntities;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Saved Tasks switched off globally and on for one group: the scheduler
 * runs the group member's due task and skips the task of someone outside
 * the group, the same answer the Saved Tasks page gives each of them.
 */
final class ScheduledRunFollowsGroupPolicyTest extends KernelTestCase
{
    use CreatesTestEntities;

    private ConfigRepository $config;
    private ?string $globalBefore = null;

    /** @var list<Config> */
    private array $userRows = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->config = static::getContainer()->get(ConfigRepository::class);
        $this->globalBefore = $this->config->getValue(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED);
        $this->config->setValue(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, '0');
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        foreach ($this->createdEntities as $entity) {
            if ($entity instanceof Group && null !== $entity->getId()) {
                foreach ($this->em->getRepository(GroupMember::class)->findBy(['groupId' => $entity->getId()]) as $membership) {
                    $this->em->remove($membership);
                }
            }
            if ($entity instanceof SavedTask && null !== $entity->getId()) {
                foreach ($this->em->getRepository(SavedTaskRun::class)->findBy(['savedTaskId' => $entity->getId()]) as $run) {
                    $this->em->remove($run);
                }
            }
        }
        foreach ($this->userRows as $row) {
            $found = $this->em->find(Config::class, $row->getId());
            if (null !== $found) {
                $this->em->remove($found);
            }
        }
        $this->em->flush();
        $this->removeCreatedEntities();
        $this->restoreGlobal();
        parent::tearDown();
    }

    public function testTheSchedulerRunsTheGroupMembersTaskAndSkipsTheOutsider(): void
    {
        $member = $this->createUser('schedule-member');
        $outsider = $this->createUser('schedule-outsider');
        $group = $this->persistEntity((new Group())->setName('Schedulers')->setSlug('schedulers-'.bin2hex(random_bytes(4))));
        $this->em->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        $this->persistEntity((new GroupConfig())->setGroupId((int) $group->getId())->setGroup(SavedTaskConfig::CONFIG_GROUP)->setSetting(SavedTaskConfig::KEY_ENABLED)->setValue('1'));
        foreach ([(int) $member->getId(), (int) $outsider->getId()] as $userId) {
            $this->userRows[] = $this->config->setValue($userId, 'IAM', 'GROUPS_ENABLED', '1');
            $this->userRows[] = $this->config->setValue($userId, 'IAM', 'GROUP_POLICIES_ENABLED', '1');
        }
        $config = static::getContainer()->get(SavedTaskConfig::class);
        self::assertTrue($config->isEnabled((int) $member->getId()), 'The group policy does not switch Saved Tasks on for the member.');
        self::assertFalse($config->isEnabled((int) $outsider->getId()), 'Saved Tasks are on for someone outside the group.');
        $memberTask = $this->dueTask((int) $member->getId());
        $outsiderTask = $this->dueTask((int) $outsider->getId());

        $tester = new CommandTester((new Application(self::$kernel))->find('app:saved-tasks:tick'));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(1, $this->scheduledRuns($memberTask), 'The member\'s due task did not run: '.$tester->getDisplay());
        self::assertCount(0, $this->scheduledRuns($outsiderTask), 'The outsider\'s task ran although Saved Tasks are off for them.');
    }

    /**
     * Due long ago, so it comes first among the due tasks the tick takes.
     */
    private function dueTask(int $ownerId): SavedTask
    {
        return $this->persistEntity((new SavedTask($ownerId, 0, 'Morning summary'))
            ->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'interval', 'every_minutes' => 60])
            ->setNextRunAt(new \DateTimeImmutable('2001-01-01 00:00:00', new \DateTimeZone('UTC'))));
    }

    /**
     * @return list<SavedTaskRun>
     */
    private function scheduledRuns(SavedTask $task): array
    {
        $this->em->clear();

        return $this->em->getRepository(SavedTaskRun::class)->findBy(['savedTaskId' => $task->getId(), 'trigger' => 'schedule']);
    }

    private function restoreGlobal(): void
    {
        if (null !== $this->globalBefore) {
            $this->config->setValue(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED, $this->globalBefore);

            return;
        }
        $row = $this->config->findByOwnerGroupAndSetting(0, SavedTaskConfig::CONFIG_GROUP, SavedTaskConfig::KEY_ENABLED);
        if ($row instanceof Config) {
            $this->em->remove($row);
            $this->em->flush();
        }
    }
}
