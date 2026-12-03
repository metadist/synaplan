<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Entity\WidgetSummary;
use App\Service\File\UserUploadPathBuilder;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * A second signed-in account cannot read or change another account's
 * widgets, visitor sessions and daily summaries by putting their ids into
 * the path. Each row asks as the stranger first, who is refused and sees
 * none of the owner's text, then as the owner on the same records, who gets
 * the row's status. A row with a session is also asked with the stranger's
 * own widget and the owner's session: nothing of that session comes back
 * and nothing in it changes.
 *
 * A visitor of one widget cannot fetch the file or read the conversation of
 * another widget's visitor by changing the ids of the public embed routes.
 */
final class WidgetOwnerAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    private const SUMMARY_DATE = '20261201';

    /**
     * Route name => method, path, JSON body, the owner's status, whether the
     * owner's answer shows the owner's text.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: int, 4: bool}>
     */
    private const MATRIX = [
        'api_widgets_get' => ['GET', '/api/v1/widgets/{widget}', null, 200, true],
        'api_widgets_update' => ['PUT', '/api/v1/widgets/{widget}', '{}', 200, false],
        'api_widgets_embed' => ['GET', '/api/v1/widgets/{widget}/embed', null, 200, false],
        'api_widgets_stats' => ['GET', '/api/v1/widgets/{widget}/stats', null, 200, false],
        'api_widgets_upload_icon' => ['POST', '/api/v1/widgets/{widget}/upload-icon', null, 400, false],
        'api_widgets_setup_chat' => ['POST', '/api/v1/widgets/{widget}/setup-chat', '{}', 400, false],
        'api_widgets_suggest_memories' => ['POST', '/api/v1/widgets/{widget}/suggest-memories', '{}', 200, false],
        'api_widgets_generate_prompt' => ['POST', '/api/v1/widgets/{widget}/generate-prompt', '{}', 400, false],
        'api_widgets_get_setup_prompt' => ['GET', '/api/v1/widgets/{widget}/setup/prompt', null, 200, false],
        'api_widgets_update_setup_prompt' => ['PUT', '/api/v1/widgets/{widget}/setup/prompt', '{}', 400, false],
        'api_widgets_delete_setup_prompt' => ['DELETE', '/api/v1/widgets/{widget}/setup/prompt', null, 200, false],
        'api_widgets_crawl' => ['POST', '/api/v1/widgets/{widget}/crawl', '{}', 200, false],
        'api_widgets_test_api' => ['POST', '/api/v1/widgets/{widget}/test-api', '{}', 400, false],
        'api_widgets_handoff_test' => ['POST', '/api/v1/widgets/{widget}/handoff/test', '{}', 400, false],
        'api_widget_export_export' => ['GET', '/api/v1/widgets/{widget}/export?format=nope', null, 400, false],
        'api_widget_visitor_key_show' => ['GET', '/api/v1/widgets/{widget}/visitor-key', null, 200, false],
        'api_widget_visitor_key_rotate' => ['POST', '/api/v1/widgets/{widget}/visitor-key/rotate', null, 200, false],
        'api_widget_visitor_key_require_signature' => ['POST', '/api/v1/widgets/{widget}/visitor-key/require-signature', '{"required":false}', 200, false],
        'api_widget_sessions_list' => ['GET', '/api/v1/widgets/{widget}/sessions', null, 200, true],
        'api_widget_sessions_delete_bulk' => ['DELETE', '/api/v1/widgets/{widget}/sessions', '{"sessionIds":[]}', 400, false],
        'api_widget_sessions_get' => ['GET', '/api/v1/widgets/{widget}/sessions/{session}', null, 200, true],
        'api_widget_sessions_rename' => ['PATCH', '/api/v1/widgets/{widget}/sessions/{session}/rename', '{"title":"Renamed"}', 200, false],
        'api_widget_sessions_toggle_favorite' => ['POST', '/api/v1/widgets/{widget}/sessions/{session}/favorite', null, 200, false],
        'api_widget_sessions_update_custom_fields' => ['PUT', '/api/v1/widgets/{widget}/sessions/{session}/custom-fields', '{}', 400, false],
        'api_widget_live_support_takeover' => ['POST', '/api/v1/widgets/{widget}/sessions/{session}/takeover', null, 200, false],
        'api_widget_live_support_handback' => ['POST', '/api/v1/widgets/{widget}/sessions/{session}/handback', null, 200, false],
        'api_widget_live_support_reply' => ['POST', '/api/v1/widgets/{widget}/sessions/{session}/reply', '{"text":"Operator reply"}', 400, false],
        'api_widget_live_support_upload' => ['POST', '/api/v1/widgets/{widget}/sessions/{session}/upload', null, 400, false],
        'api_widget_summaries_list' => ['GET', '/api/v1/widgets/{widget}/summaries', null, 200, true],
        'api_widget_summaries_get' => ['GET', '/api/v1/widgets/{widget}/summaries/{date}', null, 200, true],
        'api_widget_summaries_generate' => ['POST', '/api/v1/widgets/{widget}/summaries/generate', '{"date":1}', 400, false],
        'api_widget_summaries_analyze' => ['POST', '/api/v1/widgets/{widget}/summaries/analyze', '{}', 400, false],
        'api_widget_summaries_get_prompt' => ['GET', '/api/v1/widgets/{widget}/summaries/prompt', null, 200, false],
        'api_widget_summaries_update_prompt' => ['PUT', '/api/v1/widgets/{widget}/summaries/prompt', '{}', 400, false],
        'api_widget_summaries_delete_prompt' => ['DELETE', '/api/v1/widgets/{widget}/summaries/prompt', null, 200, false],
        'api_widgets_delete' => ['DELETE', '/api/v1/widgets/{widget}', null, 200, false],
    ];

    /**
     * Opening a session on a widget creates that session on the widget in the
     * path, so the owner's session id on the stranger's widget makes a new,
     * empty session there and leaves the owner's row alone.
     */
    private const CREATES_ITS_OWN_SESSION = ['api_widget_sessions_init_internal'];

    private KernelBrowser $client;

    /** @var list<string> */
    private array $diskPaths = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        $this->removeAccountRows();
        $this->removeCreatedEntities();
        foreach ($this->diskPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return [
            ...array_keys(self::MATRIX),
            ...self::CREATES_ITS_OWN_SESSION,
            'api_widget_public_file_download',
            'api_widget_public_history',
        ];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rows(): iterable
    {
        foreach (array_keys(self::MATRIX) as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('rows')]
    public function testAStrangerIsRefusedAndTheOwnerIsNot(string $route): void
    {
        [, , , $ownerStatus, $showsText] = self::MATRIX[$route];
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');

        $this->send($route, $owner['ids'], $stranger['user']);
        $this->assertRefused($owner['marker']);

        $this->send($route, $owner['ids'], $owner['user']);
        $this->assertAnswered($ownerStatus, $showsText ? $owner['marker'] : null);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rowsWithASession(): iterable
    {
        foreach (self::MATRIX as $route => [, $path]) {
            if (str_contains($path, '{session}')) {
                yield $route => [$route];
            }
        }
    }

    #[DataProvider('rowsWithASession')]
    public function testTheStrangersOwnWidgetDoesNotReachTheOwnersSession(string $route): void
    {
        [, , , $ownerStatus] = self::MATRIX[$route];
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');

        $before = $this->stateOf($owner);

        $this->send($route, ['{widget}' => $stranger['ids']['{widget}']] + $owner['ids'], $stranger['user']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [400, 403, 404], 'The owner\'s session was reached through another widget.');
        self::assertStringNotContainsString($owner['marker'], $this->client->getInternalResponse()->getContent(), 'The answer shows the owner\'s session.');
        self::assertSame($before, $this->stateOf($owner), 'The owner\'s session changed through another widget.');

        $this->send($route, $stranger['ids'], $stranger['user']);
        $this->assertAnswered($ownerStatus, null);
    }

    public function testOpeningTheOwnersSessionOnAnotherWidgetLeavesItAlone(): void
    {
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');
        $uri = '/api/v1/widgets/%s/sessions/%s/init-internal';

        $this->authenticateClient($this->client, $stranger['user']);
        $this->client->request('POST', \sprintf($uri, $owner['ids']['{widget}'], $owner['ids']['{session}']));
        $this->assertRefused($owner['marker']);

        $this->client->request('POST', \sprintf($uri, $stranger['ids']['{widget}'], $owner['ids']['{session}']));
        self::assertSame('api_widget_sessions_init_internal', $this->client->getRequest()->attributes->get('_route'));
        $this->assertAnswered(200, null);
        self::assertSame(WidgetSession::MODE_AI, $this->modeOf($owner['sessionPk']), 'The owner\'s session changed through another widget.');

        $this->authenticateClient($this->client, $owner['user']);
        $this->client->request('POST', \sprintf($uri, $owner['ids']['{widget}'], $owner['ids']['{session}']));
        $this->assertAnswered(200, null);
        self::assertSame(WidgetSession::MODE_INTERNAL, $this->modeOf($owner['sessionPk']));
    }

    public function testDeletingThroughAnotherWidgetLeavesTheOwnersSessions(): void
    {
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');
        $this->authenticateClient($this->client, $stranger['user']);

        $this->client->request(
            'DELETE',
            '/api/v1/widgets/'.$stranger['ids']['{widget}'].'/sessions',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['sessionIds' => [$owner['ids']['{session}']]]),
        );

        $this->assertAnswered(200, null);
        self::assertSame(WidgetSession::MODE_AI, $this->modeOf($owner['sessionPk']), 'The owner\'s session was deleted through another widget.');
    }

    public function testAVisitorCannotFetchAFileFromAnotherWidgetsConversation(): void
    {
        $owner = $this->account('owner');
        $other = $this->account('other');
        $uri = '/api/v1/widget/%s/files/%s/download?sessionId=%s';

        $this->client->request('GET', \sprintf($uri, $owner['ids']['{widget}'], $other['ids']['{file}'], $owner['ids']['{session}']));
        self::assertSame('api_widget_public_file_download', $this->client->getRequest()->attributes->get('_route'));
        $this->assertRefused($other['marker']);

        $this->client->request('GET', \sprintf($uri, $owner['ids']['{widget}'], $owner['ids']['{file}'], $owner['ids']['{session}']));
        $this->assertAnswered(200, $owner['marker']);
    }

    public function testAVisitorCannotFetchAFileFromTheSameOwnersOtherWidget(): void
    {
        $public = $this->account('public');
        $internal = $this->account('internal', $public['user']);
        $uri = '/api/v1/widget/%s/files/%s/download?sessionId=%s';

        $this->client->request('GET', \sprintf($uri, $public['ids']['{widget}'], $internal['ids']['{file}'], $public['ids']['{session}']));
        $this->assertRefused($internal['marker']);

        $this->client->request('GET', \sprintf($uri, $internal['ids']['{widget}'], $internal['ids']['{file}'], $internal['ids']['{session}']));
        $this->assertAnswered(200, $internal['marker']);
    }

    public function testAVisitorCannotReadAnotherWidgetsConversation(): void
    {
        $owner = $this->account('owner');
        $other = $this->account('other');
        $uri = '/api/v1/widget/%s/history?sessionId=%s';

        $this->client->request('GET', \sprintf($uri, $owner['ids']['{widget}'], $other['ids']['{session}']));
        self::assertSame('api_widget_public_history', $this->client->getRequest()->attributes->get('_route'));
        self::assertStringNotContainsString($other['marker'], $this->client->getInternalResponse()->getContent(), 'Another widget\'s conversation came back.');

        $this->client->request('GET', \sprintf($uri, $owner['ids']['{widget}'], $owner['ids']['{session}']));
        $this->assertAnswered(200, $owner['marker']);
    }

    /**
     * @param array<string, string> $ids
     */
    private function send(string $route, array $ids, User $as): void
    {
        [$method, $path, $body] = self::MATRIX[$route];
        $this->authenticateClient($this->client, $as);
        $uri = strtr($path, $ids);
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : strtr($body, $ids));

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$uri.' reached another route than its row.');
    }

    private function assertRefused(string $ownersText): void
    {
        $status = $this->client->getResponse()->getStatusCode();
        $body = $this->client->getInternalResponse()->getContent();

        self::assertContains($status, [403, 404], 'The stranger was not refused: '.$status.' '.$body);
        self::assertStringNotContainsString($ownersText, $body, 'The refusal shows the owner\'s text.');
    }

    private function assertAnswered(int $status, ?string $text): void
    {
        $body = $this->client->getInternalResponse()->getContent();

        self::assertSame($status, $this->client->getResponse()->getStatusCode(), 'The owner\'s own call failed, so the fixture proves nothing: '.$body);
        if (null !== $text) {
            self::assertStringContainsString($text, $body, 'The owner\'s answer does not show the owner\'s record.');
        }
    }

    private function modeOf(int $sessionPk): ?string
    {
        $this->em->clear();

        return $this->em->find(WidgetSession::class, $sessionPk)?->getMode();
    }

    /**
     * @param array{sessionPk: int} $account
     *
     * @return array{mode: string, title: string|null, favorite: bool, messages: int}|null
     */
    private function stateOf(array $account): ?array
    {
        $this->em->clear();
        $session = $this->em->find(WidgetSession::class, $account['sessionPk']);
        if (null === $session) {
            return null;
        }

        return [
            'mode' => $session->getMode(),
            'title' => $session->getTitle(),
            'favorite' => $session->isFavorite(),
            'messages' => $this->em->getRepository(Message::class)->count(['chatId' => $session->getChatId()]),
        ];
    }

    /**
     * A widget with one visitor session whose conversation holds a question
     * with a stored file, and a daily summary, all showing one text no other
     * account has.
     *
     * @return array{user: User, marker: string, sessionPk: int, ids: array<string, string>}
     */
    private function account(string $name, ?User $user = null): array
    {
        $user ??= $this->createUser('widget-access-'.$name)->setUserLevel('PRO');
        $marker = 'probe-'.$name.'-'.bin2hex(random_bytes(6));

        $widget = new Widget();
        $widget->setOwnerId((int) $user->getId());
        $widget->setOwner($user);
        $widget->setName('Widget '.$marker);
        $widget->setTaskPromptTopic('general');
        $this->persistEntity($widget);

        $chat = $this->persistEntity((new Chat())->setUserId((int) $user->getId())->setSource('widget')->setTitle('Chat '.$marker));
        $file = $this->storedFile($user, $marker);
        $this->persistEntity((new Message())
            ->setUserId((int) $user->getId())
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('WIDGET')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WDGT')
            ->setFile(1)
            ->setFilePath($file->getFilePath())
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText('Question '.$marker)
            ->setDirection('IN')
            ->setStatus('complete')
            ->addFile($file));

        $session = new WidgetSession();
        $session->setWidgetId($widget->getWidgetId());
        $session->setSessionId('sess_'.bin2hex(random_bytes(8)));
        $session->setMode(WidgetSession::MODE_AI);
        $session->setTitle('Visitor '.$marker);
        $session->setChatId($chat->getId());
        $this->persistEntity($session);

        $this->persistEntity((new WidgetSummary())
            ->setWidgetId($widget->getWidgetId())
            ->setDate((int) self::SUMMARY_DATE)
            ->setSummaryText('Summary '.$marker));

        return ['user' => $user, 'marker' => $marker, 'sessionPk' => (int) $session->getId(), 'ids' => [
            '{widget}' => $widget->getWidgetId(),
            '{session}' => $session->getSessionId(),
            '{date}' => self::SUMMARY_DATE,
            '{file}' => (string) $file->getId(),
        ]];
    }

    private function storedFile(User $user, string $marker): File
    {
        $uploadDir = static::getContainer()->getParameter('app.upload_dir');
        self::assertIsString($uploadDir);
        $relative = static::getContainer()->get(UserUploadPathBuilder::class)->buildUserBaseRelativePath((int) $user->getId())
            .'/'.date('Y').'/'.date('m').'/'.$marker.'.txt';
        $absolute = $uploadDir.'/'.$relative;
        if (!is_dir(\dirname($absolute))) {
            mkdir(\dirname($absolute), 0o775, true);
        }
        file_put_contents($absolute, 'Stored text '.$marker);
        $this->diskPaths[] = $absolute;

        return $this->persistEntity((new File())
            ->setUserId((int) $user->getId())
            ->setFilePath($relative)
            ->setFileType('txt')
            ->setFileName($marker.'.txt')
            ->setFileSize((int) filesize($absolute))
            ->setFileMime('text/plain')
            ->setFileText('Stored text '.$marker)
            ->setStatus('extracted')
            ->setCreatedAt(time()));
    }

    /**
     * Rows the routes write that the fixture did not create: sessions opened
     * on a widget, messages of the conversations, and anything keyed by the
     * widget id once the widget itself is gone.
     */
    private function removeAccountRows(): void
    {
        $this->em->clear();
        $connection = $this->em->getConnection();
        foreach ($this->createdEntities as $entity) {
            if ($entity instanceof Widget) {
                $connection->executeStatement('DELETE FROM BWIDGET_SESSIONS WHERE BWIDGETID = ?', [$entity->getWidgetId()]);
                $connection->executeStatement('DELETE FROM BWIDGET_SUMMARIES WHERE BWIDGETID = ?', [$entity->getWidgetId()]);
            }
            if ($entity instanceof User && null !== $entity->getId()) {
                foreach ($this->em->getRepository(Chat::class)->findBy(['userId' => $entity->getId()]) as $chat) {
                    foreach ($this->em->getRepository(Message::class)->findBy(['chat' => $chat]) as $message) {
                        $this->em->remove($message);
                    }
                    $this->em->remove($chat);
                }
            }
        }
        $this->em->flush();
    }
}
