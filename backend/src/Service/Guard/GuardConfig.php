<?php

declare(strict_types=1);

namespace App\Service\Guard;

use App\Service\Config\LayeredConfigResolver;

/**
 * BCONFIG GUARD.*: one switch per channel (on unless an admin turns it off)
 * and the confidence a verdict needs before a message is held back.
 *
 * The confidence never drops below {@see MIN_ALLOWED_CONFIDENCE}: a mistyped
 * low value would otherwise hold back ordinary questions.
 */
final readonly class GuardConfig
{
    public const GROUP = 'GUARD';
    public const KEY_MIN_CONFIDENCE = 'MIN_CONFIDENCE';
    public const DEFAULT_MIN_CONFIDENCE = 80;
    public const MIN_ALLOWED_CONFIDENCE = 50;

    public function __construct(
        private LayeredConfigResolver $config,
    ) {
    }

    public function isEnabled(GuardChannel $channel): bool
    {
        return $this->config->resolveBool(null, self::GROUP, $channel->enabledSetting(), true);
    }

    public function minConfidence(): int
    {
        $value = $this->config->resolveInt(null, self::GROUP, self::KEY_MIN_CONFIDENCE, self::DEFAULT_MIN_CONFIDENCE);

        return max(self::MIN_ALLOWED_CONFIDENCE, min(100, $value));
    }
}
