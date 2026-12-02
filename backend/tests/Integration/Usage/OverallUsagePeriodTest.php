<?php

declare(strict_types=1);

namespace App\Tests\Integration\Usage;

use App\Entity\User;
use App\Service\Usage\UsageStatsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The admin dashboard labels its periods "24 Hours", "7 Days" and "30 Days",
 * the same windows the Usage board counts. Each period is a rolling window
 * ending now, never the calendar day, week or month.
 */
final class OverallUsagePeriodTest extends KernelTestCase
{
    private const EMAIL = 'overall-usage-period@synaplan.internal';
    private const PROVIDER = 'overall-period-test';
    private const HOUR = 3_600;
    private const DAY = 86_400;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testEachPeriodCountsTheRollingWindowItsLabelNames(): void
    {
        $user = $this->user();
        $now = time();
        foreach ([
            23 * self::HOUR,
            25 * self::HOUR,
            7 * self::DAY - self::HOUR,
            7 * self::DAY + self::HOUR,
            30 * self::DAY - self::HOUR,
            30 * self::DAY + self::HOUR,
        ] as $age) {
            $this->log($user, $now - $age);
        }

        $stats = static::getContainer()->get(UsageStatsService::class);
        $counts = [];
        foreach (['day', 'week', 'month', 'all'] as $period) {
            $counts[$period] = $stats->getOverallStats($period)['byProvider'][self::PROVIDER]['count'] ?? 0;
        }

        self::assertSame(['day' => 1, 'week' => 3, 'month' => 5, 'all' => 6], $counts);
    }

    private function log(User $user, int $at): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, ?, ?, ?, 10, 0, 0, 0, 0, 0, ?, 0, ?, ?, ?)',
            [$user->getId(), $at, 'MESSAGES', self::PROVIDER, 'test', '0.001000', 'success', '', '{}'],
        );
    }

    private function user(): User
    {
        $user = (new User())->setMail(self::EMAIL)->setType('WEB')->setProviderId('overall-period-'.uniqid())->setUserLevel('NEW');
        $user->setCreated(date('Y-m-d H:i:s'));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function cleanUp(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM BUSELOG WHERE BPROVIDER = ?', [self::PROVIDER]);
        $connection->executeStatement('DELETE FROM BUSER WHERE BMAIL = ?', [self::EMAIL]);
    }
}
