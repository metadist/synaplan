<?php

declare(strict_types=1);

namespace App\Service\Tool\Execution;

use App\Service\Document\Tool\DocumentSession;

/**
 * Who is asking for the tool. The document session is set only for a
 * document edit; other callers leave it empty. `approvalId` is the approval
 * that already allowed this run, so the audit row can link to it. It is
 * never an argument or a result. `mayAsk` is false for a caller with no way
 * back to a call once it is approved: the gate then refuses a call that
 * would ask, and stores no approval.
 */
final readonly class ToolCaller
{
    public function __construct(
        public ?int $userId,
        public string $channel,
        public bool $unattended = false,
        public ?string $requestId = null,
        public ?DocumentSession $document = null,
        public ?int $approvalId = null,
        public bool $mayAsk = true,
    ) {
    }
}
