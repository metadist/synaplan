<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Destination;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\Destination\DestinationProvider;
use App\Service\Destination\DestinationRegistry;
use App\Service\Destination\DestinationResult;
use App\Service\Destination\FileSendService;
use App\Service\File\FileStorageService;
use PHPUnit\Framework\TestCase;

final class FileSendServiceTest extends TestCase
{
    public function testOtherUsersFileIsForbidden(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getUserId')->willReturn(2);

        $files = $this->createMock(FileRepository::class);
        $files->method('find')->willReturn($file);

        $service = new FileSendService(
            $files,
            $this->createStub(FileStorageService::class),
            new DestinationRegistry([]),
        );

        $result = $service->send(15, 1, 'email', []);
        $this->assertSame(403, $result['status']);
        $this->assertSame('unauthorized', $result['body']['code']);
    }

    /**
     * The proxy in front gives up after about 100 seconds.
     */
    public function testTheBrowserGetsItsAnswerBeforeTheProxyGivesUp(): void
    {
        $file = $this->createStub(File::class);
        $file->method('getUserId')->willReturn(1);
        $file->method('getId')->willReturn(15);
        $file->method('getFilePath')->willReturn('1/000/a.txt');
        $file->method('getDisplayName')->willReturn('a.txt');
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $storage = $this->createStub(FileStorageService::class);
        $storage->method('getAbsolutePath')->willReturn(__FILE__);
        $provider = $this->createMock(DestinationProvider::class);
        $provider->method('id')->willReturn('webdav');
        $provider->expects(self::once())->method('send')
            ->with(self::anything(), ['connection_id' => 7, 'message_id' => null, 'max_seconds' => 80])
            ->willReturn(DestinationResult::success('Synaplan/a.txt'));

        $result = (new FileSendService($files, $storage, new DestinationRegistry([$provider])))
            ->send(15, 1, 'webdav', ['connection_id' => 7, 'max_seconds' => 9000]);

        self::assertSame(200, $result['status']);
    }

    public function testMissingFileIsNotFound(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->method('find')->willReturn(null);

        $service = new FileSendService(
            $files,
            $this->createStub(FileStorageService::class),
            new DestinationRegistry([]),
        );

        $result = $service->send(15, 1, 'email', []);
        $this->assertSame(404, $result['status']);
    }
}
