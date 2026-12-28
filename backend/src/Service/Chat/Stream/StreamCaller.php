<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\File;
use App\Entity\GuestSession;
use App\Entity\User;
use App\Entity\WidgetSession;
use App\Service\Chat\Run\ChatRunService;

/**
 * Who streams a turn, and from where.
 *
 * A signed-in person streams as themselves. A widget visitor streams as the
 * widget owner, a guest on the trial as the shared processing user; both
 * keep their session so limits, counters and the resumable run are scoped
 * to the visitor, not to the shared user.
 */
final readonly class StreamCaller
{
    /**
     * @param string      $uiLanguage       the interface locale, the seed of the inbound message language
     * @param string|null $clientCountry    approximate country from the Cloudflare edge (CF-IPCountry)
     * @param string|null $widgetTaskPrompt the task prompt the widget is locked to
     * @param string|null $clientTimezone   IANA zone of the person's screen, when the client sent a known one
     */
    public function __construct(
        public User $user,
        public string $uiLanguage,
        public ?string $clientCountry = null,
        public ?WidgetSession $widgetSession = null,
        public ?GuestSession $guestSession = null,
        public ?string $widgetTaskPrompt = null,
        public bool $providerDiagnostics = false,
        public ?string $clientTimezone = null,
    ) {
    }

    public function isWidget(): bool
    {
        return null !== $this->widgetSession;
    }

    public function isGuest(): bool
    {
        return null !== $this->guestSession;
    }

    /** The signed-in person. A widget visitor and a guest have no account of their own. */
    public function personId(): ?int
    {
        return $this->isWidget() || $this->isGuest() ? null : $this->user->getId();
    }

    /**
     * A widget visitor and a guest stream as a user they are not, so that
     * user's chats are not theirs: they write only into the chat their own
     * session opened.
     */
    public function mayWriteInto(int $chatId): bool
    {
        $session = $this->widgetSession ?? $this->guestSession;
        if (null === $session) {
            return true;
        }

        return null !== $session->getChatId() && $session->getChatId() === $chatId;
    }

    /**
     * A person attaches the files they own. A widget visitor streams as the
     * widget owner and attaches only what their own session uploaded. A guest
     * shares one processing user with every other guest, so ownership proves
     * nothing here: StreamAttachmentGate decides from the session's chat.
     */
    public function mayAttach(File $file): bool
    {
        if (null !== $this->guestSession) {
            return false;
        }

        if (null !== $this->widgetSession) {
            return null !== $this->widgetSession->getId() && $file->getUserSessionId() === $this->widgetSession->getId();
        }

        return $file->getUserId() === $this->user->getId();
    }

    /**
     * Provider dumps belong to an administrator: on their own turn, or while
     * they are impersonating this account. A widget visitor and a guest
     * stream as someone else, so the flag is ignored for them even when the
     * shared user is an admin.
     */
    public function seesProviderDiagnostics(): bool
    {
        if ($this->isWidget() || $this->isGuest()) {
            return false;
        }

        return $this->providerDiagnostics || $this->user->isAdmin();
    }

    /**
     * The channel recorded with usage: WIDGET, GUEST or WEB.
     */
    public function source(): string
    {
        return match (true) {
            $this->isWidget() => 'WIDGET',
            $this->isGuest() => 'GUEST',
            default => 'WEB',
        };
    }

    /**
     * Owner scope of the resumable run. Widget and guest turns run under a
     * shared user, so the user id alone would let one visitor replay
     * another's conversation — those scopes key on the session instead.
     */
    public function runOwnerKey(): string
    {
        if (null !== $this->widgetSession) {
            return ChatRunService::ownerKeyForWidget($this->widgetSession->getSessionId());
        }

        if (null !== $this->guestSession) {
            return ChatRunService::ownerKeyForGuest($this->guestSession->getSessionId());
        }

        return ChatRunService::ownerKeyForUser((int) $this->user->getId());
    }
}
