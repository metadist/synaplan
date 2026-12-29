<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;

/**
 * What the first call of a loop turn may use: a chat the person may write in
 * and its project, or for an incognito turn the tab's incognito session, which
 * must belong to the person, and the turn's "Use saved memories and knowledge".
 */
final readonly class ChatLoopScopes
{
    public function __construct(
        private UserRepository $users,
        private ProjectChatScope $projects,
        private IncognitoSessions $incognito,
        private ChatWriters $writers,
        private SharedChats $shared,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @param int|null             $window  the answering model's context window in tokens; null when the catalog has none
     */
    public function forTurn(Message $message, ?User $user, array $options, ?int $window = null): ?ChatRunScope
    {
        $user ??= $this->users->find(Message::personOf($message));
        if (!$user instanceof User || !$user->isActive()) {
            return null;
        }
        if (!empty($options['incognito'])) {
            $session = $options[ChatLoopGate::INCOGNITO_SESSION] ?? null;
            if (!\is_string($session) || null !== $message->getChat() || !$this->incognito->keepAlive((int) $user->getId(), $session)) {
                return null;
            }

            // The files the person attached belong to the session from now on: the run reads them, the leave deletes them.
            foreach ($message->getFiles() as $file) {
                if ($file->isEphemeral() && $file->getUserId() === $user->getId()) {
                    $this->incognito->addFile($session, (int) $file->getId());
                }
            }

            return ChatRunScope::incognito($user, $session, $this->incognito->files($session), ChatRunIncognitoTools::savedContextOn($options));
        }
        $chat = $message->getChat();
        if (!$chat instanceof Chat || !$this->writers->allows($user, $chat)) {
            return null;
        }

        $project = $this->projects->forChat($chat, $message->getMeta(ProjectZone::TURN_META))?->within($window);

        return new ChatRunScope($user, $chat, $project, shared: $this->shared->counts($chat));
    }
}
