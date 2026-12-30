<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\GroupMemberRepository;
use App\Repository\SharedChatRepository;
use App\Repository\ShareRepository;
use App\Repository\UserRepository;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Project\Sharing\ProjectSharedChats;

/**
 * The people of a chat, for the names and pictures beside its messages: the
 * owner, everybody who may write in it now, and everybody who wrote in it
 * before. Who may only view the chat sees the people behind the messages, not
 * who else has access.
 */
final readonly class ChatMembers
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_MEMBER = 'member';
    /** Wrote in the chat and may no longer. */
    public const ROLE_FORMER = 'former';

    /** How many colours the pictures of people take turns in (`frontend` holds the tokens). */
    private const COLORS = 8;

    public function __construct(
        private ChatRepository $chats,
        private ChatWriters $writers,
        private WritableChats $writable,
        private SharedChatRepository $wrote,
        private ShareRepository $shares,
        private GroupMemberRepository $groups,
        private UserRepository $users,
        private ProjectSharedChats $projectChats,
    ) {
    }

    /**
     * An account that was deleted is not among them: whoever finds no person
     * for an author says so in the reader's own language.
     *
     * @return list<array{userId: int, name: string, initials: string, colorIndex: int, role: string}>|null null when there is no such chat for this reader
     */
    public function of(User $reader, int $chatId): ?array
    {
        $chat = $this->chats->find($chatId);
        $level = $chat instanceof Chat && $this->writable->isOnFor($chat) ? $this->writers->levelOf($reader, $chat) : null;
        if (!$chat instanceof Chat || null === $level) {
            return null;
        }

        $wrote = $this->wrote->otherWriters($chatId);
        $members = $this->mayWrite($chat);
        $members = $level->implies(Permission::Edit) ? $members : array_intersect($members, $wrote);
        // The first role of a person counts.
        $roles = [$chat->getUserId() => self::ROLE_OWNER]
            + array_fill_keys($members, self::ROLE_MEMBER)
            + array_fill_keys($wrote, self::ROLE_FORMER);

        $names = [];
        foreach ($this->users->findBy(['id' => array_keys($roles)]) as $user) {
            $names[(int) $user->getId()] = WriterNames::of($user);
        }
        $people = [];
        foreach (array_intersect_key($roles, $names) as $userId => $role) {
            $people[] = [
                'userId' => $userId,
                'name' => $names[$userId],
                'initials' => self::initials($names[$userId]),
                'colorIndex' => $userId % self::COLORS,
                'role' => $role,
            ];
        }

        return $people;
    }

    /**
     * Everybody but this person who may write in the chat now: its owner and
     * whoever has "Can write", but no account that is switched off. Who only
     * reads the chat is not among them. This is what makes a chat one of
     * several people for the AI ({@see TalkAmongPeople}).
     *
     * @return array<int, string> their names as the chat shows them, by user id
     */
    public function othersWhoMayWrite(Chat $chat, int $personId): array
    {
        $people = $this->mayWrite($chat);
        // Nobody else was let in: the chat of its owner, whoever else wrote there once.
        if ([] === $people) {
            return [];
        }
        $others = array_diff([$chat->getUserId(), ...$people], [$personId]);
        $names = [];
        foreach ([] === $others ? [] : $this->users->findBy(['id' => array_values(array_unique($others))]) as $user) {
            if ($user->isActive()) {
                $names[(int) $user->getId()] = WriterNames::of($user);
            }
        }

        return $names;
    }

    /**
     * @return list<int> everybody with "Can write", by themselves, through a group or through the project
     */
    private function mayWrite(Chat $chat): array
    {
        if (!$this->writable->accepts($chat)) {
            return [];
        }
        $people = $this->projectChats->othersIn($chat);
        $groups = [];
        foreach ($this->shares->findForResource(ConversationKind::KEY, (string) $chat->getId()) as $share) {
            if (true !== Permission::tryFrom($share->getPermission())?->implies(Permission::Edit)) {
                continue;
            }
            match ($share->getSubjectType()) {
                Share::SUBJECT_USER => $people[] = $share->getSubjectId(),
                Share::SUBJECT_GROUP => $groups[] = $share->getSubjectId(),
                default => null,
            };
        }
        foreach ($this->groups->findByGroupIds($groups) as $member) {
            $people[] = $member->getUserId();
        }
        $people = array_unique($people);
        sort($people);

        return $people;
    }

    /** The first letters of the first and the last word. */
    private static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', $name, -1, \PREG_SPLIT_NO_EMPTY) ?: [$name];
        $letters = mb_substr($words[0], 0, 1);
        if (\count($words) > 1) {
            $letters .= mb_substr($words[array_key_last($words)], 0, 1);
        }

        return mb_strtoupper($letters);
    }
}
