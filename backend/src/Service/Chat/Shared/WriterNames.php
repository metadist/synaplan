<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Project\ProjectOverviewBlock;

/**
 * The name of a person as the others in a chat see it, and as the model reads
 * it. Never the whole mail address, which is what an account without a name
 * is called elsewhere. One line without markup, because people choose their
 * names themselves.
 */
final readonly class WriterNames
{
    /** An account that no longer exists. For the model only: a screen says it in the reader's language. */
    private const GONE = 'Former member';

    public function __construct(private UserRepository $users)
    {
    }

    public static function of(User $user): string
    {
        foreach ([$user->getDisplayName(), $user->getMail()] as $name) {
            $name = ProjectOverviewBlock::name(explode('@', $name, 2)[0]);
            if ('' !== $name) {
                return $name;
            }
        }

        return self::GONE;
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, string> by user id
     */
    public function byId(array $userIds): array
    {
        $names = array_fill_keys($userIds, self::GONE);
        foreach ([] === $userIds ? [] : $this->users->findBy(['id' => array_values(array_unique($userIds))]) as $user) {
            $names[(int) $user->getId()] = self::of($user);
        }

        return $names;
    }

    /**
     * The messages with the name of their author in front, for a model that
     * reads a chat several people write in. Copies: the stored text stays
     * what the person wrote.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, Message> $messages
     *
     * @return array<TKey, Message>
     */
    public function inFront(array $messages): array
    {
        $authors = array_map(static fn (Message $message): ?int => $message->authorId(), $messages);
        $names = $this->byId(array_values(array_filter($authors, is_int(...))));
        foreach ($authors as $key => $author) {
            if (null !== $author) {
                $named = clone $messages[$key];
                $messages[$key] = $named->setText($names[$author].': '.$named->getText());
            }
        }

        return $messages;
    }
}
