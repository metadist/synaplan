<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\File;
use App\Entity\User;
use App\Service\File\UserUploadPathBuilder;
use App\Service\PlatformLink\NotificationToken;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Copy to cloud from the Files list (POST /api/v1/files/{id}/send with
 * `destination: platform`), as the cloud's app plays its part: Synaplan
 * tells the cloud, the cloud claims the copy with the person's token,
 * downloads it once and reports where it wrote it, and the Files list
 * shows the copy as sent.
 */
final class CopyToCloudTest extends WebTestCase
{
    use ConnectedCloudTrait;

    private const REMOTE_PATH = '/Synaplan/Documents/quarterly.txt';
    private const OPEN_URL = 'https://cloud.example/f/4711';

    /** @var list<string> */
    private array $diskPaths = [];

    protected function setUp(): void
    {
        $this->bootConnectedClouds();
    }

    protected function tearDown(): void
    {
        foreach ($this->diskPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->forgetFailedAuthentications();
        parent::tearDown();
    }

    public function testACopyReachesTheCloudOnceAndTheFilesListShowsItAsSent(): void
    {
        $user = $this->person();
        $cloud = $this->cloud();
        $tokens = $this->link($cloud, $user, 'ada');
        $otherCloud = $this->cloud();
        $otherTokens = $this->link($otherCloud, $user, 'ada');
        $bytes = 'Quarterly numbers '.bin2hex(random_bytes(8));
        $file = $this->storedFile($user, $bytes);

        $this->authenticateClient($this->client, $user);
        $this->client->request('POST', '/api/v1/files/'.$file->getId().'/send', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'destination' => 'platform',
            'identity_id' => $this->linkId($cloud, 'ada'),
        ]));
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED, (string) $this->client->getResponse()->getContent());
        $deliveryId = (string) ($this->json()['context']['delivery_id'] ?? '');
        $this->client->getCookieJar()->clear();

        self::assertCount(1, $this->sent, 'the cloud is told once');
        self::assertSame(self::DELIVERY_URL, $this->sent[0]['url']);
        $claims = NotificationToken::verifiedClaims($this->sent[0]['body'], $this->publishedNotificationKeys());
        self::assertSame(['delivery', $deliveryId, 'ada', $cloud], [$claims['type'] ?? null, $claims['id'] ?? null, $claims['sub'] ?? null, $claims['aud'] ?? null]);

        $this->cloudCalls('POST', $deliveryId, 'claim', (string) $otherTokens['access_token']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another cloud of the same person cannot take the copy');

        $this->cloudCalls('POST', $deliveryId, 'claim', (string) $tokens['access_token']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $claim = $this->json();
        self::assertSame(['ada', $file->getFileName(), \strlen($bytes)], [$claim['external_id'], $claim['name'], $claim['size']]);

        $this->client->request('GET', (string) $claim['download_path'], server: $this->bearer((string) $tokens['access_token']));
        self::assertResponseIsSuccessful();
        self::assertSame($bytes, $this->client->getInternalResponse()->getContent(), 'the cloud gets the stored bytes');
        $this->client->request('GET', (string) $claim['download_path'], server: $this->bearer((string) $tokens['access_token']));
        self::assertResponseStatusCodeSame(Response::HTTP_GONE, 'the copy is downloaded once');

        $this->cloudCalls('POST', $deliveryId, 'result', (string) $tokens['access_token'], [
            'status' => 'delivered',
            'remote_path' => self::REMOTE_PATH,
            'open_url' => self::OPEN_URL,
        ]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(['state' => 'delivered'], $this->json());

        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', '/api/v1/files/copies', ['ids' => (string) $file->getId()]);
        self::assertResponseIsSuccessful();
        $copies = $this->json()['copies'];
        self::assertCount(1, $copies);
        self::assertSame(
            ['state' => 'delivered', 'remote_path' => self::REMOTE_PATH, 'open_url' => self::OPEN_URL, 'client' => 'nextcloud', 'host' => $this->hosts[$cloud]],
            array_intersect_key($copies[0], array_flip(['state', 'remote_path', 'open_url', 'client', 'host'])),
            'the Files list shows the copy as sent to that cloud',
        );
    }

    /**
     * @param array<string, string> $body
     */
    private function cloudCalls(string $method, string $deliveryId, string $action, string $accessToken, array $body = []): void
    {
        $this->client->request(
            $method,
            '/api/v1/platform-links/deliveries/'.$deliveryId.'/'.$action,
            server: $this->bearer($accessToken) + ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode((object) $body),
        );
    }

    /**
     * @return array<string, string>
     */
    private function bearer(string $accessToken): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$accessToken];
    }

    private function storedFile(User $user, string $bytes): File
    {
        $uploadDir = static::getContainer()->getParameter('app.upload_dir');
        self::assertIsString($uploadDir);
        $relative = static::getContainer()->get(UserUploadPathBuilder::class)->buildUserBaseRelativePath((int) $user->getId())
            .'/'.date('Y').'/'.date('m').'/quarterly_'.bin2hex(random_bytes(4)).'.txt';
        $absolute = $uploadDir.'/'.$relative;
        if (!is_dir(\dirname($absolute))) {
            mkdir(\dirname($absolute), 0o775, true);
        }
        file_put_contents($absolute, $bytes);
        $this->diskPaths[] = $absolute;

        $file = (new File())
            ->setUserId((int) $user->getId())
            ->setFilePath($relative)
            ->setFileType('txt')
            ->setFileName(basename($relative))
            ->setFileSize(\strlen($bytes))
            ->setFileMime('text/plain')
            ->setStatus('uploaded')
            ->setCreatedAt(time());
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }
}
