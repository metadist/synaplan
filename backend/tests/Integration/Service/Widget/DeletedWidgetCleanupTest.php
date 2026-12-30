<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Widget;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetEvent;
use App\Entity\WidgetSession;
use App\Entity\WidgetSummary;
use App\Message\DeleteWidgetConversations;
use App\MessageHandler\DeleteWidgetConversationsHandler;
use App\Service\File\UserUploadPathBuilder;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\MariaDBVectorStorage;
use App\Service\Widget\DeletedWidgetCleanup;
use App\Service\Widget\WidgetDeletion;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * Deleting a widget deletes what its visitors wrote and uploaded, and nothing
 * else of the account.
 */
final class DeletedWidgetCleanupTest extends KernelTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;

    private const LONG_AGO = 7200;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testADeletedWidgetTakesItsChatsUploadsSummariesAndEventsAlong(): void
    {
        $owner = $this->createUser('widget-gone');
        $widget = $this->widgetOf($owner);
        $kept = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a');
        $internal = $this->visitorOf($widget, $owner, 'sess_b', WidgetSession::MODE_INTERNAL);
        $test = $this->visitorOf($widget, $owner, 'test_c');
        $other = $this->visitorOf($kept, $owner, 'sess_a');
        $ownChat = (int) $this->chatOf($owner, 'web')->getId();
        $summary = (int) $this->summaryOf($widget)->getId();
        $keptSummary = (int) $this->summaryOf($kept)->getId();
        $event = (int) $this->eventOf($widget)->getId();
        $keptEvent = (int) $this->eventOf($kept)->getId();

        $widgetId = $widget->getWidgetId();
        $this->delete($widget);

        foreach ([$visitor, $internal, $test] as $gone) {
            $this->assertContentGone($gone);
        }
        $this->anHourAfterTheDeletion($widgetId);
        foreach ([$visitor, $internal, $test] as $gone) {
            self::assertFalse($this->isStored(WidgetSession::class, $gone['session']));
        }
        self::assertTrue($this->isStored(Chat::class, $other['chat']));
        self::assertTrue($this->isStored(File::class, $other['file']));
        self::assertFileExists($other['bytes']);
        self::assertTrue($this->isStored(WidgetSession::class, $other['session']));
        self::assertTrue($this->isStored(Chat::class, $ownChat));
        self::assertFalse($this->isStored(WidgetSummary::class, $summary));
        self::assertTrue($this->isStored(WidgetSummary::class, $keptSummary));
        self::assertFalse($this->isStored(WidgetEvent::class, $event));
        self::assertTrue($this->isStored(WidgetEvent::class, $keptEvent));
    }

    public function testNothingIsDeletedWhileTheWidgetExists(): void
    {
        $owner = $this->createUser('widget-stays');
        $widget = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a');

        $this->handle($widget->getWidgetId());
        $this->hourlyRun();

        self::assertTrue($this->isStored(Chat::class, $visitor['chat']));
        self::assertTrue($this->isStored(File::class, $visitor['file']));
        self::assertTrue($this->isStored(WidgetSession::class, $visitor['session']));
    }

    /**
     * Earlier releases took the chat id from the visitor's browser.
     */
    public function testASessionThatNamesAForeignChatDoesNotDeleteIt(): void
    {
        $owner = $this->createUser('widget-named');
        $widget = $this->widgetOf($owner);
        $kept = $this->widgetOf($owner);
        $ownChat = $this->chatOf($owner, 'web');
        $otherVisitor = $this->visitorOf($kept, $owner, 'sess_other');
        $old = time() - self::LONG_AGO;
        $first = (int) $this->sessionOn($widget, 'sess_1', $ownChat, $old)->getId();
        $second = (int) $this->sessionOn($widget, 'sess_2', $this->em->find(Chat::class, $otherVisitor['chat']), $old)->getId();

        $widgetId = $widget->getWidgetId();
        $this->delete($widget);
        $this->anHourAfterTheDeletion($widgetId);

        self::assertTrue($this->isStored(Chat::class, (int) $ownChat->getId()), 'An ordinary chat of the owner stays.');
        self::assertTrue($this->isStored(Chat::class, $otherVisitor['chat']), 'A chat of another widget stays.');
        self::assertFalse($this->isStored(WidgetSession::class, $first));
        self::assertFalse($this->isStored(WidgetSession::class, $second));
    }

    /**
     * A message or an answer that was on its way writes to the row once more,
     * also when the visitor was away for hours before.
     */
    public function testARowIsEmptiedAtOnceAndDeletedAnHourLater(): void
    {
        $owner = $this->createUser('widget-recent');
        $widget = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a');

        $widgetId = $widget->getWidgetId();
        $this->delete($widget);

        $empty = static::getContainer()->get(DeletedWidgetCleanup::class)->ofWidget($widgetId, 0, time() + 60);
        self::assertSame([0, null], [$empty->sessions, $empty->continueAfter], 'An empty row is left alone for the hour, and not counted again.');
        $this->assertContentGone($visitor);
        $row = $this->em->find(WidgetSession::class, $visitor['session']);
        self::assertNotNull($row);
        self::assertSame([null, null, null, null, 0], [
            $row->getChatId(), $row->getTitle(), $row->getLastMessagePreview(), $row->getCustomFieldValues(), $row->getMessageCount(),
        ]);

        $late = $this->chatOf($owner);
        $row = $this->em->find(WidgetSession::class, $visitor['session']);
        $row->setChatId((int) $late->getId())->setLastMessage(time());
        $this->em->flush();
        $this->hourlyRun();

        self::assertFalse($this->isStored(Chat::class, (int) $late->getId()));
        self::assertTrue($this->isStored(WidgetSession::class, $visitor['session']));

        [$upload, $bytes] = $this->uploadIn($this->em->find(WidgetSession::class, $visitor['session']));
        $uploadId = (int) $upload->getId();
        $this->anHourAfterTheDeletion($widgetId);

        self::assertFalse($this->isStored(File::class, $uploadId));
        self::assertFileDoesNotExist($bytes);
        self::assertFalse($this->isStored(WidgetSession::class, $visitor['session']));
    }

    /**
     * Widgets that earlier releases deleted, and uploads whose session went
     * when a single visitor chat or the account was deleted.
     */
    public function testTheHourlyRunFindsWhatEarlierReleasesLeft(): void
    {
        $owner = $this->createUser('widget-earlier');
        $widget = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a');
        $kept = $this->widgetOf($owner);
        $single = $this->visitorOf($kept, $owner, 'sess_single');
        $fresh = $this->visitorOf($kept, $owner, 'sess_fresh');
        $this->em->remove($this->em->find(Widget::class, $widget->getId()));
        $this->em->remove($this->em->find(WidgetSession::class, $single['session']));
        $this->em->remove($this->em->find(WidgetSession::class, $fresh['session']));
        $this->em->find(File::class, $single['file'])->setCreatedAt(time() - self::LONG_AGO);
        $this->em->flush();

        $display = $this->hourlyRun(['--dry-run' => true]);
        self::assertStringContainsString('Would clean up', $display);
        self::assertTrue($this->isStored(Chat::class, $visitor['chat']), 'A dry run deletes nothing.');
        self::assertTrue($this->isStored(File::class, $single['file']), 'A dry run deletes nothing.');

        $this->hourlyRun();

        $this->assertContentGone($visitor);
        self::assertFalse($this->isStored(File::class, $single['file']));
        self::assertFileDoesNotExist($single['bytes']);
        self::assertTrue($this->isStored(File::class, $fresh['file']), 'An upload of this minute may belong to a session that is being stored.');
    }

    /**
     * Only a visitor's upload has no account. A file of an account is never
     * taken for one, whatever its session column holds.
     */
    public function testAFileOfAnAccountIsNeverTakenForAnUploadWithoutSession(): void
    {
        $owner = $this->createUser('widget-library');
        $session = $this->visitorOf($this->widgetOf($owner), $owner, 'sess_a');
        $mine = $this->em->find(File::class, $session['file']);
        $mine->setUserId((int) $owner->getId())->setUserSessionId(987654321)->setCreatedAt(time() - self::LONG_AGO);
        $this->em->flush();

        $this->hourlyRun();

        self::assertTrue($this->isStored(File::class, $session['file']));
        self::assertFileExists($session['bytes']);
    }

    /**
     * Earlier releases indexed uploads under the widget's owner. Search leaves
     * such an entry out only while the file's row exists, so an entry that
     * outlived the row would be found as the owner's knowledge.
     */
    public function testAnUploadLeavesTheSearchIndexOfTheOwner(): void
    {
        $owner = $this->createUser('widget-indexed');
        $kept = $this->widgetOf($owner);
        $widget = $this->widgetOf($owner);
        $withoutSession = $this->visitorOf($kept, $owner, 'sess_single');
        $withoutChat = $this->visitorOf($widget, $owner, 'sess_a');
        foreach ([$withoutSession, $withoutChat] as $visitor) {
            $this->indexUnder($owner, $visitor['file']);
        }
        $this->em->find(File::class, $withoutSession['file'])->setCreatedAt(time() - self::LONG_AGO);
        $this->em->remove($this->em->find(WidgetSession::class, $withoutSession['session']));
        $this->em->find(WidgetSession::class, $withoutChat['session'])->setChatId(null);
        $this->em->flush();

        $this->delete($widget);
        $this->hourlyRun();

        foreach ([$withoutSession, $withoutChat] as $visitor) {
            self::assertFalse($this->isStored(File::class, $visitor['file']));
            self::assertSame(0, $this->indexEntriesOf($visitor['file']));
        }
    }

    /**
     * The owner still sees the chat, so its file still opens.
     */
    public function testAnUploadThatAStoredMessageShowsStays(): void
    {
        $owner = $this->createUser('widget-shown');
        $visitor = $this->visitorOf($this->widgetOf($owner), $owner, 'sess_a');
        $message = $this->em->getRepository(Message::class)->findOneBy(['chatId' => $visitor['chat']]);
        self::assertNotNull($message);
        $message->addFile($this->em->find(File::class, $visitor['file'])->setCreatedAt(time() - self::LONG_AGO));
        $this->em->remove($this->em->find(WidgetSession::class, $visitor['session']));
        $this->em->flush();

        $this->hourlyRun();

        self::assertTrue($this->isStored(File::class, $visitor['file']));
        self::assertFileExists($visitor['bytes']);
    }

    /**
     * A failed write closes the entity manager. The same row can fail in every
     * run, so the rows after it would never be deleted.
     */
    public function testAChatThatCannotBeDeletedDoesNotHoldUpTheOthers(): void
    {
        $owner = $this->createUser('widget-stuck');
        $widget = $this->widgetOf($owner);
        $stuck = $this->visitorOf($widget, $owner, 'sess_1');
        $next = $this->visitorOf($widget, $owner, 'sess_2');
        $widgetId = $widget->getWidgetId();
        $this->em->remove($this->em->find(Widget::class, $widget->getId()));
        $this->em->flush();
        $refuse = new class($stuck['chat']) {
            public function __construct(private readonly int $chatId)
            {
            }

            public function preRemove(PreRemoveEventArgs $args): void
            {
                $entity = $args->getObject();
                if ($entity instanceof Chat && (int) $entity->getId() === $this->chatId) {
                    throw new \RuntimeException('refused');
                }
            }
        };
        $events = $this->em->getEventManager();
        $events->addEventListener([Events::preRemove], $refuse);

        try {
            $result = static::getContainer()->get(DeletedWidgetCleanup::class)->ofWidget($widgetId, 0, time() + 60);
        } finally {
            $events->removeEventListener([Events::preRemove], $refuse);
        }

        self::assertSame([1, 1, null], [$result->sessions, $result->failed, $result->continueAfter]);
        self::assertTrue($this->isStored(Chat::class, $stuck['chat']));
        self::assertSame(1, $this->em->getRepository(Message::class)->count(['chatId' => $stuck['chat']]), 'A deletion that failed is taken back as a whole.');
        $this->assertContentGone($next);

        $this->hourlyRun();
        $this->assertContentGone($stuck);
    }

    /**
     * The job of the widget and the hourly run can work at the same time.
     */
    public function testASessionAnotherRunIsWorkingOnIsLeftToIt(): void
    {
        $owner = $this->createUser('widget-two-runs');
        $widget = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a');
        $widgetId = $widget->getWidgetId();
        $lock = static::getContainer()->get(LockFactory::class)->createLock('deleted-widget-session-'.$visitor['session']);
        self::assertTrue($lock->acquire());

        try {
            $this->delete($widget);
            self::assertTrue($this->isStored(Chat::class, $visitor['chat']));
        } finally {
            $lock->release();
        }

        $this->handle($widgetId);
        $this->assertContentGone($visitor);
    }

    public function testAWidgetWithManyChatsIsDeletedInPieces(): void
    {
        $owner = $this->createUser('widget-many');
        $widget = $this->widgetOf($owner);
        $sessions = [];
        foreach (range(1, 3) as $n) {
            $sessions[] = $this->visitorOf($widget, $owner, 'sess_'.$n);
        }
        $this->em->remove($this->em->find(Widget::class, $widget->getId()));
        $this->em->flush();
        $cleanup = static::getContainer()->get(DeletedWidgetCleanup::class);

        // The time is up from the start: each call still gets one session further.
        $first = $cleanup->ofWidget($widget->getWidgetId(), 0, time());
        self::assertSame([1, $sessions[0]['session']], [$first->sessions, $first->continueAfter]);
        $this->assertContentGone($sessions[0]);
        self::assertTrue($this->isStored(Chat::class, $sessions[1]['chat']));

        $second = $cleanup->ofWidget($widget->getWidgetId(), (int) $first->continueAfter, time());
        self::assertSame($sessions[1]['session'], $second->continueAfter);
        $third = $cleanup->ofWidget($widget->getWidgetId(), (int) $second->continueAfter, time());
        self::assertNull($third->continueAfter);
        $this->assertContentGone($sessions[2]);
    }

    public function testTheDeletionIsQueuedAndNotPartOfTheRequest(): void
    {
        $senders = static::getContainer()->get('messenger.senders_locator');
        self::assertInstanceOf(SendersLocatorInterface::class, $senders);

        self::assertSame(
            ['async_index'],
            array_keys(iterator_to_array($senders->getSenders(new Envelope(new DeleteWidgetConversations('wdg_1'))))),
        );
    }

    /** The way a person deletes it, then the job the request queued. */
    private function delete(Widget $widget): void
    {
        $widgetId = $widget->getWidgetId();
        static::getContainer()->get(WidgetDeletion::class)->delete($this->em->find(Widget::class, $widget->getId()));
        $this->handle($widgetId);
    }

    private function handle(string $widgetId): void
    {
        (static::getContainer()->get(DeleteWidgetConversationsHandler::class))(new DeleteWidgetConversations($widgetId));
    }

    private function anHourAfterTheDeletion(string $widgetId): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE BWIDGET_SESSIONS SET BLASTMESSAGE = ?, BCREATED = ? WHERE BWIDGETID = ?',
            [time() - self::LONG_AGO, time() - self::LONG_AGO, $widgetId],
        );
        $this->em->clear();
        $this->hourlyRun();
    }

    /**
     * @param array<string, bool> $input
     */
    private function hourlyRun(array $input = []): string
    {
        self::assertNotNull(self::$kernel);
        $command = (new Application(self::$kernel))->find('app:widget:reap-tests');
        $tester = new CommandTester($command);
        $tester->execute($input);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return array{session: int, chat: int, file: int, bytes: string}
     */
    private function visitorOf(Widget $widget, User $owner, string $sessionId, string $mode = WidgetSession::MODE_AI, ?int $lastMessage = null): array
    {
        $chat = $this->chatOf($owner);
        $session = $this->sessionOn($widget, $sessionId, $chat, $lastMessage ?? time() - self::LONG_AGO);
        $session->setMode($mode)->setTitle('Order 4711')->setLastMessagePreview('Order 4711')->setMessageCount(1)->setCustomFieldValues(['customer' => 'Ada']);
        $this->em->flush();
        [$file, $bytes] = $this->uploadIn($session);

        return ['session' => (int) $session->getId(), 'chat' => (int) $chat->getId(), 'file' => (int) $file->getId(), 'bytes' => $bytes];
    }

    /** The file moves to the owner's folder, where uploads are stored. */
    private function indexUnder(User $owner, int $fileId): void
    {
        $folder = (new UserUploadPathBuilder())->buildUserBaseRelativePath((int) $owner->getId());
        $this->em->find(File::class, $fileId)->setFilePath($folder.'/2026/12/order_'.$fileId.'.txt');
        $this->em->flush();
        static::getContainer()->get(MariaDBVectorStorage::class)->storeChunk(new VectorChunk(
            userId: (int) $owner->getId(),
            fileId: $fileId,
            groupKey: 'WIDGET:wdg_1',
            fileType: 0,
            chunkIndex: 0,
            startLine: 0,
            endLine: 1,
            text: 'Order 4711',
            vector: array_fill(0, 1024, 0.1),
        ));
        self::assertSame(1, $this->indexEntriesOf($fileId));
    }

    private function indexEntriesOf(int $fileId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BRAG WHERE BMID = ?', [$fileId]);
    }

    private function summaryOf(Widget $widget): WidgetSummary
    {
        return $this->persistEntity((new WidgetSummary())->setWidgetId($widget->getWidgetId())->setDate((int) date('Ymd')));
    }

    private function eventOf(Widget $widget): WidgetEvent
    {
        return $this->persistEntity(new WidgetEvent($widget->getWidgetId(), 'sess_a', 'message', ['text' => 'Order 4711'], time() + 3600));
    }

    /**
     * @param array{session: int, chat: int, file: int, bytes: string} $visitor
     */
    private function assertContentGone(array $visitor): void
    {
        self::assertFalse($this->isStored(Chat::class, $visitor['chat']));
        self::assertSame(0, $this->em->getRepository(Message::class)->count(['chatId' => $visitor['chat']]));
        self::assertFalse($this->isStored(File::class, $visitor['file']));
        self::assertFileDoesNotExist($visitor['bytes']);
    }
}
