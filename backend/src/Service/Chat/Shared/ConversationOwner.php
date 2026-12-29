<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Whose chat it is, for a person who opens it. Where people write together
 * the owner has the name the others see on their messages, and never their
 * mail address.
 */
final readonly class ConversationOwner
{
    public function __construct(
        private UserRepository $users,
        private WritableChats $writable,
    ) {
    }

    /**
     * @return array{id: int, name: string}
     */
    public function of(Chat $chat): array
    {
        $owner = $this->users->find($chat->getUserId());
        $name = '';
        if ($owner instanceof User) {
            $name = $this->writable->isOnFor($chat) ? WriterNames::of($owner) : self::storedName($owner);
        }

        return ['id' => $chat->getUserId(), 'name' => $name];
    }

    private static function storedName(User $owner): string
    {
        $details = $owner->getUserDetails();
        foreach (['full_name', 'first_name'] as $key) {
            $value = $details[$key] ?? null;
            if (\is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }

        return (string) $owner->getMail();
    }
}
