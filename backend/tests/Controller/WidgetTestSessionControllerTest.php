<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Share;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\WidgetKind;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\CreatesWidgetTests;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\RouteCollection;

/**
 * The test tab says that messages and uploaded files are deleted when the
 * test is closed. Closing calls DELETE .../test-sessions/{sessionId}.
 */
final class WidgetTestSessionControllerTest extends WebTestCase implements RouteAccessProbe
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

    public static function probedRoutes(RouteCollection $routes): array
    {
        return ['api_widget_test_sessions_end'];
    }

    public function testClosingATestDeletesItsChatMessagesAndFiles(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $widget = $this->widgetOf($owner);
        $chat = $this->chatOf($owner);
        $chatId = (int) $chat->getId();
        $session = $this->sessionOn($widget, 'test_sess_1', $chat, time());
        [$file, $bytes] = $this->uploadIn($session);
        $fileId = (int) $file->getId();

        self::assertSame(['success' => true, 'deleted' => true], $this->end($widget, 'sess_1', $owner));

        self::assertFalse($this->isStored(Chat::class, $chatId));
        self::assertSame(0, $this->em->getRepository(Message::class)->count(['chatId' => $chatId]));
        self::assertFalse($this->isStored(File::class, $fileId));
        self::assertFileDoesNotExist($bytes);
        $emptied = $this->em->find(WidgetSession::class, $session->getId());
        self::assertSame([null, 0, null, null], [$emptied?->getChatId(), $emptied?->getMessageCount(), $emptied?->getLastMessagePreview(), $emptied?->getTitle()]);

        self::assertSame(['success' => true, 'deleted' => true], $this->end($widget, 'sess_1', $owner), 'Closing twice is no error.');
        self::assertSame(['success' => true, 'deleted' => false], $this->end($widget, 'sess_unknown', $owner));
    }

    public function testAVisitorsSessionWithTheSameIdStays(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $widget = $this->widgetOf($owner);
        $chat = $this->chatOf($owner);
        $session = $this->sessionOn($widget, 'sess_1', $chat, time());
        [$file, $bytes] = $this->uploadIn($session);

        self::assertSame(['success' => true, 'deleted' => false], $this->end($widget, 'sess_1', $owner));

        self::assertTrue($this->isStored(Chat::class, $chat->getId()));
        self::assertTrue($this->isStored(File::class, $file->getId()));
        self::assertFileExists($bytes);
        unlink($bytes);
    }

    /**
     * Earlier releases took the chat id of a session from the browser.
     */
    public function testAnOldTestDoesNotTakeAChatThatIsNotItsOwn(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $widget = $this->widgetOf($owner);
        $private = $this->chatOf($owner, 'web');
        $visitors = $this->chatOf($owner);
        $this->sessionOn($widget, 'sess_visitor', $visitors, time());
        $this->sessionOn($widget, 'test_sess_1', $private, time());
        $this->sessionOn($widget, 'test_sess_2', $visitors, time());

        // A widget chat of another account that no session uses.
        $foreign = $this->chatOf($this->createUser('widget-test-stranger'));
        $this->sessionOn($widget, 'test_sess_3', $foreign, time());

        $this->end($widget, 'sess_1', $owner);
        $this->end($widget, 'sess_2', $owner);
        $this->end($widget, 'sess_3', $owner);

        self::assertTrue($this->isStored(Chat::class, $private->getId()));
        self::assertTrue($this->isStored(Chat::class, $visitors->getId()));
        self::assertTrue($this->isStored(Chat::class, $foreign->getId()));
    }

    public function testOnlyThePeopleWhoMayTestTheWidgetCloseATest(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $colleague = $this->createUser('widget-test-colleague');
        $stranger = $this->createUser('widget-test-stranger');
        $widget = $this->widgetOf($owner);
        $strangersOwn = $this->widgetOf($stranger);
        $chat = $this->chatOf($owner);
        $chatId = (int) $chat->getId();
        $this->sessionOn($widget, 'test_sess_1', $chat, time());
        $this->shareForReading($widget, $colleague);
        $uri = '/api/v1/widgets/'.$widget->getWidgetId().'/test-sessions/sess_1';

        $this->client->request('DELETE', $uri);
        self::assertResponseStatusCodeSame(401);
        $this->authenticateClient($this->client, $stranger);
        $this->client->request('DELETE', $uri);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isStored(Chat::class, $chatId));

        self::assertSame(['success' => true, 'deleted' => false], $this->end($strangersOwn, 'sess_1', $stranger));
        self::assertTrue($this->isStored(Chat::class, $chatId), 'The test was reached through another widget.');

        self::assertSame(['success' => true, 'deleted' => true], $this->end($widget, 'sess_1', $colleague));
        self::assertFalse($this->isStored(Chat::class, $chatId));
    }

    public function testTheUsageLogDoesNotKeepTheNameOfATestUpload(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $widget = $this->widgetOf($owner);
        $widget->setConfig(['allowFileUpload' => true, 'allowedDomains' => ['localhost']]);
        $this->em->flush();
        $path = (string) tempnam(sys_get_temp_dir(), 'widget-test');
        file_put_contents($path, 'Order 4711');

        $this->authenticateClient($this->client, $owner);
        $this->client->request(
            'POST',
            '/api/v1/widget/'.$widget->getWidgetId().'/upload',
            [],
            ['file' => new UploadedFile($path, 'order-4711.txt', 'text/plain', null, true)],
            ['HTTP_X_WIDGET_SESSION' => 'sess_1', 'HTTP_X_WIDGET_TEST_MODE' => 'true', 'HTTP_ORIGIN' => 'http://localhost'],
        );
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $logged = $this->em->getConnection()->fetchFirstColumn(
            "SELECT BMETADATA FROM BUSELOG WHERE BUSERID = :owner AND BACTION = 'FILE_ANALYSIS'",
            ['owner' => $owner->getId()],
        );
        self::assertCount(1, $logged, 'The use still counts.');
        self::assertStringNotContainsString('order-4711', (string) $logged[0]);

        $this->end($widget, 'sess_1', $owner);
        $session = $this->em->getRepository(WidgetSession::class)->findOneBy(['widgetId' => $widget->getWidgetId()]);
        self::assertSame(0, $this->em->getRepository(File::class)->count(['userSessionId' => $session?->getId()]));
    }

    /**
     * The test shows the widget as a visitor sees it, the download of an
     * uploaded file included. The browser does not know the id the test is
     * stored under, and the dashboard is not on the widget's list of sites.
     */
    public function testAnUploadOfATestIsDownloadedByThoseWhoMayTestOnly(): void
    {
        $owner = $this->createUser('widget-test-owner');
        $stranger = $this->createUser('widget-test-stranger');
        $widget = $this->widgetOf($owner);
        $widget->setConfig(['allowFileUpload' => true, 'allowedDomains' => ['shop.example.com']]);
        $chat = $this->chatOf($owner);
        $session = $this->sessionOn($widget, 'test_sess_1', $chat, time());
        [$file] = $this->uploadIn($session);
        $this->em->getRepository(Message::class)->findOneBy(['chatId' => $chat->getId()])?->addFile($file);
        $this->em->flush();
        $uri = '/api/v1/widget/'.$widget->getWidgetId().'/files/'.$file->getId().'/download?sessionId=sess_1';
        $asTest = ['HTTP_X_WIDGET_TEST_MODE' => 'true'];

        $this->client->request('GET', $uri, [], [], $asTest);
        self::assertResponseStatusCodeSame(401);

        $this->authenticateClient($this->client, $stranger);
        $this->client->request('GET', $uri, [], [], $asTest);
        self::assertResponseStatusCodeSame(403);

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', $uri, [], [], ['HTTP_ORIGIN' => 'https://shop.example.com']);
        self::assertResponseStatusCodeSame(404, 'A visitor does not reach a test under the id the browser knows.');
        $stored = str_replace('sess_1', 'Test_sess_1', $uri);
        $this->client->request('GET', $stored, [], [], ['HTTP_ORIGIN' => 'https://shop.example.com']);
        self::assertResponseStatusCodeSame(404, 'Nor under the id it is stored as, which the database compares without case.');
        $history = '/api/v1/widget/'.$widget->getWidgetId().'/history?sessionId=test_sess_1';
        $this->client->request('GET', $history, [], [], ['HTTP_ORIGIN' => 'https://shop.example.com']);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['chatId']);
        $this->client->request('GET', str_replace('test_sess_1', 'sess_1', $history), [], [], $asTest);
        self::assertSame($chat->getId(), json_decode((string) $this->client->getResponse()->getContent(), true)['chatId']);

        $this->client->request('GET', $uri, [], [], $asTest);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('order.txt', (string) $this->client->getResponse()->headers->get('content-disposition'));

        $this->end($widget, 'sess_1', $owner);
    }

    public function testAnUploadInTestModeWithoutASignInIsRefusedAndNotKept(): void
    {
        $widget = $this->widgetOf($this->createUser('widget-test-owner'));
        $path = (string) tempnam(sys_get_temp_dir(), 'widget-test');
        file_put_contents($path, 'Order 4711');

        $this->client->request(
            'POST',
            '/api/v1/widget/'.$widget->getWidgetId().'/upload',
            [],
            ['file' => new UploadedFile($path, 'order.txt', 'text/plain', null, true)],
            ['HTTP_X_WIDGET_SESSION' => 'sess_1', 'HTTP_X_WIDGET_TEST_MODE' => 'true'],
        );

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->em->getRepository(WidgetSession::class)->count(['widgetId' => $widget->getWidgetId()]));
    }

    /**
     * @return array<string, mixed>
     */
    private function end(Widget $widget, string $sessionId, User $as): array
    {
        $this->authenticateClient($this->client, $as);
        $this->client->request('DELETE', '/api/v1/widgets/'.$widget->getWidgetId().'/test-sessions/'.$sessionId);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function shareForReading(Widget $widget, User $with): void
    {
        $this->persistEntity((new Share())
            ->setResourceKind(WidgetKind::KEY)
            ->setResourceId((string) $widget->getId())
            ->setSubjectType(Share::SUBJECT_USER)
            ->setSubjectId((int) $with->getId())
            ->setPermission(Permission::Read->value)
            ->setGrantedBy((int) $widget->getOwnerId()));
    }
}
