<?php

declare(strict_types=1);

namespace App\Message;

/**
 * One file of a "Keep searchable" watch has settled: read its text and make
 * its vectors, off the sweep that found it. Carries the id of the watch item
 * and which try this is, because an outage must not cost the person the file.
 */
final readonly class ReadWatchedFile
{
    public function __construct(public int $itemId, public int $attempt = 1)
    {
    }
}
