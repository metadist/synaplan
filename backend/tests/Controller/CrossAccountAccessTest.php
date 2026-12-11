<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\MediaAccessTokenService;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * A second signed-in account cannot read or change another account's chats,
 * messages and files by putting their ids into the path. Each row asks as
 * the stranger first, who is refused and sees none of the owner's text, then
 * as the owner on the same records, who gets the row's status. The owner's
 * answer proves the records were valid, so the refusal came from the
 * ownership check and not from a broken fixture.
 *
 * A row with a second id is also asked with the stranger's own first record
 * and the owner's second id: an id smuggled past a check that only looks at
 * the outer record.
 */
final class CrossAccountAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    /**
     * Route name => method, path, JSON body, the owner's status, whether the
     * owner's answer shows the owner's text.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: int, 4: bool}>
     */
    private const MATRIX = [
        'api_chats_get' => ['GET', '/api/v1/chats/{chat}', null, 200, true],
        'api_chats_files' => ['GET', '/api/v1/chats/{chat}/files', null, 200, true],
        'api_chats_messages' => ['GET', '/api/v1/chats/{chat}/messages', null, 200, true],
        'api_chats_export' => ['GET', '/api/v1/chats/{chat}/export?format=md', null, 200, true],
        'api_chats_update' => ['PATCH', '/api/v1/chats/{chat}', '{"title":"Renamed"}', 200, false],
        'api_chats_archive' => ['POST', '/api/v1/chats/{chat}/archive', null, 200, false],
        'api_chats_unarchive' => ['POST', '/api/v1/chats/{chat}/unarchive', null, 200, false],
        'api_chats_tags' => ['PUT', '/api/v1/chats/{chat}/tags', '{"tags":["probe"]}', 200, false],
        'api_chats_share' => ['POST', '/api/v1/chats/{chat}/share', '{"enable":false}', 200, false],
        'api_chats_continue' => ['POST', '/api/v1/chats/{chat}/continue', null, 201, false],
        'api_chats_file_detach' => ['POST', '/api/v1/chats/{chat}/files/{file}/detach', null, 200, false],
        'api_chats_delete' => ['DELETE', '/api/v1/chats/{chat}', null, 200, false],
        'api_messages_get' => ['GET', '/api/v1/messages/{reply}', null, 200, true],
        'api_messages_status' => ['GET', '/api/v1/messages/{reply}/status', null, 200, false],
        'api_messages_extracted_memories' => ['GET', '/api/v1/messages/{reply}/memories', null, 200, false],
        'api_message_export_download' => ['GET', '/api/v1/messages/{reply}/export?format=md', null, 200, true],
        'api_messages_turn_link' => ['POST', '/api/v1/messages/{reply}/turn-link', '{"kind":"again","previousId":{earlier}}', 200, false],
        'api_files_download' => ['GET', '/api/v1/files/{file}/download', null, 200, true],
        'api_files_content' => ['GET', '/api/v1/files/{file}/content', null, 200, true],
        'api_files_revisions' => ['GET', '/api/v1/files/{file}/revisions', null, 200, false],
        'api_files_accept' => ['POST', '/api/v1/files/{file}/accept', '{}', 200, false],
        'api_files_get_group_key' => ['GET', '/api/v1/files/{file}/group-key', null, 200, false],
        'api_files_public_link_show' => ['GET', '/api/v1/files/{file}/public-link', null, 200, false],
        'api_files_public_link_open' => ['POST', '/api/v1/files/{file}/public-link', '{"expiry_days":1}', 200, false],
        'api_files_public_link_close' => ['DELETE', '/api/v1/files/{file}/public-link', null, 200, false],
        'api_files_migrate_vectors' => ['POST', '/api/v1/files/{file}/migrate', null, 200, false],
        'api_files_update_group_key' => ['PUT', '/api/v1/files/{file}/group-key', '{"groupKey":"probe-group"}', 200, false],
        'api_files_clear_group_key' => ['DELETE', '/api/v1/files/{file}/group-key', null, 200, false],
        'api_files_mark_stale' => ['POST', '/api/v1/files/{file}/mark-stale', null, 200, false],
        'api_files_delete' => ['DELETE', '/api/v1/files/{file}', null, 200, false],
        'api_files_share' => ['POST', '/api/v1/files/{question}/share', '{}', 200, false],
        'api_files_share_info' => ['GET', '/api/v1/files/{question}/share', null, 200, false],
        'api_files_unshare' => ['DELETE', '/api/v1/files/{question}/share', null, 200, false],
        'serve_file' => ['GET', '/up/{path}', null, 200, true],
        'serve_static_upload' => ['GET', '/api/v1/files/uploads/{path}', null, 200, true],
    ];

    /**
     * The /up firewall reads no session; the app signs those reads with a
     * media token in the query string.
     */
    private const MEDIA_TOKEN_ROUTES = ['serve_file'];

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
        $this->removeAccountChats();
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
        return array_keys(self::MATRIX);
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
    public static function rowsWithASecondId(): iterable
    {
        foreach (self::MATRIX as $route => [, $path, $body]) {
            if (\count(self::placeholders($path.$body)) > 1) {
                yield $route => [$route];
            }
        }
    }

    #[DataProvider('rowsWithASecondId')]
    public function testTheStrangersOwnRecordDoesNotCarryTheOwnersSecondId(string $route): void
    {
        [, $path, , $ownerStatus] = self::MATRIX[$route];
        $owner = $this->account('owner');
        $stranger = $this->account('stranger');
        $outer = self::placeholders($path)[0];

        $this->send($route, [$outer => $stranger['ids'][$outer]] + $owner['ids'], $stranger['user']);
        $this->assertRefused($owner['marker']);

        $this->send($route, $stranger['ids'], $stranger['user']);
        $this->assertAnswered($ownerStatus, null);
    }

    /**
     * @param array<string, string> $ids
     */
    private function send(string $route, array $ids, User $as): void
    {
        [$method, $path, $body] = self::MATRIX[$route];
        $this->authenticateClient($this->client, $as);
        $uri = strtr($path, $ids);
        if (\in_array($route, self::MEDIA_TOKEN_ROUTES, true)) {
            $uri .= '?'.MediaAccessTokenService::QUERY_PARAM.'='.static::getContainer()->get(MediaAccessTokenService::class)->generate($as);
        }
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

    /**
     * @return list<string>
     */
    private static function placeholders(string $template): array
    {
        preg_match_all('/\{[a-z]+\}/', $template, $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * A chat with a question that carries a stored file and two answers, all
     * showing one text no other account has.
     *
     * @return array{user: User, marker: string, ids: array<string, string>}
     */
    private function account(string $name): array
    {
        $user = $this->createUser('cross-account-'.$name);
        $marker = 'probe-'.$name.'-'.bin2hex(random_bytes(6));
        $file = $this->storedFile($user, $marker);
        $chat = $this->persistEntity((new Chat())->setUserId((int) $user->getId())->setSource('web')->setTitle('Chat '.$marker));
        $question = $this->message($user, $chat, 'IN', 'Question '.$marker, time() - 10)
            ->setFile(1)
            ->setFilePath($file->getFilePath())
            ->addFile($file);
        $earlier = $this->message($user, $chat, 'OUT', 'First answer '.$marker, time() - 5);
        $reply = $this->message($user, $chat, 'OUT', 'Second answer '.$marker, time());
        $this->em->flush();

        return ['user' => $user, 'marker' => $marker, 'ids' => [
            '{chat}' => (string) $chat->getId(),
            '{question}' => (string) $question->getId(),
            '{earlier}' => (string) $earlier->getId(),
            '{reply}' => (string) $reply->getId(),
            '{file}' => (string) $file->getId(),
            '{path}' => $file->getFilePath(),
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

    private function message(User $user, Chat $chat, string $direction, string $text, int $at): Message
    {
        return $this->persistEntity((new Message())
            ->setUserId((int) $user->getId())
            ->setChat($chat)
            ->setTrackingId($at)
            ->setProviderIndex('WEB')
            ->setUnixTimestamp($at)
            ->setDateTime(date('YmdHis', $at))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText($text)
            ->setDirection($direction)
            ->setStatus('complete'));
    }

    /**
     * Continuing a chat writes a copy the fixture did not create.
     */
    private function removeAccountChats(): void
    {
        $this->em->clear();
        foreach ($this->createdEntities as $entity) {
            if (!$entity instanceof User || null === $entity->getId()) {
                continue;
            }
            foreach ($this->em->getRepository(Chat::class)->findBy(['userId' => $entity->getId()]) as $chat) {
                foreach ($this->em->getRepository(Message::class)->findBy(['chat' => $chat]) as $message) {
                    $this->em->remove($message);
                }
                $this->em->remove($chat);
            }
        }
        $this->em->flush();
    }
}
