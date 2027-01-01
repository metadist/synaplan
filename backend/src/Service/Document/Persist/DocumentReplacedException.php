<?php

declare(strict_types=1);

namespace App\Service\Document\Persist;

/** Something else took the place of the document before its version could be stored. */
final class DocumentReplacedException extends \RuntimeException
{
}
