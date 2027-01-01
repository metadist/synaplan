<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/** The change cannot be made inside the file; it has to be built anew. */
final class NotInFileException extends \RuntimeException
{
}
