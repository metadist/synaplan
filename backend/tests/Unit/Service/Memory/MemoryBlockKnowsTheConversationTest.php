<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Memory;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\ChatMemoryContextLoader;
use App\Service\Memory\UserMemoryService;
use App\Service\Message\Chat\ConversationHistoryRenderer;
use App\Service\ModelConfigService;
use App\Tests\Support\ProjectWallStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: inside a conversation the newer of a memory and a statement
 * counts. The memory block is told when the earlier messages of the turn
 * were written, so each memory can say where its last change falls.
 */
final class MemoryBlockKnowsTheConversationTest extends TestCase
{
    private const SAID = 1_800_000_000;

    public function testAMemoryChangedAfterTheEarlierMessagesSaysSo(): void
    {
        $context = $this->contextFor(self::SAID + 300, [
            $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.'),
            $this->said('OUT', self::SAID + 5, 'Notiert.'),
            // The older array form carries no time and is passed over.
            ['role' => 'user', 'content' => 'Und weiter?'],
        ]);

        self::assertStringContainsString('| newer than everything said here so far] favorite_color: Lieblingsfarbe ist Grün', $context);
    }

    public function testAMemoryOlderThanTheConversationCarriesNoMark(): void
    {
        $context = $this->contextFor(self::SAID - 86400, [
            $this->said('IN', self::SAID, 'Ich bin nach Hamburg gezogen.'),
            $this->said('OUT', self::SAID + 5, 'Alles klar.'),
        ]);

        self::assertStringContainsString('[ID: 9 | updated 2027-01-14] favorite_color: Lieblingsfarbe ist Grün', $context);
    }

    public function testACorrectionAfterTheChangeIsNamedAsNewer(): void
    {
        $context = $this->contextFor(self::SAID + 60, [
            $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.'),
            $this->said('OUT', self::SAID + 5, 'Notiert.'),
            $this->said('IN', self::SAID + 300, 'Korrektur: inzwischen ist es Blau.'),
            $this->said('OUT', self::SAID + 305, 'Alles klar.'),
        ]);

        self::assertStringContainsString("| newer than everything said here before the user's last message] favorite_color:", $context);
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $thread
     */
    private function contextFor(int $memoryChangedAt, array $thread): string
    {
        $memories = $this->createStub(UserMemoryService::class);
        $memories->method('isAvailable')->willReturn(true);
        $memories->method('searchRelevantMemories')->willReturn([
            ['id' => 9, 'key' => 'favorite_color', 'value' => 'Lieblingsfarbe ist Grün', 'updated' => $memoryChangedAt, 'score' => 0.9],
        ]);
        $feedback = $this->createStub(FeedbackConfigService::class);
        $feedback->method('getMaxChatMemories')->willReturn(5);
        $feedback->method('getMinChatMemoryScore')->willReturn(0.1);

        $loader = new ChatMemoryContextLoader(
            $memories,
            $this->createStub(ModelConfigService::class),
            $feedback,
            new KnowledgeContextFormatter(),
            $this->createStub(DigestSearchService::class),
            $this->createStub(MessageDigestConfig::class),
            $this->createStub(ConversationHistoryRenderer::class),
            new NullLogger(),
            ProjectWallStub::open(),
        );

        $question = new Message();
        $question->setUserId(1);
        $question->setChatId(12);
        $question->setText('Was ist meine Lieblingsfarbe?');
        $user = $this->createStub(User::class);
        $user->method('isMemoriesEnabled')->willReturn(true);

        return $loader->loadMemories($question, $user, [], ['intent' => 'chat'], null, static fn (): ?array => null, new PerfTimer(), $thread)['context'];
    }

    private function said(string $direction, int $at, string $text): Message
    {
        $message = new Message();
        $message->setDirection($direction);
        $message->setUnixTimestamp($at);
        $message->setText($text);

        return $message;
    }
}
