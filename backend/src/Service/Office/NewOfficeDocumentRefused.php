<?php

declare(strict_types=1);

namespace App\Service\Office;

/**
 * Why a new office document was not made: the HTTP status to answer with, a
 * sentence, and the code of the upload when the upload refused the file
 * ({@see \App\Service\File\UploadRefusal}).
 */
final class NewOfficeDocumentRefused extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $refusal = null,
    ) {
        parent::__construct($message);
    }
}
