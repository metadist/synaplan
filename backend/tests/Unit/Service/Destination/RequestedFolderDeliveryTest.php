<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Destination;

use App\Entity\Connection;
use App\Repository\ConnectionRepository;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\Destination\DestinationFailureCode;
use App\Service\Destination\DestinationProvider;
use App\Service\Destination\DestinationRegistry;
use App\Service\Destination\DestinationResult;
use App\Service\Destination\RequestedFolderDelivery;
use App\Service\Destination\ShareableFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RequestedFolderDeliveryTest extends TestCase
{
    public function testDetectsExplicitNextcloudSaveRequests(): void
    {
        $delivery = $this->delivery();

        self::assertTrue($delivery->userAskedToSaveToFolder(
            'Erstelle das Bild einer Katze und lege es in meinen Nextcloud-Account'
        ));
        self::assertTrue($delivery->userAskedToSaveToFolder('save this image to my Nextcloud'));
        self::assertTrue($delivery->userAskedToSaveToFolder('create a document and put it into my Dropbox'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Erstelle das Bild einer Katze'));
        self::assertFalse($delivery->userAskedToSaveToFolder('What is Nextcloud?'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Do you support Dropbox?'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Male ein Bild von einem Apfel und speichere es in meiner Nextcloud'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Leg das Bild in meinem Dropbox-Ordner ab'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Haz una imagen y guárdala en mi Dropbox'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Wie viel Speicherplatz hat meine Nextcloud?'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Draw an apple. Do not save it to Nextcloud.'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Draw a file folder icon'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Male einen Apfel, aber speichere ihn nicht in der Nextcloud'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Draw an apple and file it in my Nextcloud'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Make the chart and file this under Reports in my Dropbox'));
        self::assertTrue($delivery->userAskedToSaveToFolder('Draw an apple and file the image in my Nextcloud'));
        self::assertTrue($delivery->userAskedToSaveToFolder('File a copy in my Dropbox'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Summarize the file in my Nextcloud folder'));
        self::assertFalse($delivery->userAskedToSaveToFolder('Open my file the way it is in my Dropbox folder'));
    }

    public function testNamesTheCloudThatTakesNoFilesBeforeAnythingIsSent(): void
    {
        $dropbox = $this->connection(1, 'user@example.com', ['channel' => 'dropbox'], Connection::TYPE_DROPBOX);
        $nextcloud = $this->connection(2, 'cloud.example.org folder (sam)', ['channel' => 'nextcloud']);

        self::assertSame(
            ['nextcloud', null, null, '', null, 'nextcloud', 'onedrive', 'nextcloud', null, null, null, null],
            [
                $this->delivery([$dropbox])->missingFolderFor(1, 'Male ein Bild und speichere es in meiner Nextcloud'),
                $this->delivery([$dropbox, $nextcloud])->missingFolderFor(1, 'Male ein Bild und speichere es in meiner Nextcloud'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Male ein Bild mit dem Nextcloud-Logo'),
                $this->delivery([])->missingFolderFor(1, 'save it to my folder'),
                $this->delivery([$nextcloud])->missingFolderFor(1, 'save it to my folder'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Kannst du das Bild in meiner Nextcloud ablegen?'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Speichere das Bild in meinem OneDrive-Ordner'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Bir elma çiz ve Nextcloud\'uma kaydet'),
                $this->delivery([])->missingFolderFor(1, 'Draw a file folder icon'),
                $this->delivery([])->missingFolderFor(1, 'Draw a security guard holding a folder'),
                $this->delivery([])->missingFolderFor(1, 'Design a folder icon and put a star on it'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Draw an apple, but do not save it to my Nextcloud'),
            ],
        );
        self::assertSame(
            ['nextcloud', 'nextcloud', 'nextcloud', '', 'onedrive', 'nextcloud', null, null, null],
            [
                $this->delivery([$dropbox])->missingFolderFor(1, 'Save it to the shared team Nextcloud folder'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Leg es in der Nextcloud unter Fotos/Urlaub ab'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Kaydet onu Nextcloud\'a'),
                $this->delivery([])->missingFolderFor(1, 'Enregistre l’image dans mon dossier'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Draw a cat and save it to my OneDrive'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Speichere es in meinen Nextcloud-Bilder-Ordner'),
                $this->delivery([$dropbox])->missingFolderFor(1, 'Bir elma çiz ama Nextcloud\'a kaydetme'),
                $this->delivery([])->missingFolderFor(1, 'Draw a file in a folder'),
                $this->delivery([])->missingFolderFor(1, 'Draw a dog with a broken leg next to a folder'),
            ],
        );
    }

    public function testSendsToTheOnlyWebDavConnection(): void
    {
        $connection = $this->connection(7, 'nextcloud-Ordner (admin)');
        $provider = new class($connection) implements DestinationProvider {
            public function __construct(private Connection $connection)
            {
            }

            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                TestCase::assertSame(7, $params['connection_id']);
                TestCase::assertSame('cat.png', $file->name);

                return DestinationResult::success('Synaplan/cat.png', ['connection' => $this->connection->getName()]);
            }
        };

        $dir = sys_get_temp_dir().'/folder_delivery_'.uniqid();
        mkdir($dir, 0777, true);
        $path = $dir.'/cat.png';
        file_put_contents($path, 'png');

        $result = $this->delivery([$connection], $provider)->send(1, [
            ['path' => $path, 'name' => 'cat.png'],
        ]);

        self::assertTrue($result['ok']);
        self::assertSame(1, $result['sent']);
        self::assertSame('nextcloud', $result['channel']);
        self::assertStringContainsString('nextcloud', $result['message']);

        @unlink($path);
        @rmdir($dir);
    }

    /**
     * The result names every file that was saved, and every one that was not,
     * so the answer never claims a file reached the folder when it did not.
     */
    public function testNamesEverySavedAndEveryMissedFile(): void
    {
        $connection = $this->connection(7, 'nextcloud-Ordner (admin)');
        $provider = new class implements DestinationProvider {
            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                return 'broken.mp4' === $file->name
                    ? DestinationResult::failure(DestinationFailureCode::Unreachable)
                    : DestinationResult::success('Synaplan/'.$file->name);
            }
        };

        $dir = sys_get_temp_dir().'/folder_delivery_'.uniqid();
        mkdir($dir, 0777, true);
        foreach (['report.pdf', 'film.mp4', 'broken.mp4'] as $name) {
            file_put_contents($dir.'/'.$name, 'x');
        }

        $result = $this->delivery([$connection], $provider)->send(1, [
            ['path' => $dir.'/report.pdf', 'name' => 'report.pdf'],
            ['path' => $dir.'/film.mp4', 'name' => 'film.mp4'],
            ['path' => $dir.'/broken.mp4', 'name' => 'broken.mp4'],
            ['path' => $dir.'/gone.png', 'name' => 'gone.png'],
        ]);

        self::assertTrue($result['ok']);
        self::assertSame(2, $result['sent']);
        self::assertSame(
            'Saved only 2 of 4 files to nextcloud: Synaplan/report.pdf, Synaplan/film.mp4. Not saved: broken.mp4, gone.png (unreachable).',
            $result['message'],
        );
        self::assertSame(['Synaplan/report.pdf', 'Synaplan/film.mp4'], $result['places']);
        self::assertSame(['broken.mp4', 'gone.png'], $result['missed']);

        foreach (['report.pdf', 'film.mp4', 'broken.mp4'] as $name) {
            @unlink($dir.'/'.$name);
        }
        @rmdir($dir);
    }

    public function testResolvesTheNamedFolderChannel(): void
    {
        $nextcloud = $this->connection(7, 'nextcloud-Ordner (admin)', ['channel' => 'nextcloud']);
        $other = $this->connection(8, 'Archive', ['channel' => 'folder']);
        $provider = new class implements DestinationProvider {
            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                TestCase::assertSame(7, $params['connection_id']);

                return DestinationResult::success('Synaplan/cat.png');
            }
        };

        $dir = sys_get_temp_dir().'/folder_delivery_'.uniqid();
        mkdir($dir, 0777, true);
        $path = $dir.'/cat.png';
        file_put_contents($path, 'png');

        $result = $this->delivery([$nextcloud, $other], $provider)->send(1, [
            ['path' => $path, 'name' => 'cat.png'],
        ], 'nextcloud');

        self::assertTrue($result['ok']);
        self::assertSame('nextcloud', $result['channel']);

        @unlink($path);
        @rmdir($dir);
    }

    /**
     * A server that stops answering is not asked again for every other file,
     * and the answer says how many files arrived.
     */
    public function testAServerThatStopsAnsweringEndsTheDeliveryAndTheMessageCountsTheFiles(): void
    {
        $provider = new class implements DestinationProvider {
            public int $calls = 0;

            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                return 1 === ++$this->calls
                    ? DestinationResult::success('Synaplan/a.txt')
                    : DestinationResult::failure(DestinationFailureCode::Unreachable, ['reason' => DestinationResult::REASON_NO_ANSWER]);
            }
        };
        $file = ['path' => __FILE__, 'name' => 'a.txt'];

        $result = $this->delivery([$this->connection(7, 'My cloud', ['channel' => 'nextcloud'])], $provider)->send(1, [$file, $file, $file, $file]);

        self::assertSame(2, $provider->calls);
        self::assertSame(1, $result['sent']);
        self::assertSame('Saved only 1 of 4 files to nextcloud: Synaplan/a.txt. Not saved: a.txt, a.txt, a.txt (unreachable).', $result['message']);
    }

    public function testAllFilesShareTheTimeOfTheCall(): void
    {
        $provider = new class implements DestinationProvider {
            /** @var list<int> */
            public array $secondsLeft = [];

            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                $this->secondsLeft[] = (int) ($params['max_seconds'] ?? 999);
                usleep(1_100_000);

                return DestinationResult::success('Synaplan/a.txt');
            }
        };
        $file = ['path' => __FILE__, 'name' => 'a.txt'];

        $result = $this->delivery([$this->connection(7, 'My cloud', ['channel' => 'nextcloud'])], $provider)->send(1, [$file, $file, $file], null, 2);

        self::assertCount(1, $provider->secondsLeft, 'no file starts once the time is used up');
        self::assertLessThanOrEqual(2, $provider->secondsLeft[0]);
        self::assertSame('Saved only 1 of 3 files to nextcloud: Synaplan/a.txt. Not saved: a.txt, a.txt (out of time).', $result['message']);
    }

    /**
     * PHP ends the process at its limit, so the upload has to end before.
     */
    public function testTheFilesEndBeforeATimeLimitLeftByAnEarlierStep(): void
    {
        $provider = new class implements DestinationProvider {
            public int $secondsLeft = 0;

            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                $this->secondsLeft = (int) ($params['max_seconds'] ?? 0);

                return DestinationResult::success('Synaplan/a.txt');
            }
        };
        set_time_limit(35);
        try {
            $this->delivery([$this->connection(7, 'My cloud', ['channel' => 'nextcloud'])], $provider)->send(1, [['path' => __FILE__]]);
        } finally {
            set_time_limit(0);
        }

        self::assertGreaterThan(0, $provider->secondsLeft);
        self::assertLessThanOrEqual(20, $provider->secondsLeft);
    }

    public function testFailsWhenNoFolderIsConnected(): void
    {
        $result = $this->delivery([])->send(1, [['path' => '/tmp/x.png', 'name' => 'x.png']]);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('no folder is connected', $result['message']);
    }

    /**
     * @param list<string> $folders the connected folders, by key
     */
    #[DataProvider('namedClouds')]
    public function testAFileOnlyGoesToTheCloudTheMessageNames(string $text, array $folders, string|int|null $expected): void
    {
        $known = [
            'dropbox' => $this->connection(1, 'user@example.com', ['channel' => 'dropbox'], Connection::TYPE_DROPBOX),
            'nextcloud' => $this->connection(2, 'cloud.example.org folder (sam)', ['channel' => 'nextcloud', 'base_url' => 'https://nextcloud.example.org']),
            'opencloud' => $this->connection(3, 'Team', ['channel' => 'opencloud-2', 'base_url' => 'https://files.example.org']),
            // As the form creates it: one entry for "Nextcloud / ownCloud".
            'neutral' => $this->connection(4, 'files.example.net folder (sam)', ['channel' => 'nextcloud', 'base_url' => 'https://files.example.net']),
            'folder' => $this->connection(5, 'Archive', ['channel' => 'folder', 'base_url' => 'https://dav.example.org']),
            'dav address' => $this->connection(7, 'b.example.org folder (sam)', ['channel' => 'opencloud', 'base_url' => 'https://b.example.org/remote.php/webdav']),
            'second' => $this->connection(6, 'a.example.org folder (sam)', ['channel' => 'nextcloud-2', 'base_url' => 'https://a.example.org']),
        ];

        self::assertSame($expected, $this->delivery(array_map(static fn (string $key): Connection => $known[$key], $folders))->folderNamedIn(1, $text));
    }

    /**
     * @return iterable<string, array{string, list<string>, string|int|null}>
     */
    public static function namedClouds(): iterable
    {
        yield 'the cloud is not connected' => ['save it to my Nextcloud', ['dropbox'], 'nextcloud'];
        yield 'not even a similar one' => ['lege es in meine Nextcloud', ['opencloud'], 'nextcloud'];
        yield 'a cloud that takes no files here' => ['save it to my Google Drive folder', ['dropbox', 'nextcloud'], 'googledrive'];
        yield 'one of several' => ['save it to my OpenCloud', ['nextcloud', 'opencloud'], 3];
        yield 'Dropbox beside Nextcloud' => ['put it into my Dropbox', ['nextcloud', 'dropbox'], 1];
        yield 'two words' => ['save it to my next cloud folder', ['dropbox', 'nextcloud'], 2];
        yield 'the target, not the source' => ['take the logo from my Nextcloud and save it to my Dropbox', ['nextcloud', 'dropbox'], 1];
        yield 'the target, not the topic' => ['Lege in meiner Dropbox ein Bild mit dem Nextcloud-Logo ab', ['nextcloud', 'dropbox'], 1];
        yield 'a cloud that is ruled out' => ['save it to my Dropbox, not to Nextcloud', ['nextcloud', 'dropbox'], 1];
        yield 'the target, then the source' => ['Lege das Bild in meine Dropbox. Das Logo liegt in meiner Nextcloud.', ['nextcloud', 'dropbox'], 1];
        yield 'the target, then a cloud without a folder here' => ['Save it to my Dropbox. The original is on Google Drive.', ['dropbox'], 1];
        yield 'the target right before the topic' => ['Save to Dropbox the Nextcloud logo', ['dropbox'], 1];
        yield 'the source, then a folder of the target' => ['Nimm das Logo in meiner Nextcloud und lege das Bild im Dropbox-Ordner ab', ['nextcloud', 'dropbox'], 1];
        yield 'one ruled out before the target' => ['Lege es nicht in Nextcloud sondern Dropbox', ['nextcloud', 'dropbox'], 1];
        yield 'one ruled out, then the place' => ['Save it not to Nextcloud but to my Dropbox', ['nextcloud', 'dropbox'], 1];
        yield 'a request that is ruled out' => ["Don't save it to Dropbox, save it to my Nextcloud.", ['nextcloud', 'dropbox'], 2];
        yield 'ruled out with one verb' => ['Do not save it to Dropbox but to Nextcloud', ['nextcloud', 'dropbox'], 2];
        yield 'a cloud of their own' => ['Save it to a folder on my own cloud', ['nextcloud'], null];
        yield 'no word before the cloud' => ["Nextcloud'a kaydet", ['dropbox', 'nextcloud'], 2];
        yield 'the first of two Nextclouds' => ['save it to my Nextcloud', ['second', 'nextcloud'], 2];
        yield 'the second by its channel name' => ['save it to nextcloud-2', ['nextcloud', 'second'], 6];
        yield 'a second one that does not exist' => ['save it to nextcloud-2', ['nextcloud'], 'nextcloud-2'];
        yield 'only the second one is left' => ['save it to my Nextcloud', ['dropbox', 'second'], 6];
        yield 'an ownCloud from the form' => ['save it to my ownCloud', ['dropbox', 'neutral'], 4];
        yield 'a Nextcloud is not an ownCloud' => ['save it to my ownCloud', ['nextcloud'], 'owncloud'];
        yield 'the product of this folder is unknown' => ['save it to my Nextcloud', ['dropbox', 'folder'], 5];
        yield 'an unknown WebDAV folder is no Dropbox' => ['save it to my Dropbox', ['folder'], 'dropbox'];
        yield 'the WebDAV folder before an address with that word' => ['save it to my WebDAV folder', ['dav address', 'folder'], 5];
        yield 'any WebDAV folder' => ['save it to my WebDAV folder', ['dropbox', 'nextcloud'], 2];
        yield 'Dropbox is no WebDAV folder' => ['save it to my WebDAV folder', ['dropbox'], 'webdav'];
        yield 'no cloud named' => ['save it to my folder', ['dropbox'], null];
        yield 'an inflected verb before the target' => ['Speichere es in meiner Dropbox, das Original liegt in meiner Nextcloud', ['nextcloud', 'dropbox'], 1];
    }

    public function testANameThatTakesNoFilesIsNotCalledMissing(): void
    {
        $delivery = $this->delivery([$this->connection(8, 'Archive', ['channel' => 'folder'])]);

        $result = $delivery->send(1, [['path' => '/tmp/x', 'name' => 'x.txt']], 'nextcloud');

        self::assertFalse($result['ok']);
        self::assertSame('no folder named "nextcloud" takes files — add it under Settings → Connections', $result['message']);
    }

    /**
     * The provider is picked by connection TYPE: a `dropbox` connection must
     * go through the dropbox provider, never through webdav.
     */
    public function testRoutesADropboxChannelToTheDropboxProvider(): void
    {
        $dropbox = $this->connection(9, 'user@example.com', ['channel' => 'dropbox'], Connection::TYPE_DROPBOX);
        $nextcloud = $this->connection(7, 'nextcloud-Ordner (admin)', ['channel' => 'nextcloud']);

        $dropboxProvider = new class implements DestinationProvider {
            public bool $called = false;

            public function id(): string
            {
                return 'dropbox';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                $this->called = true;
                TestCase::assertSame(9, $params['connection_id']);

                return DestinationResult::success('Synaplan/plan.docx', ['newName' => 'plan.docx']);
            }
        };

        $dir = sys_get_temp_dir().'/folder_delivery_'.uniqid();
        mkdir($dir, 0777, true);
        $path = $dir.'/plan.docx';
        file_put_contents($path, 'docx');

        $result = $this->delivery([$nextcloud, $dropbox], null, $dropboxProvider)->send(1, [
            ['path' => $path, 'name' => 'plan.docx'],
        ], 'dropbox');

        self::assertTrue($result['ok']);
        self::assertTrue($dropboxProvider->called);
        self::assertSame('dropbox', $result['channel']);

        @unlink($path);
        @rmdir($dir);
    }

    /**
     * @param list<Connection> $connections
     */
    private function delivery(array $connections = [], ?DestinationProvider $provider = null, ?DestinationProvider $dropboxProvider = null): RequestedFolderDelivery
    {
        $repo = $this->createMock(ConnectionRepository::class);
        $repo->method('findByOwner')->willReturn($connections);

        $webdav = $provider ?? new class implements DestinationProvider {
            public function id(): string
            {
                return 'webdav';
            }

            public function send(ShareableFile $file, array $params): DestinationResult
            {
                return DestinationResult::failure(DestinationFailureCode::Unreachable);
            }
        };

        $providers = [$webdav];
        if (null !== $dropboxProvider) {
            $providers[] = $dropboxProvider;
        }

        return new RequestedFolderDelivery(
            $repo,
            new DestinationRegistry($providers),
            $this->createMock(LoggerInterface::class),
            new PlannerChannelCatalog($repo),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function connection(int $id, string $name, array $config = [], string $type = 'webdav'): Connection
    {
        $connection = new Connection(1, $type, $name);
        $ref = new \ReflectionProperty(Connection::class, 'id');
        $ref->setValue($connection, $id);
        if ([] !== $config) {
            $connection->setConfig($config);
        }

        return $connection;
    }
}
