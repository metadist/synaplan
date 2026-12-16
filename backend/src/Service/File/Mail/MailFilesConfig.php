<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

use App\Model\FileTypes;
use App\Repository\ConfigRepository;
use App\Service\Config\PositiveIntSetting;
use App\Service\Feature\FeatureFlagEnv;

/**
 * Mails as files (`FILES.MAIL_ENABLED`, 03 §20.3). Off: `.eml` and `.msg`
 * are refused like any unknown ending and nothing reads a mail.
 *
 * `FEATURE_FILES_MAIL_ENABLED` pins the switch like every other feature
 * flag ({@see FeatureFlagEnv}); a value that is not true or false is
 * ignored and the stored row decides.
 */
final readonly class MailFilesConfig
{
    public const GROUP = 'FILES';
    public const ENABLED = 'MAIL_ENABLED';

    public const LIMITS_GROUP = 'PROJECTS';
    public const MAX_ATTACHMENTS = 'MAIL_MAX_ATTACHMENTS';
    public const MAX_DEPTH = 'MAIL_MAX_DEPTH';

    public const DEFAULT_MAX_ATTACHMENTS = 25;
    public const DEFAULT_MAX_DEPTH = 2;

    /** Stored files for one uploaded mail and every mail inside it, together. */
    public const TREE_MAX_FILES = 100;

    /** A picture shown inside the text and smaller than this is a logo, not an attachment. */
    public const INLINE_PICTURE_MAX_BYTES = 10 * 1024;

    private const ON = ['1', 'true', 'on', 'yes'];

    public function __construct(
        private ConfigRepository $configRepository,
        private ?FeatureFlagEnv $featureFlagEnv = null,
    ) {
    }

    public static function isMailExtension(string $extension): bool
    {
        return FileTypes::isMail($extension);
    }

    public function isEnabled(): bool
    {
        $pinned = $this->featureFlagEnv?->forced(self::GROUP, self::ENABLED);
        if (null !== $pinned) {
            return $pinned;
        }

        $stored = $this->configRepository->getValue(0, self::GROUP, self::ENABLED);

        return null !== $stored && \in_array(strtolower(trim($stored)), self::ON, true);
    }

    public function maxAttachments(): int
    {
        return $this->lowered(self::MAX_ATTACHMENTS, self::DEFAULT_MAX_ATTACHMENTS);
    }

    public function maxDepth(): int
    {
        return $this->lowered(self::MAX_DEPTH, self::DEFAULT_MAX_DEPTH);
    }

    /**
     * The default is the hard cap: a setting may lower it, never raise it,
     * and anything not a positive number keeps it.
     */
    private function lowered(string $setting, int $cap): int
    {
        return min(PositiveIntSetting::read($this->configRepository, self::LIMITS_GROUP, $setting) ?? $cap, $cap);
    }
}
