<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\AI\Messages\AnthropicContentText;
use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\IamConfig;
use App\Service\Iam\ShareService;
use App\Service\Widget\WidgetSessionService;

/**
 * The chats of an account as the chat list reads them: every chat, or one
 * page of them, each with a preview of its first question, its widget
 * session and how it is shared.
 */
final readonly class ChatListing
{
    private const PREVIEW_CHARS = 30;

    private const NOT_SHARED = ['everyone' => false, 'people' => 0, 'groups' => []];

    public function __construct(
        private ChatRepository $chatRepository,
        private WidgetSessionService $widgetSessionService,
        private IamConfig $iamConfig,
        private ShareService $shareService,
        private ChatRunService $chatRunService,
    ) {
    }

    /**
     * Pagination is opt-in. Chat switching still asks for the full list;
     * the desktop chat menu and the mobile history drawer ask for a page
     * and append the next one.
     *
     * @param bool      $paginate whether the caller asked for a page
     * @param bool|null $archived archived chats only, the others only, or null for all
     *
     * @return array{success: true, chats: list<array<string, mixed>>, total: int, offset: int, limit: int, hasMore: bool, activeRunChatIds: mixed}
     */
    public function page(User $user, bool $paginate, int $limit, int $offset, ?bool $archived): array
    {
        if ($paginate) {
            $chats = $this->chatRepository->findByUserPaginated($user->getId(), $limit, $offset, $archived);
            $total = $this->chatRepository->countByUser($user->getId(), $archived);
        } else {
            $chats = $this->chatRepository->findByUser($user->getId(), $archived);
            $total = count($chats);
        }

        $chatIds = array_map(static fn (Chat $chat): ?int => $chat->getId(), $chats);
        $sessionMap = $this->widgetSessionService->getSessionMapForChats($chatIds);
        $shareSummaries = $this->iamConfig->isSharingEnabled((int) $user->getId())
            ? $this->shareService->summarizeConversations(array_values(array_filter(
                array_map(static fn (Chat $chat): int => (int) $chat->getId(), $chats),
            )))
            : [];

        $result = array_map(static fn (Chat $chat): array => self::row($chat, $sessionMap, $shareSummaries), $chats);

        return [
            'success' => true,
            'chats' => $result,
            'total' => $total,
            'offset' => $paginate ? $offset : 0,
            'limit' => $paginate ? $limit : count($result),
            'hasMore' => $paginate ? ($offset + count($result)) < $total : false,
            // Turns keep generating after their client disconnects, so a user
            // who left a chat mid-answer gets a visible "still working" marker
            // instead of having to guess whether anything is happening.
            'activeRunChatIds' => $this->chatRunService->activeChatIds(
                ChatRunService::ownerKeyForUser((int) $user->getId()),
            ),
        ];
    }

    /**
     * @param array<array-key, mixed> $sessionMap     widget session by chat id
     * @param array<array-key, mixed> $shareSummaries share summary by chat id
     *
     * @return array<string, mixed>
     */
    private static function row(Chat $chat, array $sessionMap, array $shareSummaries): array
    {
        return [
            'id' => $chat->getId(),
            'title' => $chat->getTitle() ?? 'New Chat',
            'createdAt' => $chat->getCreatedAt()->format('c'),
            'updatedAt' => $chat->getUpdatedAt()->format('c'),
            'messageCount' => $sessionMap[$chat->getId()]['messageCount'] ?? $chat->getMessages()->count(),
            'isShared' => $chat->isPublic(),
            'shareSummary' => $shareSummaries[(string) $chat->getId()] ?? self::NOT_SHARED,
            'source' => $chat->getSource(),
            'widgetSession' => $sessionMap[$chat->getId()] ?? null,
            'firstMessagePreview' => self::firstQuestion($chat),
            'pinned' => $chat->isPinned(),
            'pinnedAt' => $chat->getPinnedAt()?->format('c'),
            'archived' => $chat->isArchived(),
            'tags' => $chat->getTags(),
        ];
    }

    /**
     * The first thing the person asked, cut to a preview. Direction 'IN' is
     * a user message. Tool commands (/pic, /vid, …) stay in the stored text
     * for routing; the raw prefix must never leak into the preview, only
     * what the person asked for.
     */
    private static function firstQuestion(Chat $chat): ?string
    {
        foreach ($chat->getMessages() as $message) {
            if ('IN' !== $message->getDirection()) {
                continue;
            }
            $content = AnthropicContentText::humanText(PastedContentText::strip(
                self::withoutToolCommand($message->getText() ?? ''),
            ));
            if ('' === trim($content)) {
                continue;
            }

            return mb_strlen($content) > self::PREVIEW_CHARS
                ? mb_substr($content, 0, self::PREVIEW_CHARS).'…'
                : $content;
        }

        return null;
    }

    private static function withoutToolCommand(string $text): string
    {
        return preg_replace('/^\/(?:pic|vid|audio|tts|image|video|search|help)\s*/i', '', $text) ?? $text;
    }
}
