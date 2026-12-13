<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Coarse kind of a file extension, used for routing and labelling.
 *
 * Unknown extensions have no category. Callers tell "not a known kind"
 * from a real kind by a null result, never by an empty string.
 */
enum FileCategory: string
{
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case Document = 'document';
}
