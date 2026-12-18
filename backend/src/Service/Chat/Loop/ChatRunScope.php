<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ChatFileRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Project\ProjectTurnContext;

/**
 * What one unit of a chat run may use, resolved again at every unit: the
 * person, the chat, and the chat's project as it is now.
 *
 * An incognito run has no chat and no project. Its files are the ones its
 * incognito session lists ({@see $incognitoFiles}), and only those. It
 * reads what the person saved only while their turn left "Use saved
 * memories and knowledge" on ({@see $savedContext}).
 *
 * A guest's run belongs to the account every guest shares: only its chat
 * is the guest's own, so it gets no tool that reads or writes the account.
 */
final readonly class ChatRunScope
{
    /**
     * @param list<int> $incognitoFiles
     * @param bool      $savedContext   an incognito run's "Use saved memories and knowledge", as its turn sent it
     */
    public function __construct(
        public User $user,
        public ?Chat $chat,
        public ?ProjectTurnContext $project,
        public ?string $incognito = null,
        public array $incognitoFiles = [],
        public bool $savedContext = false,
    ) {
    }

    /**
     * @param array<int> $files
     */
    public static function incognito(User $user, string $session, array $files, bool $savedContext = false): self
    {
        return new self($user, null, null, $session, array_values($files), $savedContext);
    }

    public function isIncognito(): bool
    {
        return null !== $this->incognito;
    }

    /** The run belongs to the account every guest shares, not to a person. */
    public function isGuest(): bool
    {
        return GuestSessionService::isSystemProcessor($this->user);
    }

    /** The run may use only the tools that need no account of a person: incognito and guests. */
    public function isAccountFree(): bool
    {
        return $this->isIncognito() || $this->isGuest();
    }

    /**
     * Whether the run may read what the person saved beyond the chat: their
     * knowledge and their mailbox. A person's own chat may. An incognito run
     * may while "Use saved memories and knowledge" is on, and stores nothing.
     * A guest's run never: every guest shares the account.
     */
    public function readsSaved(): bool
    {
        if ($this->isGuest()) {
            return false;
        }

        return !$this->isIncognito() || $this->savedContext;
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
