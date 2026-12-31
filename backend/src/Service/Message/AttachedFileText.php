<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\Entity\Message;

/**
 * The text of the files attached to a message, one file and several alike. A
 * voice note whose transcript is the message itself is the person's words,
 * not a file.
 */
final class AttachedFileText
{
    public static function of(Message $message): string
    {
        $texts = [];
        if ($message->getFile() > 0 && !SpokenInput::isLegacySpokenAudio($message)) {
            $legacy = trim($message->getFileText());
            if ('' !== $legacy) {
                $texts[] = $legacy;
            }
        }
        foreach ($message->getFiles() as $file) {
            if (SpokenInput::isSpokenAudio($message, $file)) {
                continue;
            }
            $text = trim($file->getFileText());
            if ('' !== $text) {
                $texts[] = $text;
            }
        }

        return implode("\n\n---\n\n", $texts);
    }
}
