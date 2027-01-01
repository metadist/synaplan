<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Message\ReadEditedFileMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Asks a worker to read a file that was changed in the office editor.
 *
 * The document is saved already, so a queue that is down is no reason to
 * refuse the editor.
 */
final readonly class EditedFileQueue
{
    /** An editor that broke off holds its lock for that long. */
    private const ABANDONED_MS = (WopiLockStore::TTL_SECONDS + 60) * 1000;
    private const BUSY_MS = 30_000;

    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    /** The last one has closed the document. */
    public function now(int $fileId): bool
    {
        return $this->ask($fileId, 0);
    }

    /** Somebody else reads the file at this moment. */
    public function soon(int $fileId): bool
    {
        return $this->ask($fileId, self::BUSY_MS);
    }

    /** In case nobody ever says that the document is closed: the editor can break off, and so can this queue. */
    public function whenAbandoned(int $fileId): bool
    {
        return $this->ask($fileId, self::ABANDONED_MS);
    }

    private function ask(int $fileId, int $delayMs): bool
    {
        try {
            $this->bus->dispatch(new ReadEditedFileMessage($fileId), $delayMs > 0 ? [new DelayStamp($delayMs)] : []);

            return true;
        } catch (MessengerException $e) {
            $this->logger->error('The queue did not take a file changed in the office editor; it is read after the next save or close', [
                'file_id' => $fileId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
