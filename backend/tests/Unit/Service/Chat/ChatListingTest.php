<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\Chat\ChatListing;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\IamConfig;
use App\Service\Iam\ShareService;
use App\Service\Widget\WidgetSessionService;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

/**
 * The chat list of an account (#4146, moved out of the controller): every
 * chat or one page, each with a preview of the first question.
 */
final class ChatListingTest extends TestCase
{
    private const USER = 7;

    /** @var list<string> */
    private array $asked = [];

    private bool $sharing = false;

    public function testWithoutALimitEveryChatIsListedAsOnePage(): void
    {
        $chats = [
            $this->chat(15, 'Trip', ['OUT' => 'Hello!', 'IN' => '/pic a cat that is sitting on a very long wall']),
            $this->chat(16, null, []),
        ];

        $page = $this->listing($chats)->page($this->user(), false, 20, 40, false);

        self::assertSame(['findByUser'], $this->asked);
        self::assertSame(2, $page['total']);
        self::assertSame(0, $page['offset'], 'the offset of a request that asked for no page is not used');
        self::assertSame(2, $page['limit']);
        self::assertFalse($page['hasMore']);
        self::assertSame(['run-chat'], $page['activeRunChatIds']);
        self::assertSame('Trip', $page['chats'][0]['title']);
        self::assertSame('a cat that is sitting on a ver…', $page['chats'][0]['firstMessagePreview'], 'the tool command is not part of the preview, and 30 characters are');
        self::assertSame(['everyone' => false, 'people' => 0, 'groups' => []], $page['chats'][0]['shareSummary']);
        self::assertSame(3, $page['chats'][0]['messageCount'], 'the count of the widget session, where the chat has one');
        self::assertSame(['messageCount' => 3], $page['chats'][0]['widgetSession']);
        self::assertSame('New Chat', $page['chats'][1]['title']);
        self::assertNull($page['chats'][1]['firstMessagePreview']);
        self::assertNull($page['chats'][1]['widgetSession']);
        self::assertSame(0, $page['chats'][1]['messageCount']);
        self::assertSame(
            ['id', 'title', 'createdAt', 'updatedAt', 'messageCount', 'isShared', 'shareSummary', 'source', 'widgetSession', 'firstMessagePreview', 'pinned', 'pinnedAt', 'archived', 'tags'],
            array_keys($page['chats'][0]),
        );
    }

    public function testAPageKnowsWhetherMoreFollowAndHowTheChatsAreShared(): void
    {
        $this->sharing = true;

        $page = $this->listing([$this->chat(15, 'Trip', ['IN' => 'Short question'])], total: 45)->page($this->user(), true, 20, 20, null);

        self::assertSame(['findByUserPaginated', 'countByUser', 'summarizeConversations'], $this->asked);
        self::assertSame(45, $page['total']);
        self::assertSame(20, $page['offset']);
        self::assertSame(20, $page['limit']);
        self::assertTrue($page['hasMore'], '21 of 45 are read');
        self::assertSame('Short question', $page['chats'][0]['firstMessagePreview']);
        self::assertSame(['everyone' => true, 'people' => 2, 'groups' => ['sales']], $page['chats'][0]['shareSummary']);
    }

    /**
     * @param array<string, string> $messages direction => text, in order
     */
    private function chat(int $id, ?string $title, array $messages): Chat
    {
        $rows = [];
        foreach ($messages as $direction => $text) {
            $message = $this->createStub(Message::class);
            $message->method('getDirection')->willReturn($direction);
            $message->method('getText')->willReturn($text);
            $rows[] = $message;
        }
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn($id);
        $chat->method('getTitle')->willReturn($title);
        $chat->method('getMessages')->willReturn(new ArrayCollection($rows));
        $chat->method('getCreatedAt')->willReturn(new \DateTime('2026-12-24T10:00:00+00:00'));
        $chat->method('getUpdatedAt')->willReturn(new \DateTime('2026-12-25T10:00:00+00:00'));
        $chat->method('getTags')->willReturn([]);

        return $chat;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);

        return $user;
    }

    /**
     * @param list<Chat> $chats
     */
    private function listing(array $chats, int $total = 0): ChatListing
    {
        $repository = $this->createStub(ChatRepository::class);
        $repository->method('findByUser')->willReturnCallback(function () use ($chats): array {
            $this->asked[] = 'findByUser';

            return $chats;
        });
        $repository->method('findByUserPaginated')->willReturnCallback(function (int $userId, int $limit, int $offset, ?bool $archived) use ($chats): array {
            self::assertSame([self::USER, 20, 20, null], [$userId, $limit, $offset, $archived]);
            $this->asked[] = 'findByUserPaginated';

            return $chats;
        });
        $repository->method('countByUser')->willReturnCallback(function () use ($total): int {
            $this->asked[] = 'countByUser';

            return $total;
        });
        $widgets = $this->createStub(WidgetSessionService::class);
        $widgets->method('getSessionMapForChats')->willReturn([15 => ['messageCount' => 3]]);
        $iam = $this->createStub(IamConfig::class);
        $iam->method('isSharingEnabled')->willReturnCallback(fn (): bool => $this->sharing);
        $shares = $this->createStub(ShareService::class);
        $shares->method('summarizeConversations')->willReturnCallback(function (array $chatIds): array {
            self::assertSame([15], $chatIds);
            $this->asked[] = 'summarizeConversations';

            return ['15' => ['everyone' => true, 'people' => 2, 'groups' => ['sales']]];
        });
        $runs = $this->createStub(ChatRunService::class);
        $runs->method('activeChatIds')->willReturnCallback(static function (string $ownerKey): array {
            self::assertSame('user:'.self::USER, $ownerKey);

            return ['run-chat'];
        });

        return new ChatListing($repository, $widgets, $iam, $shares, $runs);
    }
}
