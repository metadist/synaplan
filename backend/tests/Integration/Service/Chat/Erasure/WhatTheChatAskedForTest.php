<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\DesktopDevice;
use App\Entity\DesktopJob;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\DeletedChatApprovals;
use App\Service\Chat\ChatDeletionService;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Desktop\DesktopJobStore;
use App\Service\Tool\ChatApprovalContinuationService;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Trait\InterceptsSqlTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What a chat asked others to do: a tool that needs an approval, a job for the
 * person's computer. Nothing of it runs once the chat is deleted, and nothing
 * that was asked for is kept.
 */
final class WhatTheChatAskedForTest extends KernelTestCase
{
    use InterceptsSqlTrait;
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private Connection $db;
    private User $owner;
    private Chat $chat;
    private Message $message;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->owner = $this->newUser('chat-asked');
        $this->chat = $this->chat();
        $this->message = $this->message($this->chat);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return iterable<string, array{string, string, string|null, bool}> as it was, as it is, the reason, whether the time of the deletion is noted
     */
    public static function approvals(): iterable
    {
        yield 'nobody answered' => [Approval::STATUS_PENDING, Approval::STATUS_EXPIRED, DeletedChatApprovals::CHAT_DELETED, true];
        yield 'approved, and the call still waits' => [Approval::STATUS_APPROVED, Approval::STATUS_FAILED, DeletedChatApprovals::CHAT_DELETED, false];
        yield 'the call ran' => [Approval::STATUS_EXECUTED, Approval::STATUS_EXECUTED, 'custom:3:200', false];
        yield 'rejected' => [Approval::STATUS_REJECTED, Approval::STATUS_REJECTED, null, false];
    }

    #[DataProvider('approvals')]
    public function testAnApprovalKeepsWhatWasDecidedAndNotWhatWasAskedFor(string $before, string $after, ?string $reason, bool $noted): void
    {
        $run = $this->newRun();
        $ids = [];
        foreach (['chat:'.$this->message->getId(), ChatRunApprovals::requestedBy($run)] as $requestedBy) {
            $ids[] = (int) $this->approval($requestedBy, $before)->getId();
        }

        $this->delete();

        foreach ($ids as $id) {
            $row = $this->row('BAPPROVALS', $id);
            self::assertSame(['custom:mail', $after, null, null, $reason], [$row['BTOOL'], $row['BSTATUS'], $row['BARGS'], $row['BPREVIEW'], $row['BRESULTREF']]);
            self::assertSame($noted, null !== $row['BDECIDEDAT'] && $row['BDECIDEDAT'] > 1000);
        }
    }

    public function testApprovalsOfOthersStayAsTheyAre(): void
    {
        $kept = [];
        foreach (['chat:'.$this->message($this->chat())->getId(), 'chat:0', 'chat:', 'external:'.$this->message->getId()] as $requestedBy) {
            $id = (int) $this->approval($requestedBy, Approval::STATUS_PENDING)->getId();
            $kept[$id] = $this->row('BAPPROVALS', $id);
        }

        $this->delete();

        foreach ($kept as $id => $row) {
            self::assertSame($row, $this->row('BAPPROVALS', $id));
        }
    }

    /** The worker loaded the approval before the call, and the chat was deleted while the call ran. */
    public function testTheEndOfTheCallDoesNotBringBackWhatWasAskedFor(): void
    {
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $inChat = $this->approval('chat:'.$this->message->getId(), Approval::STATUS_APPROVED);
        $ofRun = $this->approval(ChatRunApprovals::requestedBy($this->newRun()), Approval::STATUS_APPROVED);
        $this->em->clear();
        $inChat = $approvals->find($inChat->getId());
        $ofRun = $approvals->find($ofRun->getId());
        self::assertInstanceOf(Approval::class, $inChat);
        self::assertInstanceOf(Approval::class, $ofRun);
        $this->delete();

        (new ChatRunApprovals($approvals, new MockClock(), ApprovalArgsFactory::create()))->executed((int) $ofRun->getId(), true);
        $inChat->markExecuted('custom:3:200');
        self::assertFalse(static::getContainer()->get(ChatApprovalContinuationService::class)->save($inChat));

        foreach ([[$inChat, 'custom:3:200'], [$ofRun, 'chat_run']] as [$approval, $ref]) {
            $row = $this->row('BAPPROVALS', (int) $approval->getId());
            self::assertSame([Approval::STATUS_EXECUTED, $ref, null, null], [$row['BSTATUS'], $row['BRESULTREF'], $row['BARGS'], $row['BPREVIEW']]);
        }
    }

