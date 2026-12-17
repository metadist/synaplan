<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Repository\ConfigRepository;
use App\Repository\UserRepository;

/**
 * Whether a web chat turn may run on the agent loop as a run.
 *
 * LOOP_ENABLED=1 forces it on and LOOP_ENABLED=0 forces it off. An empty
 * variable follows the LOOP.ENABLED row, which is on since
 * Version20261216150000. A missing row is off.
 *
 * Both have a third value, `admins`: on for accounts with the admin level,
 * off for everyone else. It is the stage before the loop is on for good
 * and goes away with the switch.
 */
final readonly class ChatLoopConfig
{
    public const GROUP = 'LOOP';
    public const ENABLED = 'ENABLED';

    private const ON = ['1', 'true', 'on', 'yes'];
    private const OFF = ['0', 'false', 'off', 'no'];
    private const ADMINS = ['admins', 'admin'];

    public function __construct(
        private ConfigRepository $configRepository,
        private string $envValue = '',
        private ?UserRepository $users = null,
    ) {
    }

    /**
     * The variable when it names a position, else the stored row. A value
     * that names none is off.
     */
    public function audience(): ChatLoopAudience
    {
        return $this->read($this->envValue)
            ?? $this->read((string) $this->configRepository->getValue(0, self::GROUP, self::ENABLED))
            ?? ChatLoopAudience::Off;
    }

    /**
     * Whether the loop is on for someone on this install. Whether it is on
     * for one person is {@see allows()}.
     */
    public function isEnabled(): bool
    {
        return ChatLoopAudience::Off !== $this->audience();
    }

    /**
     * Whether this account's turns may run on the loop. The account is read
     * only while the switch says "admins"; an unknown account is not an admin.
     */
    public function allows(?int $userId): bool
    {
        return match ($this->audience()) {
            ChatLoopAudience::Everyone => true,
            ChatLoopAudience::Admins => null !== $userId && true === $this->users?->find($userId)?->isAdmin(),
            ChatLoopAudience::Off => false,
        };
    }

    private function read(string $value): ?ChatLoopAudience
    {
        $value = strtolower(trim($value));
        if (\in_array($value, self::ADMINS, true)) {
            return ChatLoopAudience::Admins;
        }
        if (\in_array($value, self::ON, true)) {
            return ChatLoopAudience::Everyone;
        }

        return \in_array($value, self::OFF, true) ? ChatLoopAudience::Off : null;
    }
}
