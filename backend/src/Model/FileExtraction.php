<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The one way Synaplan reads text out of an extension.
 *
 * A type has exactly one of these. Store-only archives and extensions that
 * are only a name (a WhatsApp container, a conversation label) are None.
 */
enum FileExtraction: string
{
    /** Plain text read as-is: txt, md, csv, notes. */
    case Native = 'native';

    /** Office, PDF, calendar and HTML, through Tika or a format conversion. */
    case Office = 'office';

    /** Speech to text. */
    case Audio = 'audio';

    /** Vision description of a picture. */
    case Image = 'image';

    /** Audio track plus a key frame. webm voice notes stay Audio. */
    case Video = 'video';

    /** Apple HEIC/HEIF, transcoded to JPEG before anything else reads it. */
    case Heic = 'heic';

    /** An .eml or .msg mail file. */
    case Mail = 'mail';

    /** Stored or named, never unpacked. */
    case None = 'none';
}