    /** A run asks once more between the deletion's own look at its approvals and the end of its checkpoint. */
    public function testAnApprovalARunAskedForDuringTheDeletionIsEmptiedToo(): void
    {
        $requestedBy = ChatRunApprovals::requestedBy($this->newRun());
        $late = null;
        $this->beforeSql('/^DELETE FROM BCHATS/', function () use ($requestedBy, &$late): bool {
            $late = $this->insertApproval($requestedBy);

            return true;
        });

        $this->delete();

        self::assertNotNull($late);
        $row = $this->row('BAPPROVALS', $late);
        self::assertSame([Approval::STATUS_EXPIRED, null, null], [$row['BSTATUS'], $row['BARGS'], $row['BPREVIEW']]);
    }

    /** An answer that was on its way asks after the chat is gone. Whoever decides on it takes what it asked for off the row. */
    public function testAnApprovalAskedForAfterTheDeletionIsEmptiedWhenItIsDecided(): void
    {
        $requestedBy = 'chat:'.$this->message->getId();
        $this->delete();
        $approval = $this->approval($requestedBy, Approval::STATUS_PENDING);

        $approval->markRejected((int) $this->owner->getId());
        self::assertFalse(static::getContainer()->get(ChatApprovalContinuationService::class)->save($approval));

        $row = $this->row('BAPPROVALS', (int) $approval->getId());
        self::assertSame([Approval::STATUS_REJECTED, null, null], [$row['BSTATUS'], $row['BARGS'], $row['BPREVIEW']]);
    }

    public function testAJobGoesWithItsChatHoweverItNamesIt(): void
    {
        $gone = [$this->job(chatId: (int) $this->chat->getId()), $this->job(messageId: (int) $this->message->getId())];
        $other = $this->chat();
        $kept = [$this->job(chatId: (int) $other->getId()), $this->job(messageId: (int) $this->message($other)->getId()), $this->job()];

        $this->delete();

        self::assertSame([], $this->db->fetchFirstColumn('SELECT BID FROM BDESKTOPJOBS WHERE BID IN ('.implode(',', $gone).')'));
        self::assertCount(3, $this->db->fetchFirstColumn('SELECT BID FROM BDESKTOPJOBS WHERE BID IN ('.implode(',', $kept).')'));
    }

    /** A job can be queued by an answer that was on its way while the chat was deleted. */
    public function testNoComputerGetsAJobOfADeletedChat(): void
    {
        $ofDeleted = $this->job(chatId: 987654321, created: 100);
        $expected = [];
        foreach ([null, 0, (int) $this->chat->getId()] as $i => $chatId) {
            $expected[] = $this->job(chatId: $chatId, created: 200 + $i);
        }
        $device = (new DesktopDevice())->setOwnerId((int) $this->owner->getId())->setStatus(DesktopDevice::STATUS_ACTIVE);
        (new \ReflectionProperty(DesktopDevice::class, 'id'))->setValue($device, 5);
        $jobs = static::getContainer()->get(DesktopJobStore::class);

        $leased = [];
        for ($i = 0; $i < 4; ++$i) {
            $leased[] = $jobs->leaseForDevice($device)?->getId();
        }

        self::assertSame([...$expected, null], $leased);
        self::assertFalse($this->db->fetchOne('SELECT BID FROM BDESKTOPJOBS WHERE BID = ?', [$ofDeleted]), 'It held what the chat asked for.');
    }

