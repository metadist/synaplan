<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\ModerationBlock;
use App\Repository\ConfigRepository;
use App\Repository\ModerationBlockRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Moderation\ContentBlockedException;

/**
 * Group policy switches for taking a chat out of Synaplan and for sharing it,
 * plus the moderation block: a chat an operator removed from sharing after a
 * report is never shared again until the block is lifted.
 *
 * Missing rows stay allowed: existing installs keep export and share until an
 * admin turns the switch off.
 */
final readonly class ChatActionPolicy
{
    public const GROUP = 'CHAT';
    public const EXPORT = 'EXPORT_ENABLED';
    public const SHARE = 'SHARE_ENABLED';

    public function __construct(
        private ConfigRepository $configRepository,
        private ModerationBlockRepository $moderationBlocks,
        private ?LayeredConfigResolver $layeredConfigResolver = null,
    ) {
    }

    public function canExport(?int $userId): bool
    {
        return $this->flag(self::EXPORT, $userId);
    }

    public function canShare(?int $userId): bool
    {
        return $this->flag(self::SHARE, $userId);
    }

    /**
     * Why this person may not make this chat public, as the JSON error body,
     * or null when they may.
     *
     * @return array{error: string, message?: string}|null
     */
    public function shareRefusal(?int $userId, Chat $chat): ?array
    {
        if (!$this->canShare($userId)) {
            return ['error' => 'Sharing chats is turned off for your account'];
        }
        if ($this->isShareBlocked($chat)) {
            return ['error' => ContentBlockedException::CODE, 'message' => ContentBlockedException::CHAT_MESSAGE];
        }

        return null;
    }

    /** Whether an operator removed this chat from sharing after a report. */
    public function isShareBlocked(Chat $chat): bool
    {
        return $this->moderationBlocks->isBlocked(ModerationBlock::CONTENT_TYPE_CHAT, (int) $chat->getId());
    }

    private function flag(string $setting, ?int $userId): bool
    {
        if (null !== $this->layeredConfigResolver) {
            return $this->layeredConfigResolver->resolveBool($userId, self::GROUP, $setting, true);
        }
        $raw = $this->configRepository->getValue(0, self::GROUP, $setting);
        if (null === $raw) {
            return true;
        }

        return filter_var($raw, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? true;
    }
}
