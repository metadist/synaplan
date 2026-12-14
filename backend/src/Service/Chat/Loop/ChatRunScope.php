<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Service\Project\ProjectTurnContext;

/**
 * What one unit of a chat run may use, resolved again at every unit: the
 * person, the chat, and the chat's project as it is now.
 *
 * An incognito run has no chat and no project. Its files are the ones its
 * incognito session lists ({@see $incognitoFiles}), and only those.
 */
final readonly class ChatRunScope
{
    /**
     * @param list<int> $incognitoFiles
     */
    public function __construct(
        public User $user,
        public ?Chat $chat,
        public ?ProjectTurnContext $project,
        public ?string $incognito = null,
        public array $incognitoFiles = [],
    ) {
    }

    public static function incognito(User $user, string $session, array $files): self
    {
        return new self($user, null, null, $session, array_values($files));
    }

    public function isIncognito(): bool
    {
        return null !== $this->incognito;
    }

    /** The chat's ID; 0 for an incognito run. */
    public function chatId(): int
    {
        return (int) $this->chat?->getId();
    }

    /** A file the run may open: one of the chat's (or its project's), or of the incognito session. */
    public function file(ChatFileRepository $files, int $fileId): ?File
    {
        if ($this->isIncognito()) {
            return $files->findIncognito((int) $this->user->getId(), $this->incognitoFiles, $fileId);
        }

        return $files->findInChat((int) $this->user->getId(), $this->chatId(), $this->project?->groupKey, $fileId);
    }
}
