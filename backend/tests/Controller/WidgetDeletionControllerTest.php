<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Share;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Message\DeleteWidgetConversations;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\WidgetKind;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Deleting a widget, or single visitor chats of it, over the API.
 */
final class WidgetDeletionControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;
    use CreatesWidgetTests;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testDeletingAWidgetDeletesItsSharesAndQueuesItsChats(): void
    {
        $owner = $this->createUser('widget-delete-owner');
        $widget = $this->widgetOf($owner);
        $widgetId = $widget->getWidgetId();
        $id = (int) $widget->getId();
        $share = (int) $this->share($widget, $this->createUser('widget-delete-reader'), Permission::Read)->getId();

        $this->delete('/api/v1/widgets/'.$widgetId, $owner);

        self::assertResponseIsSuccessful();
        self::assertSame([$widgetId], $this->queuedWidgets());
        self::assertFalse($this->isStored(Widget::class, $id));
        self::assertFalse($this->isStored(Share::class, $share));
    }

    public function testOnlyThoseWhoManageTheWidgetDeleteItAndItsChats(): void
    {
        $owner = $this->createUser('widget-delete-owner');
        $widget = $this->widgetOf($owner);
        $id = (int) $widget->getId();
        $editor = $this->createUser('widget-delete-editor');
        $manager = $this->createUser('widget-delete-manager');
        $this->share($widget, $editor, Permission::Edit);
        $this->share($widget, $manager, Permission::Manage);
        $uri = '/api/v1/widgets/'.$widget->getWidgetId();

        foreach ([$this->createUser('widget-delete-stranger'), $editor] as $refused) {
            $this->delete($uri, $refused);
            self::assertResponseStatusCodeSame(403);
            self::assertSame([], $this->queuedWidgets());
            self::assertTrue($this->isStored(Widget::class, $id));
        }

        $this->delete($uri, $manager);
        self::assertResponseIsSuccessful();
        self::assertSame([$widget->getWidgetId()], $this->queuedWidgets());
        self::assertFalse($this->isStored(Widget::class, $id));
    }

    public function testDeletingSingleVisitorChatsDeletesTheirUploads(): void
    {
        $owner = $this->createUser('widget-delete-owner');
        $widget = $this->widgetOf($owner);
        $gone = $this->chatOf($owner);
        $kept = $this->chatOf($owner);
        $goneSession = $this->sessionOn($widget, 'sess_gone', $gone, time());
        $keptSession = $this->sessionOn($widget, 'sess_kept', $kept, time());
        [$goneFile, $goneBytes] = $this->uploadIn($goneSession);
        [$keptFile, $keptBytes] = $this->uploadIn($keptSession);
        $ids = [$gone->getId(), $goneSession->getId(), $goneFile->getId(), $kept->getId(), $keptSession->getId(), $keptFile->getId()];

        $this->delete('/api/v1/widgets/'.$widget->getWidgetId().'/sessions', $owner, ['sessionIds' => ['sess_gone']]);

        self::assertSame(['success' => true, 'deleted' => 1], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertFalse($this->isStored(Chat::class, $ids[0]));
        self::assertFalse($this->isStored(WidgetSession::class, $ids[1]));
        self::assertFalse($this->isStored(File::class, $ids[2]));
        self::assertFileDoesNotExist($goneBytes);
        self::assertTrue($this->isStored(Chat::class, $ids[3]));
        self::assertTrue($this->isStored(WidgetSession::class, $ids[4]));
        self::assertTrue($this->isStored(File::class, $ids[5]));
        self::assertFileExists($keptBytes);
    }

    /**
     * Earlier releases took the chat id from the visitor's browser.
     */
    public function testDeletingASingleVisitorChatKeepsAChatThatIsNotItsOwn(): void
    {
        $owner = $this->createUser('widget-delete-owner');
        $widget = $this->widgetOf($owner);
        $ordinary = $this->chatOf($owner, 'web');
        $shared = $this->chatOf($owner);
        $rows = [
            $this->sessionOn($widget, 'sess_ordinary', $ordinary, time())->getId(),
            $this->sessionOn($widget, 'sess_shared', $shared, time())->getId(),
        ];
        $kept = $this->sessionOn($widget, 'sess_kept', $shared, time())->getId();
        $chats = [$ordinary->getId(), $shared->getId()];
        $uri = '/api/v1/widgets/'.$widget->getWidgetId().'/sessions';

        $this->delete($uri, $owner, ['sessionIds' => ['sess_ordinary', 'sess_shared']]);

        self::assertResponseIsSuccessful();
        foreach ($rows as $row) {
            self::assertFalse($this->isStored(WidgetSession::class, $row));
        }
        self::assertTrue($this->isStored(WidgetSession::class, $kept));
        self::assertTrue($this->isStored(Chat::class, $chats[0]), 'An ordinary chat of the owner stays.');
        self::assertTrue($this->isStored(Chat::class, $chats[1]), 'The chat of another visitor stays.');

        $this->delete($uri, $owner, ['sessionIds' => ['sess_kept']]);
        self::assertFalse($this->isStored(Chat::class, $chats[1]), 'The last session that uses a chat takes it along.');
    }

    public function testOnlyTheOwnerDeletesSingleVisitorChats(): void
    {
        $owner = $this->createUser('widget-delete-owner');
        $widget = $this->widgetOf($owner);
        $session = $this->sessionOn($widget, 'sess_a', $this->chatOf($owner), time())->getId();
        $manager = $this->createUser('widget-delete-manager');
        $this->share($widget, $manager, Permission::Manage);

        foreach ([$this->createUser('widget-delete-stranger'), $manager] as $refused) {
            $this->delete('/api/v1/widgets/'.$widget->getWidgetId().'/sessions', $refused, ['sessionIds' => ['sess_a']]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertTrue($this->isStored(WidgetSession::class, $session));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function delete(string $uri, User $as, ?array $body = null): void
    {
        $this->authenticateClient($this->client, $as);
        $this->client->request('DELETE', $uri, [], [], ['CONTENT_TYPE' => 'application/json'], null === $body ? null : (string) json_encode($body));
    }

    /**
     * @return list<string> the widgets the last request queued for deletion
     */
    private function queuedWidgets(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async_index');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent());

        return array_values(array_map(
            static fn (DeleteWidgetConversations $message): string => $message->widgetId,
            array_filter($messages, static fn (object $message): bool => $message instanceof DeleteWidgetConversations),
        ));
    }

    private function share(Widget $widget, User $with, Permission $permission): Share
    {
        return $this->persistEntity((new Share())
            ->setResourceKind(WidgetKind::KEY)
            ->setResourceId((string) $widget->getId())
            ->setSubjectType(Share::SUBJECT_USER)
            ->setSubjectId((int) $with->getId())
            ->setPermission($permission->value)
            ->setGrantedBy((int) $widget->getOwnerId()));
    }
}
