<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Message\ReadEditedFileMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;

/** The files whose text has to be read again because someone changed them in the office editor. */
final readonly class EditedFileQueue
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    /** The document is saved and unlocked already, so a queue that is down is no reason to refuse the editor. */
    public function add(int $fileId): void
    {
        try {
            $this->bus->dispatch(new ReadEditedFileMessage($fileId));
        } catch (MessengerException $e) {
            $this->logger->error('A file changed in the office editor is not read again, the queue did not take it', [
                'file_id' => $fileId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
