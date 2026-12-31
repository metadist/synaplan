<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Widget;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Widget\VisitorChatDeletion;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use App\Tests\Trait\InterceptsSqlTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The owner of a widget deletes the chat of a visitor in the list of all
 * their chats, where nothing but the chat is picked.
 */
final class VisitorChatInTheChatListTest extends KernelTestCase
{
    use CreatesTestEntities;
    use CreatesWidgetTests;
    use InterceptsSqlTrait;

    private User $owner;
    private Widget $widget;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->createUser('widget-list');
        $this->widget = $this->widgetOf($this->owner);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    /** Earlier releases took the chat id from the browser, so several sessions can name one chat. In the inbox such a chat stays with the other session. */
    public function testEverySessionOfTheChatGoesWithItsUploads(): void
    {
        $chat = $this->chatOf($this->owner);
        $sessions = [
            $this->sessionOn($this->widget, 'sess_1', $chat, time()),
            $this->sessionOn($this->widgetOf($this->owner), 'sess_2', $chat, time()),
        ];
        $uploads = array_map($this->uploadIn(...), $sessions);
        $other = $this->sessionOn($this->widget, 'sess_3', $this->chatOf($this->owner), time());
        [, $keptUpload] = $this->uploadIn($other);
        $gone = [
            Chat::class => [(int) $chat->getId()],
            WidgetSession::class => array_map(static fn (WidgetSession $session): int => (int) $session->getId(), $sessions),
            File::class => array_map(static fn (array $upload): int => (int) $upload[0]->getId(), $uploads),
        ];
        $otherId = (int) $other->getId();

        $this->delete($chat);

        foreach ($gone as $class => $ids) {
            foreach ($ids as $id) {
                self::assertFalse($this->isStored($class, $id), $class);
            }
        }
        foreach ($uploads as [, $path]) {
            self::assertFileDoesNotExist($path);
        }
        self::assertTrue($this->isStored(WidgetSession::class, $otherId));
        self::assertFileExists($keptUpload);
    }

    public function testAChatWithoutASessionIsDeletedLikeAnyOther(): void
    {
        $chatId = (int) $this->delete($this->chatOf($this->owner));

        self::assertFalse($this->isStored(Chat::class, $chatId));
    }

    /** The widget is gone, or belongs to somebody else. The session is emptied and stays: it is not this owner's to delete. */
    public function testASessionOfAWidgetThatIsNotTheOwnersIsOnlyEmptied(): void
    {
        $deleted = $this->widgetOf($this->owner);
        $foreign = $this->widgetOf($this->createUser('widget-list-other'));
        $chat = $this->chatOf($this->owner);
        $sessionIds = [];
        foreach ([$deleted, $foreign] as $widget) {
            $session = $this->sessionOn($widget, 'sess_1', $chat, time())->setTitle('Order 4711')->setCustomFieldValues(['customer' => 'Ada'])->setMessageCount(2);
            $this->em->flush();
            $sessionIds[] = (int) $session->getId();
        }
        $this->em->getConnection()->executeStatement('DELETE FROM BWIDGETS WHERE BID = ?', [$deleted->getId()]);
        // A node of the release before writes this column while the installation is updated.
        $this->em->getConnection()->executeStatement("UPDATE BWIDGET_SESSIONS SET BLAST_MESSAGE_PREVIEW = 'Order 4711' WHERE BCHATID = ?", [$chat->getId()]);

        $chatId = $this->delete($chat);

        self::assertFalse($this->isStored(Chat::class, $chatId));
        $this->em->clear();
        foreach ($sessionIds as $id) {
            $session = $this->em->find(WidgetSession::class, $id);
            self::assertInstanceOf(WidgetSession::class, $session);
            self::assertTrue($session->isForgotten());
            self::assertNull($this->em->getConnection()->fetchOne('SELECT BLAST_MESSAGE_PREVIEW FROM BWIDGET_SESSIONS WHERE BID = ?', [$id]));
        }
    }

