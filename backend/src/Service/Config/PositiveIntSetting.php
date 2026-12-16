<?php

declare(strict_types=1);

namespace App\Service\Config;

use App\Repository\ConfigRepository;

/**
 * A limit stored in BCONFIG as a whole number of at least 1.
 *
 * The first source that holds such a number decides: the
 * `CONFIG_<GROUP>_<SETTING>` variable, then the stored row of the
 * installation. A variable that holds anything else (a word, zero, a
 * fraction) is passed over, so a typo in an env file never replaces the
 * limit an administrator stored.
 */
final readonly class PositiveIntSetting
{
    private const INSTALLATION_OWNER = 0;

    private function __construct()
    {
    }

    /**
     * Null when neither the variable nor the stored row holds a whole number of at least 1.
     */
    public static function read(ConfigRepository $configRepository, string $group, string $setting): ?int
    {
        $value = self::parse($configRepository->getValue(self::INSTALLATION_OWNER, $group, $setting));
        if (null !== $value || null === $configRepository->pinned($group, $setting)) {
            return $value;
        }

        // The variable is set and unreadable: the stored row decides.
        return self::parse(
            $configRepository->findByOwnerGroupAndSetting(self::INSTALLATION_OWNER, $group, $setting)?->getValue(),
        );
    }

    private static function parse(?string $raw): ?int
    {
        $raw = trim((string) $raw);
        if (!ctype_digit($raw) || \strlen($raw) > 9) {
            return null;
        }

        $value = (int) $raw;

        return $value > 0 ? $value : null;
    }
}
