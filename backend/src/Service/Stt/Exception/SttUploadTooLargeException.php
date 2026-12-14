<?php

declare(strict_types=1);

namespace App\Service\Stt\Exception;

/**
 * A transcription upload over the app limit; answered with 413.
 */
final class SttUploadTooLargeException extends \InvalidArgumentException
{
}
