<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\File;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Service\Connection\ConnectionService;
use App\Service\Connection\PlannerChannel;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\Dav\WebDavClient;
use App\Service\File\FileStorageService;
use App\Service\Security\SsrfGuard;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A Saved Task step reads a connected WebDAV folder and hands the files it
 * read to the next step. Only the WebDAV server is a stand-in: the
 * connection, its stored password, the address check, the file store and
 * the task run are the real ones.
 */
final class FolderReadStepTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const BASE_URL = 'https://files.example.org/dav';
    private const CONTRACT = 'The contract with Acme runs until March 2027.';

    /** @var list<string> */
    private array $stored = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        foreach ($this->stored as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testAStepReadsTheMatchingFilesOfAFolderAndHandsThemToTheNextStep(): void
    {
        $owner = $this->taskOwner('folder-read');
        $requests = $this->folderServer();
        $task = $this->taskWithSteps($owner, 'Check the new contracts', [
            ['id' => 'n1', 'capability' => 'folder_fetch', 'depends_on' => [], 'inputs' => [], 'params' => [
                'channel' => $this->connectFolder($owner), 'folder' => 'Contracts', 'pattern' => '*.txt', 'mode' => 'fetch',
            ]],
            ['id' => 'n2', 'capability' => 'extract_text', 'depends_on' => ['n1'], 'inputs' => ['files' => '$n1.files'], 'params' => []],
        ], 'n2');

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        $file = $this->em->getRepository(File::class)->findOneBy(['userId' => $owner->getId(), 'fileName' => 'acme.txt']);
        self::assertInstanceOf(File::class, $file, 'The file the folder step read was not stored for the owner.');
        $this->stored[] = static::getContainer()->get(FileStorageService::class)->getAbsolutePath($file->getFilePath());
        $downloads = array_values(array_filter($requests->getArrayCopy(), static fn (string $request): bool => str_starts_with($request, 'GET ')));
        self::assertSame(['GET '.self::BASE_URL.'/Contracts/acme.txt'], $downloads, 'The step must download only the file that matches *.txt.');
        self::assertStringContainsString(self::CONTRACT, $this->replyOf($task), 'The next step did not read the file the folder step handed on.');
    }

    /**
     * The folder holds a text file and a photo. Every request is recorded.
     *
     * @return \ArrayObject<int, string>
     */
    private function folderServer(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $requests */
        $requests = new \ArrayObject();
        $listing = <<<'XML'
            <?xml version="1.0"?>
            <d:multistatus xmlns:d="DAV:">
              <d:response><d:href>/dav/Contracts</d:href><d:propstat><d:prop>
                <d:displayname>Contracts</d:displayname><d:resourcetype><d:collection/></d:resourcetype>
              </d:prop></d:propstat></d:response>
              <d:response><d:href>/dav/Contracts/acme.txt</d:href><d:propstat><d:prop>
                <d:displayname>acme.txt</d:displayname><d:getcontentlength>45</d:getcontentlength><d:resourcetype/>
              </d:prop></d:propstat></d:response>
              <d:response><d:href>/dav/Contracts/signature.jpg</d:href><d:propstat><d:prop>
                <d:displayname>signature.jpg</d:displayname><d:getcontentlength>4</d:getcontentlength><d:resourcetype/>
              </d:prop></d:propstat></d:response>
            </d:multistatus>
            XML;
        $server = new MockHttpClient(static function (string $method, string $url) use ($requests, $listing): MockResponse {
            $requests[] = $method.' '.$url;

            return match ($method.' '.$url) {
                'PROPFIND '.self::BASE_URL.'/Contracts' => new MockResponse($listing, ['http_code' => 207]),
                'GET '.self::BASE_URL.'/Contracts/acme.txt' => new MockResponse(self::CONTRACT, ['http_code' => 200]),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });
        static::getContainer()->set(WebDavClient::class, new WebDavClient($server, static::getContainer()->get(SsrfGuard::class)));

        return $requests;
    }

    /** Connects the folder the way the connections page does and returns its channel name. */
    private function connectFolder(User $owner): string
    {
        static::getContainer()->get(ConnectionService::class)->create((int) $owner->getId(), [
            'type' => 'webdav',
            'name' => 'Team files',
            'secret' => 'app-password',
            'config' => ['base_url' => self::BASE_URL, 'username' => 'ada'],
        ]);
        foreach (static::getContainer()->get(PlannerChannelCatalog::class)->forUser((int) $owner->getId()) as $channel) {
            if (PlannerChannel::KIND_FOLDER === $channel->kind) {
                return $channel->key;
            }
        }
        self::fail('The connected folder is not offered to the steps.');
    }
}
