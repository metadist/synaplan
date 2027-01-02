<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ReadEditedFileMessage;
use App\Service\Office\Wopi\EditedFileReader;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReadEditedFileMessageHandler
{
    public function __construct(private EditedFileReader $reader)
    {
    }

    public function __invoke(ReadEditedFileMessage $message): void
    {
        $this->reader->read($message->fileId);
    }
}