    /** A chat that changed hands can have left a row in the search and a digest with somebody who does not write in it any more. */
    public function testWhatAFormerOwnerHasOfTheChatGoesToo(): void
    {
        $former = $this->newUser('chat-asked-former');
        $chatId = (int) $this->chat->getId();
        foreach ([$chatId, (int) $this->chat()->getId()] as $id) {
            $this->db->insert('BSEARCHINDEX', ['BUSERID' => $former->getId(), 'BKIND' => 'chat', 'BREFID' => (string) $id, 'BTITLE' => 'Holiday'] + $this->empties('BSEARCHINDEX'));
            $this->db->insert('BMESSAGEDIGESTS', ['BID' => $id, 'BUSERID' => $former->getId(), 'BCHATID' => $id, 'BMESSAGEID' => $id, 'BTITLE' => 'Holiday']);
        }

        $this->delete();

        self::assertNotContains((string) $chatId, $this->db->fetchFirstColumn("SELECT BREFID FROM BSEARCHINDEX WHERE BKIND = 'chat' AND BUSERID = ?", [$former->getId()]));
        self::assertCount(1, $this->db->fetchFirstColumn("SELECT BREFID FROM BSEARCHINDEX WHERE BKIND = 'chat' AND BUSERID = ?", [$former->getId()]));
        self::assertSame(['Holiday'], $this->db->fetchFirstColumn("SELECT BTITLE FROM BMESSAGEDIGESTS WHERE BUSERID = ? AND BTITLE <> ''", [$former->getId()]));
    }

    private function delete(): void
    {
        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $this->chat);
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Holiday')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setDirection('IN')
            ->setStatus('complete')
            ->setText('Write to the hotel');
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    /** @return string its id */
    private function newRun(): string
    {
        $runId = strtoupper(substr(bin2hex(random_bytes(13)), 0, 26));
        $this->db->insert('BRUNS', ['BCHATID' => $this->chat->getId(), 'BUSERID' => $this->owner->getId(), 'BKIND' => 'chat', 'BUUID' => $runId, 'BSTATUS' => 'completed'] + $this->empties('BRUNS'));

        return $runId;
    }

    private function approval(string $requestedBy, string $status): Approval
    {
        $approval = new Approval((int) $this->owner->getId(), $requestedBy, 'custom:mail', 'write', time() + 3600);
        $approval->setArgs(['to' => 'hotel@example.com']);
        $approval->setPreview('Send a mail to hotel@example.com');
        match ($status) {
            Approval::STATUS_PENDING => null,
            Approval::STATUS_APPROVED => $approval->markApproved((int) $this->owner->getId()),
            Approval::STATUS_REJECTED => $approval->markRejected((int) $this->owner->getId()),
            Approval::STATUS_EXECUTED => $approval->markExecuted('custom:3:200'),
            default => throw new \LogicException($status),
        };
        if (Approval::STATUS_APPROVED === $status) {
            // Taken off when the call has run, which changes the arguments of the loaded approval.
            $approval->sealArgs('sealed');
        }
        $this->em->persist($approval);
        $this->em->flush();
        if (Approval::STATUS_PENDING !== $status) {
            $this->db->update('BAPPROVALS', ['BDECIDEDAT' => 1000], ['BID' => $approval->getId()]);
        }

        return $approval;
    }

    /** Without the entity manager, for the middle of a deletion. */
    private function insertApproval(string $requestedBy): int
    {
        $this->db->insert('BAPPROVALS', ['BOWNERID' => $this->owner->getId(), 'BREQUESTEDBY' => $requestedBy, 'BTOOL' => 'custom:mail', 'BSIDEEFFECT' => 'write', 'BARGS' => '{"to":"hotel@example.com"}', 'BPREVIEW' => 'Send a mail', 'BSTATUS' => Approval::STATUS_PENDING, 'BEXPIRESAT' => time() + 3600, 'BCREATED' => time()]);

        return (int) $this->db->lastInsertId();
    }

    private function job(?int $chatId = null, ?int $messageId = null, int $created = 100): int
    {
        $this->db->insert('BDESKTOPJOBS', ['BOWNERID' => $this->owner->getId(), 'BCHATID' => $chatId, 'BMESSAGEID' => $messageId, 'BSTATUS' => DesktopJob::STATUS_QUEUED, 'BCREATED' => $created]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $table, int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.$table.' WHERE BID = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, int|string> a value for every column that needs one
     */
    private function empties(string $table): array
    {
        $empties = [];
        foreach ($this->db->fetchAllAssociative("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
            $empties[(string) $column['COLUMN_NAME']] = str_ends_with((string) $column['DATA_TYPE'], 'int') ? 0 : ('longtext' === $column['DATA_TYPE'] ? '[]' : '');
        }

        return $empties;
    }
}
