<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\File\FileProcessor;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\File\StoredFileText;
use App\Service\Office\Wopi\EditedFileQueue;
use App\Service\Office\Wopi\StoredDocumentReading;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Service\Office\Wopi\WopiLockStore;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;

/** Reading a stored file while somebody may save it, over files in one folder. */
trait StoredDocumentReadings
{
    private function storedFileText(FileProcessor $processor, ?EntityManagerInterface $em = null, ?MailFileIntake $mails = null): StoredFileText
    {
        return new StoredFileText($processor, $this->storedDocumentReading(em: $em), $em ?? $this->createStub(EntityManagerInterface::class), $mails);
    }

    private function storedDocumentReading(string $uploadDir = '/nowhere', ?EntityManagerInterface $em = null): StoredDocumentReading
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $em ??= $this->createStub(EntityManagerInterface::class);

        return new StoredDocumentReading(
            new WopiLockStore(new ArrayAdapter(), new LockFactory(new InMemoryStore())),
            new WopiFileUpdate(
                $em,
                new DocumentThumbnailDispatcher($bus, new OfficeConverterClient(new MockHttpClient(), new NullLogger(), '', 1000)),
                $this->createStub(StorageQuotaService::class),
                new EditedFileMarks($uploadDir),
                new EditedFileQueue($bus, new NullLogger()),
                new NullLogger(),
                $uploadDir,
            ),
            $em,
        );
    }
}
