<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Repository\UseLogRepository;
use App\Service\Billing\UsageAdjustment;
use App\Service\RateLimitService;
use App\Service\Usage\UsageStatsService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The adjustment on the real BUSELOG table, read back by the real budget:
 * one row of action ADJUSTMENT moves what the account is charged by the
 * euros given, at whatever markup this install runs with, and a negative
 * amount takes it back. The admin figures do not count the row.
 */
final class UsageAdjustmentRowTest extends KernelTestCase
{
    private const MAIL = 'usage-adjust-row@synaplan.internal';

    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->user = $this->account();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testOneRowMovesTheChargedCostAndANegativeOneTakesItBack(): void
    {
        $rateLimits = static::getContainer()->get(RateLimitService::class);
        $adjustment = static::getContainer()->get(UsageAdjustment::class);
        $userId = (int) $this->user->getId();
        $before = $rateLimits->checkCostBudget($this->user)['used_cost'];

        $stored = $adjustment->adjust($userId, 2.00, 'test walk', 'phpunit');
        $raised = $rateLimits->checkCostBudget($this->user)['used_cost'];

        self::assertSame(number_format((float) $before + 2.00, 2, '.', ''), $raised);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BACTION, BCOST, BSTATUS, BTOKENS, BMETADATA FROM BUSELOG WHERE BUSERID = ? AND BACTION = ?',
            [$userId, UseLogRepository::ADJUSTMENT_ACTION],
        );
        self::assertCount(1, $rows);
        self::assertSame($stored, (string) $rows[0]['BCOST']);
        self::assertSame('success', $rows[0]['BSTATUS']);
        self::assertSame(0, (int) $rows[0]['BTOKENS']);
        $metadata = json_decode((string) $rows[0]['BMETADATA'], true);
        self::assertSame('test walk', $metadata['reason'] ?? null);
        self::assertSame('phpunit', $metadata['operator'] ?? null);

        $adjustment->adjust($userId, -2.00, 'goodwill', 'phpunit');

        self::assertSame($before, $rateLimits->checkCostBudget($this->user)['used_cost']);
    }

    public function testAnAdjustmentIsNoRequestNoProviderCostAndNoActivityInTheAdminFigures(): void
    {
        $stats = static::getContainer()->get(UsageStatsService::class);
        $useLog = static::getContainer()->get(UseLogRepository::class);
        $userId = (int) $this->user->getId();
        $before = $stats->getOverallStats('day');
        $boardBefore = $useLog->topUsersByUsage(time() - 3600, 'cost', 100_000, 0);
        $drillBefore = $useLog->requestsForUser($userId, time() - 3600, 100, 0);

        static::getContainer()->get(UsageAdjustment::class)->adjust($userId, -5.00, 'goodwill', 'phpunit');
        $after = $stats->getOverallStats('day');
        $boardAfter = $useLog->topUsersByUsage(time() - 3600, 'cost', 100_000, 0);
        $drillAfter = $useLog->requestsForUser($userId, time() - 3600, 100, 0);

        self::assertSame($before['total_requests'], $after['total_requests']);
        self::assertSame($before['total_cost'], $after['total_cost'], 'goodwill does not lower the reported provider cost');
        self::assertArrayNotHasKey(UseLogRepository::ADJUSTMENT_ACTION, $after['byAction']);
        self::assertSame($before['topUsers'], $after['topUsers']);
        self::assertSame($boardBefore['totalUsers'], $boardAfter['totalUsers']);
        self::assertNotContains($userId, array_map(intval(...), array_column($boardAfter['rows'], 'user_id')), 'an adjustment does not make the account look active');

        // The breakdown of a board row and its drill-down leave it out as well.
        $byAction = $useLog->actionTotalsForUsers([$userId], time() - 3600);
        self::assertNotContains(UseLogRepository::ADJUSTMENT_ACTION, array_column($byAction, 'action'), 'goodwill is no negative provider cost of a kind');
        self::assertSame($drillBefore['total'], $drillAfter['total']);
        self::assertNotContains(UseLogRepository::ADJUSTMENT_ACTION, array_column($drillAfter['rows'], 'action'), 'an adjustment is no model request');
    }

    private function account(): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['mail' => self::MAIL]);
        if ($user instanceof User) {
            return $user;
        }

        $user = (new User())
            ->setMail(self::MAIL)
            ->setType('WEB')
            ->setProviderId('usage-adjust-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function cleanUp(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM BUSELOG WHERE BUSERID = ? AND BACTION = ?',
            [(int) $this->user->getId(), UseLogRepository::ADJUSTMENT_ACTION],
        );
    }
}
