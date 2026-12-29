<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

/**
 * What the person sent: the text, the attached files, a quoted excerpt, the
 * answer they asked to continue, or the message this one is a new wording of.
 */
final readonly class StreamUserInput
{
    /**
     * @param list<int>   $fileIds
     * @param string|null $continueMessageId the cut-off answer to continue, as sent
     * @param int|null    $waitingMessageId  the message that holds all this already, because it had to wait for its turn; a worker runs that turn
     * @param int|null    $editOf            the earlier question this one replaces, as sent
     */
    public function __construct(
        public string $message,
        public array $fileIds = [],
        public ?string $continueMessageId = null,
        public ?StreamQuote $quote = null,
        public ?int $waitingMessageId = null,
        public ?int $editOf = null,
    ) {
    }
}
