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
use App\Service\Widget\DeletedWidgetCleanup;
use App\Service\Widget\WidgetDeletion;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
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

        $this->delete($widget);

        foreach ([$visitor, $internal, $test] as $gone) {
            $this->assertGone($gone);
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

        $this->delete($widget);

        self::assertTrue($this->isStored(Chat::class, (int) $ownChat->getId()), 'An ordinary chat of the owner stays.');
        self::assertTrue($this->isStored(Chat::class, $otherVisitor['chat']), 'A chat of another widget stays.');
        self::assertFalse($this->isStored(WidgetSession::class, $first));
        self::assertFalse($this->isStored(WidgetSession::class, $second));
    }

    /**
     * An answer that was on its way writes to the row once more.
     */
    public function testARecentRowIsEmptiedAtOnceAndDeletedLater(): void
    {
        $owner = $this->createUser('widget-recent');
        $widget = $this->widgetOf($owner);
        $visitor = $this->visitorOf($widget, $owner, 'sess_a', WidgetSession::MODE_AI, time());

        $this->delete($widget);

        $this->assertContentGone($visitor);
        $row = $this->em->find(WidgetSession::class, $visitor['session']);
        self::assertNotNull($row);
        self::assertSame([null, null, null, null, 0], [
            $row->getChatId(), $row->getTitle(), $row->getLastMessagePreview(), $row->getCustomFieldValues(), $row->getMessageCount(),
        ]);

        $late = $this->chatOf($owner);
        $row = $this->em->find(WidgetSession::class, $visitor['session']);
        $row->setChatId((int) $late->getId())->setLastMessage(time() - self::LONG_AGO)->setCreated(time() - self::LONG_AGO);
        $this->em->flush();
        $this->hourlyRun();

        self::assertFalse($this->isStored(Chat::class, (int) $late->getId()));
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
        self::assertStringContainsString('Would delete the contents of', $display);
        self::assertTrue($this->isStored(Chat::class, $visitor['chat']), 'A dry run deletes nothing.');
        self::assertTrue($this->isStored(File::class, $single['file']), 'A dry run deletes nothing.');

        $this->hourlyRun();

        $this->assertGone($visitor);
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
        $this->assertGone($sessions[0]);
        self::assertTrue($this->isStored(Chat::class, $sessions[1]['chat']));

        $second = $cleanup->ofWidget($widget->getWidgetId(), (int) $first->continueAfter, time());
        self::assertSame($sessions[1]['session'], $second->continueAfter);
        $third = $cleanup->ofWidget($widget->getWidgetId(), (int) $second->continueAfter, time());
        self::assertNull($third->continueAfter);
        $this->assertGone($sessions[2]);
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
    private function assertGone(array $visitor): void
    {
        $this->assertContentGone($visitor);
        self::assertFalse($this->isStored(WidgetSession::class, $visitor['session']));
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
