<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Service\File\FileGroupDeletionService;

/**
 * A file the run made itself gives way to its newer version, so the person
 * finds the finished file under the answer and not every draft of it. A file
 * of the person or of an earlier answer never goes, whatever the model says.
 */
final readonly class ChatRunDrafts
{
    public function __construct(
        private ChatRunReplyFiles $reply,
        private FileGroupDeletionService $files,
    ) {
    }

    /** @return string|null what the model is told, or null when this run did not make the file and it stays */
    public function giveWay(ChatRunState $state, File $draft): ?string
    {
        $id = (int) $draft->getId();
        if (!\in_array($id, $state->made, true)) {
            return null;
        }
        $this->reply->detach($state, $draft);
        $this->files->deleteFile($state->userId, $draft);
        $state->made = array_values(array_diff($state->made, [$id]));

        return 'The draft with file_id '.$id.' is removed; use the new file_id from now on.';
    }
}
