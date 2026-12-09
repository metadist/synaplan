<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Config;
use App\Entity\DesktopJob;
use App\Entity\Group;
use App\Entity\GroupConfig;
use App\Entity\GroupMember;
use App\Repository\ConfigRepository;
use App\Service\Desktop\DesktopAgentConfig;
use App\Tests\Trait\CreatesTestEntities;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Synaplan Desktop switched off globally and on for one group: a member's
 * computer can lease jobs, so the reaper has to hand back a lease that
 * expired, or the chat waits on that job forever. It does so for every
 * owner, whatever the switch says for them.
 */
final class DesktopReaperIgnoresTheGlobalSwitchTest extends KernelTestCase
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
        $this->globalBefore = $this->config->getValue(0, DesktopAgentConfig::CONFIG_GROUP, DesktopAgentConfig::KEY_ENABLED);
        $this->config->setValue(0, DesktopAgentConfig::CONFIG_GROUP, DesktopAgentConfig::KEY_ENABLED, '0');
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

    public function testTheReaperHandsBackAnExpiredLeaseOfAGroupMember(): void
    {
        $member = $this->createUser('desktop-member');
        $outsider = $this->createUser('desktop-outsider');
        $group = $this->persistEntity((new Group())->setName('Desktop users')->setSlug('desktop-users-'.bin2hex(random_bytes(4))));
        $this->em->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        $this->persistEntity((new GroupConfig())->setGroupId((int) $group->getId())->setGroup(DesktopAgentConfig::CONFIG_GROUP)->setSetting(DesktopAgentConfig::KEY_ENABLED)->setValue('1'));
        foreach ([(int) $member->getId(), (int) $outsider->getId()] as $userId) {
            $this->userRows[] = $this->config->setValue($userId, 'IAM', 'GROUPS_ENABLED', '1');
            $this->userRows[] = $this->config->setValue($userId, 'IAM', 'GROUP_POLICIES_ENABLED', '1');
        }
        $desktop = static::getContainer()->get(DesktopAgentConfig::class);
        self::assertTrue($desktop->isEnabled((int) $member->getId()), 'The group policy does not switch Synaplan Desktop on for the member.');
        self::assertFalse($desktop->isEnabled((int) $outsider->getId()), 'Synaplan Desktop is on for someone outside the group.');
        $memberJob = $this->expiredLease((int) $member->getId());
        // Leased before Desktop was turned off for its owner: handing it back lets
        // the queue time it out later, so its chat stops waiting as well.
        $outsiderJob = $this->expiredLease((int) $outsider->getId());

        $tester = new CommandTester((new Application(self::$kernel))->find('app:desktop:reap-jobs'));
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(DesktopJob::STATUS_QUEUED, $this->statusOf($memberJob), 'The member\'s expired lease was not handed back: '.$tester->getDisplay());
        self::assertSame(DesktopJob::STATUS_QUEUED, $this->statusOf($outsiderJob), 'The outsider\'s expired lease was not handed back: '.$tester->getDisplay());
    }

    /**
     * Expired long ago, so it comes first among the leases the reaper takes.
     */
    private function expiredLease(int $ownerId): DesktopJob
    {
        return $this->persistEntity((new DesktopJob())
            ->setOwnerId($ownerId)
            ->setStatus(DesktopJob::STATUS_LEASED)
            ->setLeaseToken(bin2hex(random_bytes(16)))
            ->setLeaseExpires(1)
            ->setAttempt(1));
    }

    private function statusOf(DesktopJob $job): ?string
    {
        $this->em->clear();

        return $this->em->find(DesktopJob::class, $job->getId())?->getStatus();
    }

    private function restoreGlobal(): void
    {
        if (null !== $this->globalBefore) {
            $this->config->setValue(0, DesktopAgentConfig::CONFIG_GROUP, DesktopAgentConfig::KEY_ENABLED, $this->globalBefore);

            return;
        }
        $row = $this->config->findByOwnerGroupAndSetting(0, DesktopAgentConfig::CONFIG_GROUP, DesktopAgentConfig::KEY_ENABLED);
        if ($row instanceof Config) {
            $this->em->remove($row);
            $this->em->flush();
        }
    }
}
