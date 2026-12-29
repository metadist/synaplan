<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Message\AiResponseSanitizer;

/**
 * One page of a widget's sessions as its owner's inbox reads it: each
 * session with a preview of the last message that was really said, and the
 * counts by mode next to them.
 */
final readonly class WidgetSessionListing
{
    private const PREVIEW_CHARS = 100;

    public function __construct(
        private WidgetSessionRepository $sessionRepository,
        private MessageRepository $messageRepository,
    ) {
    }

    /**
     * @param array<string, mixed> $filters status, mode, from, to, sort, order, favorite
     *
     * @return array{success: true, sessions: list<array<string, mixed>>, pagination: array{total: int, limit: int, offset: int, hasMore: bool}, stats: mixed}
     */
    public function page(string $widgetId, int $limit, int $offset, array $filters): array
    {
        $result = $this->sessionRepository->findSessionsByWidget($widgetId, $limit, $offset, $filters);
        $modeStats = $this->sessionRepository->countSessionsByMode($widgetId);

        // The last message of each chat, for the preview.
        $chatIds = array_filter(array_map(static fn (WidgetSession $s): ?int => $s->getChatId(), $result['sessions']));
        $lastMessages = [] !== $chatIds ? $this->messageRepository->getLastMessageTextForChats($chatIds) : [];

        return [
            'success' => true,
            'sessions' => array_map(static fn (WidgetSession $session): array => self::row($session, $lastMessages), $result['sessions']),
            'pagination' => [
                'total' => $result['total'],
                'limit' => $limit,
                'offset' => $offset,
                'hasMore' => ($offset + $limit) < $result['total'],
            ],
            'stats' => $modeStats,
        ];
    }

    /** A session id as an inbox shows it: long ids keep their first eight and last four characters. */
    public static function displayId(string $sessionId): string
    {
        if (strlen($sessionId) <= 12) {
            return $sessionId;
        }

        return substr($sessionId, 0, 8).'...'.substr($sessionId, -4);
    }

    /**
     * @param array<array-key, array<string, mixed>> $lastMessages by chat id
     *
     * @return array<string, mixed>
     */
    private static function row(WidgetSession $session, array $lastMessages): array
    {
        $chatId = $session->getChatId();
        $lastMessagePreview = null;
        if ($chatId && isset($lastMessages[$chatId])) {
            $last = $lastMessages[$chatId];
            $lastMessagePreview = AiResponseSanitizer::preview($last['text'], self::PREVIEW_CHARS, $last['direction'], $last['provider']);
        }

        return [
            'id' => $session->getId(),
            'sessionId' => $session->getSessionId(),
            'sessionIdDisplay' => self::displayId($session->getSessionId()),
            'chatId' => $chatId,
            'messageCount' => $session->getMessageCount(),
            'fileCount' => $session->getFileCount(),
            'mode' => $session->getMode(),
            'humanOperatorId' => $session->getHumanOperatorId(),
            'lastMessage' => $session->getLastMessage(),
            'lastMessagePreview' => $lastMessagePreview,
            'lastHumanActivity' => $session->getLastHumanActivity(),
            'created' => $session->getCreated(),
            'expires' => $session->getExpires(),
            'isExpired' => $session->isExpired(),
            'isFavorite' => $session->isFavorite(),
            'country' => $session->getCountry(),
            'title' => $session->getTitle(),
            'customFieldValues' => $session->getCustomFieldValues(),
        ];
    }
}
