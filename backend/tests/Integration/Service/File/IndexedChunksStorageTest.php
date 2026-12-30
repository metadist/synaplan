<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\File;

use App\Entity\File;
use App\Service\File\CloudFileIndexGuard;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\MariaDBVectorStorage;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** What a run that indexes a file in steps relies on in the database. */
final class IndexedChunksStorageTest extends KernelTestCase
{
    use CreatesTestEntities;

    private MariaDBVectorStorage $storage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->storage = static::getContainer()->get(MariaDBVectorStorage::class);
    }

    protected function tearDown(): void
    {
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testOnlyTheChunksStoredLastAreDropped(): void
    {
        $userId = (int) $this->createUser('chunks')->getId();
        $this->storage->storeChunkBatch([self::chunk($userId, 901, 'one'), self::chunk($userId, 901, 'two')]);
        $this->storage->storeChunkBatch([self::chunk($userId, 902, 'other file')]);
        $this->storage->storeChunkBatch([self::chunk($userId, 901, 'three'), self::chunk($userId, 901, 'four')]);

        try {
            self::assertSame(0, $this->storage->keepFirstChunks($userId, 901, 4));
            self::assertSame(2, $this->storage->keepFirstChunks($userId, 901, 2));

            self::assertSame(['one', 'two'], $this->texts($userId, 901));
            self::assertSame(['other file'], $this->texts($userId, 902));
        } finally {
            $this->storage->deleteAllForUser($userId);
        }
    }

    public function testAFileItsCloudDeletedMeanwhileTakesNoMoreChunks(): void
    {
        $user = $this->createUser('cloud-gone');
        $file = (new File())->setUserId((int) $user->getId())->setFilePath('x/plan.txt')->setFileType('txt')
            ->setFileName('plan.txt')->setFileSize(1)->setFileMime('text/plain')->setStatus('vectorizing');
        $this->em->persist($file);
        $this->em->flush();
        $id = (int) $file->getId();
        $guard = static::getContainer()->get(CloudFileIndexGuard::class);
        self::assertTrue($guard->allowsWrite($id));

        // Another process says so; this one still holds the row as it was.
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE BFILES SET BSOURCEDELETEDAT = 1 WHERE BID = ?', [$id]);

        try {
            self::assertFalse($guard->allowsWrite($id));
            self::assertTrue($guard->allowsWrite(2_000_000_123), 'entries without a file row, such as crawled pages');
        } finally {
            $connection->executeStatement('DELETE FROM BFILES WHERE BID = ?', [$id]);
            $this->em->detach($file);
        }
    }

    private static function chunk(int $userId, int $fileId, string $text): VectorChunk
    {
        return new VectorChunk($userId, $fileId, 'plans', 0, 0, 0, 0, $text, array_fill(0, 1024, 0.1));
    }

    /** @return list<string> */
    private function texts(int $userId, int $fileId): array
    {
        /** @var list<string> $texts */
        $texts = static::getContainer()->get(Connection::class)->executeQuery(
            'SELECT BTEXT FROM BRAG WHERE BUID = ? AND BMID = ? ORDER BY BID',
            [$userId, $fileId],
        )->fetchFirstColumn();

        return $texts;
    }
}