    /** The deletion empties the row in the database, {@see WidgetSession::forgetContent()} a loaded one. Both have to leave the same. */
    public function testADeletedChatLeavesOfItsSessionWhatForgettingItLeaves(): void
    {
        $foreign = $this->widgetOf($this->createUser('widget-list-other'));
        $chat = $this->chatOf($this->owner);
        $rows = [];
        foreach ([$chat, null] as $of) {
            $session = $this->sessionOn($foreign, null === $of ? 'sess_2' : 'sess_1', $of, 1000)
                ->setMode(WidgetSession::MODE_WAITING)->setTitle('Order 4711')->setMessageCount(4)->setFileCount(1)->setCountry('DE')
                ->setCustomFieldValues(['customer' => 'Ada'])->setIsFavorite(true)->takeOver(7);
            null === $of ? $session->forgetContent() : null;
            $this->em->flush();
            $rows[] = (int) $session->getId();
        }

        $this->delete($chat);

        $left = array_map(fn (int $id): array|false => $this->em->getConnection()->fetchAssociative('SELECT * FROM BWIDGET_SESSIONS WHERE BID = ?', [$id]), $rows);
        self::assertIsArray($left[0]);
        self::assertIsArray($left[1]);
        self::assertSame(['BID', 'BSESSIONID'], array_keys(array_diff_assoc(array_map(json_encode(...), $left[0]), array_map(json_encode(...), $left[1]))));
    }

    /** The visitor writes again before the deletion has come to their session. */
    public function testAVisitorWhoStartsTheirNextChatMeanwhileKeepsIt(): void
    {
        $chat = $this->chatOf($this->owner);
        $session = $this->sessionOn($this->widget, 'sess_1', $chat, time());
        [, $oldUpload] = $this->uploadIn($session);
        $next = (int) $this->chatOf($this->owner)->getId();
        $newUpload = null;
        $this->beforeSql('/^DELETE FROM BWIDGET_SESSIONS/', function () use ($session, $next, &$newUpload): bool {
            $this->em->getConnection()->executeStatement('UPDATE BWIDGET_SESSIONS SET BCHATID = ? WHERE BID = ?', [$next, $session->getId()]);
            [, $newUpload] = $this->uploadIn($session);

            return true;
        });

        $this->delete($chat);

        $this->em->clear();
        self::assertSame($next, (int) $this->em->find(WidgetSession::class, $session->getId())?->getChatId());
        self::assertFileDoesNotExist($oldUpload);
        self::assertNotNull($newUpload);
        self::assertFileExists($newUpload);
    }

    /** The widget uploads a file before the message that opens the next chat. */
    public function testAVisitorWhoUploadsForTheirNextMessageMeanwhileKeepsTheUpload(): void
    {
        $chat = $this->chatOf($this->owner);
        $session = $this->sessionOn($this->widget, 'sess_1', $chat, time());
        [, $oldUpload] = $this->uploadIn($session);
        $newUpload = null;
        $this->beforeSql('/^DELETE FROM BWIDGET_SESSIONS/', function () use ($session, &$newUpload): bool {
            [, $newUpload] = $this->uploadIn($session);

            return true;
        });

        $this->delete($chat);

        self::assertTrue($this->isStored(WidgetSession::class, $session->getId()), 'A file without its session is attached to no message.');
        self::assertFileDoesNotExist($oldUpload);
        self::assertNotNull($newUpload);
        self::assertFileExists($newUpload);
    }

    public function testAnUploadThatCouldNotBeDeletedGoesWithTheHourlyRun(): void
    {
        $chat = $this->chatOf($this->owner);
        [$upload] = $this->uploadIn($this->sessionOn($this->widget, 'sess_1', $chat, time()));
        $uploadId = (int) $upload->getId();
        $this->em->getConnection()->executeStatement('UPDATE BFILES SET BCREATEDAT = ? WHERE BID = ?', [time() - 7200, $uploadId]);
        $this->refuseSqlOnce('/^DELETE FROM BFILES/');

        $this->delete($chat);
        self::assertTrue($this->isStored(File::class, $uploadId));

        // The refused statement closed the entity manager. The hourly run is a process of its own.
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull(self::$kernel);
        self::assertSame(Command::SUCCESS, (new CommandTester((new Application(self::$kernel))->find('app:widget:reap-tests')))->execute([]));
        self::assertFalse($this->isStored(File::class, $uploadId));
    }

    public function testNothingOfTheVisitorGoesWhenTheChatBelongsToSomebodyElseByNow(): void
    {
        $chat = $this->chatOf($this->owner);
        $session = $this->sessionOn($this->widget, 'sess_1', $chat, time());
        [, $upload] = $this->uploadIn($session);
        $other = $this->createUser('widget-list-other');
        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BUSERID = ? WHERE BID = ?', [$other->getId(), $chat->getId()]);

        $chatId = $this->delete($chat);

        self::assertTrue($this->isStored(Chat::class, $chatId));
        self::assertTrue($this->isStored(WidgetSession::class, $session->getId()));
        self::assertFileExists($upload);
    }

    private function delete(Chat $chat): int
    {
        $chatId = (int) $chat->getId();
        static::getContainer()->get(VisitorChatDeletion::class)->deleteChat((int) $this->owner->getId(), $chat);

        return $chatId;
    }
}
