<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;
use App\Repository\ConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The statements the hub writes in one go: sharing rows set and read per
 * person, approved hub calls expired without touching one a client took.
 */
final class HubStorageTest extends KernelTestCase
{
    private const OWNER_ID = 987_654_501;
    private const OTHER_ID = 987_654_502;

    private EntityManagerInterface $em;
    private ApprovalRepository $approvals;
    private ConfigRepository $config;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->approvals = static::getContainer()->get(ApprovalRepository::class);
        $this->config = static::getContainer()->get(ConfigRepository::class);
    }

    public function testASettingIsWrittenInPlaceAndOnlyTheOwnersRowsAreRead(): void
    {
        $this->config->upsertValue(self::OWNER_ID, 'HUB', 'mcp:95', 'read');
        $this->config->upsertValue(self::OWNER_ID, 'HUB', 'mcp:95', 'all');
        $this->config->upsertValue(self::OWNER_ID, 'HUB', 'custom:3', 'read');
        $this->config->upsertValue(self::OTHER_ID, 'HUB', 'mcp:95', 'read');
        $this->config->upsertValue(self::OWNER_ID, 'TOOLS', 'HUB_ENABLED', '1');

        self::assertEqualsCanonicalizing(['mcp:95' => 'all', 'custom:3' => 'read'], $this->config->ownValues(self::OWNER_ID, 'HUB'));
    }

    public function testAValueIsReplacedOnlyWhileItIsTheOneThatWasRead(): void
    {
        $this->config->upsertValue(self::OWNER_ID, 'HUB', 'cas', '');
        // Loaded before the update, as a request that read the row earlier has it.
        self::assertSame('', $this->config->findByOwnerGroupAndSetting(self::OWNER_ID, 'HUB', 'cas')?->getValue());

        self::assertSame('7', $this->config->replaceIfUnchanged(self::OWNER_ID, 'HUB', 'cas', '', '7'));
        self::assertSame('7', $this->config->replaceIfUnchanged(self::OWNER_ID, 'HUB', 'cas', '', '9'), 'the faster writer stays');
        self::assertSame('7', $this->config->getValue(self::OWNER_ID, 'HUB', 'cas'));
        self::assertNull($this->config->replaceIfUnchanged(self::OWNER_ID, 'HUB', 'no-such-row', '', '9'));
    }

    public function testOnlyApprovedHubCallsPastTheirLifetimeExpire(): void
    {
        $now = time();
        $stale = $this->approval('hub:'.str_repeat('a', 64), $now - 10, Approval::STATUS_APPROVED);
        // Past its deadline at the sweep, but redeemed while it was still alive: only its status keeps it.
        $taken = $this->approval('hub:'.str_repeat('b', 64), $now - 5, Approval::STATUS_APPROVED);
        $fresh = $this->approval('hub:'.str_repeat('c', 64), $now + 60, Approval::STATUS_APPROVED);
        $pending = $this->approval('hub:'.str_repeat('d', 64), $now - 10, Approval::STATUS_PENDING);
        $chat = $this->approval('chat:11', $now - 10, Approval::STATUS_APPROVED);

        self::assertTrue($this->approvals->claimApproved((int) $taken->getId(), $now - 30));
        self::assertSame(1, $this->approvals->expireApproved('hub:', $now));

        self::assertSame(
            [Approval::STATUS_EXPIRED, Approval::STATUS_EXECUTED, Approval::STATUS_APPROVED, Approval::STATUS_PENDING, Approval::STATUS_APPROVED],
            array_map(fn (Approval $approval): string => $this->statusOf($approval), [$stale, $taken, $fresh, $pending, $chat]),
        );
        self::assertFalse($this->approvals->claimApproved((int) $stale->getId(), $now), 'an expired approval is not redeemed');
    }

    private function approval(string $requestedBy, int $expiresAt, string $status): Approval
    {
        $approval = new Approval(self::OWNER_ID, $requestedBy, 'mcp:95:create', 'write', $expiresAt);
        if (Approval::STATUS_APPROVED === $status) {
            $approval->markApproved(self::OWNER_ID);
        }
        $this->em->persist($approval);
        $this->em->flush();

        return $approval;
    }

    private function statusOf(Approval $approval): string
    {
        $statement = $this->em->getConnection()->prepare('SELECT BSTATUS FROM BAPPROVALS WHERE BID = :id');
        $statement->bindValue('id', (int) $approval->getId());

        return (string) $statement->executeQuery()->fetchOne();
    }
}
