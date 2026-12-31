<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CloudWatch;

use App\Entity\User;
use App\Service\CloudWatch\CloudFileUploads;
use App\Service\CloudWatch\WatchLocks;
use App\Service\File\FileUploadService;
use App\Service\File\UploadOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A person and a watch can send the same cloud file at the same time. Only
 * one of them may look for its file and store it.
 */
final class CloudFileUploadsTest extends TestCase
{
    #[DataProvider('uploads')]
    public function testOnlyAnUploadThatTakesThePlaceOfACloudFileKeepsAWatchWaiting(UploadOptions $options, bool $waits): void
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);
        $locks = new WatchLocks(new LockFactory(new InMemoryStore()));
        $free = [];
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::exactly(2))->method('uploadBatch')->with([], $user, 'Contracts', 'vectorize', $options)->willReturnCallback(
            static function () use ($locks, &$free): array {
                $watch = $locks->ofCloudFile(7, 'pi_1', 'doc-1');
                $free[] = $watch->acquire();
                $watch->release();

                return ['success' => true, 'files' => [], 'errors' => [], 'total_time_ms' => count($free), 'process_level' => 'vectorize'];
            },
        );
        $service = new CloudFileUploads($uploads, $locks);

        // The second one finds the lock free again.
        foreach ([1, 2] as $time) {
            self::assertSame($time, $service->upload([], $user, 'Contracts', 'vectorize', $options)['total_time_ms']);
        }

        self::assertSame([!$waits, !$waits], $free);
    }

    /** @return iterable<string, array{UploadOptions, bool}> */
    public static function uploads(): iterable
    {
        yield 'a new version of a cloud file' => [new UploadOptions(source: 'nextcloud', sourceId: 'doc-1', overwrite: true, sourceInstance: 'pi_1'), true];
        yield 'a copy beside it' => [new UploadOptions(source: 'nextcloud', sourceId: 'doc-1', sourceInstance: 'pi_1'), false];
        yield 'a file from the computer' => [new UploadOptions(), false];
    }
}
