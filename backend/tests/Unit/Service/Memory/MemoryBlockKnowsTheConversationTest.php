<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Memory;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatBeginQuery;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\ChatMemoryContextLoader;
use App\Service\Memory\ConversationTimes;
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

    public function testAFailedTurnIsNotCountedBecauseThePromptLeavesItOut(): void
    {
        $failed = $this->said('IN', self::SAID + 300, 'Welche Farbe mag ich?');
        $failed->setTopic(Message::FAILED_TOPIC);
        $error = $this->said('OUT', self::SAID + 305, 'Das hat nicht geklappt.');
        $error->setTopic(Message::FAILED_TOPIC);

        $context = $this->contextFor(self::SAID + 60, [
            $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.'),
            $this->said('OUT', self::SAID + 5, 'Notiert.'),
            $failed,
            $error,
        ]);

        // The user's last message the model sees is the one about Teal, and it is older than the change.
        self::assertStringContainsString('| newer than everything said here so far] favorite_color:', $context);
    }

    public function testAFailedTurnBeforeTheChangeDoesNotCountAsSaid(): void
    {
        $failed = $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.');
        $failed->setTopic(Message::FAILED_TOPIC);

        $context = $this->contextFor(self::SAID + 60, [
            $failed,
            $this->said('IN', self::SAID + 300, 'Ich mag inzwischen Blau.'),
            $this->said('OUT', self::SAID + 305, 'Alles klar.'),
        ]);

        self::assertStringContainsString('[ID: 9 | updated 2027-01-15] favorite_color:', $context);
    }

    /**
     * "Continue response": the memories are searched with the question the
     * answer goes on with. That question is in the thread and the prompt
     * replays it, so a correction in it stays newer than the memory.
     */
    public function testTheQuestionOfAContinuedAnswerCountsAsAnEarlierMessage(): void
    {
        $question = $this->said('IN', self::SAID + 300, 'Korrektur: inzwischen ist es Blau. Schreib mir ein langes Gedicht darüber.');
        $question->setUserId(1);
        $question->setChatId(12);

        $context = $this->contextFor(self::SAID + 60, [
            $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.'),
            $this->said('OUT', self::SAID + 5, 'Notiert.'),
            $question,
            $this->said('OUT', self::SAID + 305, 'Blau, so weit das Auge'),
        ], asked: $question);

        self::assertStringContainsString("| newer than everything said here before the user's last message] favorite_color:", $context);
    }

    public function testAnIncognitoChatHasNoTimesToGoBy(): void
    {
        // The history comes with the request and gets made-up times just before "now".
        $context = $this->contextFor(time() - 2, [
            $this->said('IN', time() - 3, 'Meine Lieblingsfarbe ist Teal.'),
            $this->said('OUT', time() - 2, 'Notiert.'),
        ], ['incognito' => true]);

        self::assertStringNotContainsString('newer than everything', self::memoryLines($context));
    }

    public function testAMemoryChangedSinceTheConversationBeganWinsOverItsSummary(): void
    {
        // The statement about Teal is only in the summary; every replayed message is newer than the change.
        $context = $this->contextFor(self::SAID + 60, [
            $this->said('IN', self::SAID + 300, 'Wie wird das Wetter?'),
            $this->said('OUT', self::SAID + 305, 'Sonnig.'),
            $this->said('IN', self::SAID + 400, 'Danke.'),
            $this->said('OUT', self::SAID + 405, 'Gern.'),
        ], ['conversation_summary' => 'The user said their favourite colour is teal.'], chatBegan: self::SAID);

        self::assertStringContainsString("| newer than everything said here before the user's last 2 messages] favorite_color:", $context);
        self::assertStringContainsString(KnowledgeContextFormatter::SUMMARY_IS_OLDER_RULE, $context);
    }

    public function testAMemoryOlderThanTheWholeConversationDoesNotWinOverItsSummary(): void
    {
        $context = $this->contextFor(self::SAID - 86400, [
            $this->said('IN', self::SAID + 300, 'Wie wird das Wetter?'),
            $this->said('OUT', self::SAID + 305, 'Sonnig.'),
        ], ['conversation_summary' => 'The user said they moved to Hamburg.'], chatBegan: self::SAID);

        self::assertStringContainsString('[ID: 9 | updated 2027-01-14] favorite_color:', $context);
        self::assertStringNotContainsString(KnowledgeContextFormatter::SUMMARY_IS_OLDER_RULE, $context);
    }

    public function testWithoutASummaryTheChatsBeginningIsNotLookedUp(): void
    {
        $chatBegin = $this->createMock(ChatBeginQuery::class);
        $chatBegin->expects(self::never())->method('firstMessageTime');

        $this->contextFor(self::SAID + 300, [
            $this->said('IN', self::SAID, 'Meine Lieblingsfarbe ist Teal.'),
        ], [], $chatBegin);
    }

    /** The lines of the memory list, without the rule that names the marks. */
    private static function memoryLines(string $context): string
    {
        return strstr($context, "\n\n".KnowledgeContextFormatter::MEMORIES_ARE_CURRENT_RULE, true) ?: $context;
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $thread
     * @param array<string, mixed>                                     $options
     */
    private function contextFor(int $memoryChangedAt, array $thread, array $options = [], ?ChatBeginQuery $chatBegin = null, ?int $chatBegan = null, ?Message $asked = null): string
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
            new ConversationTimes($this->failedTurnsKnown(), $chatBegin ?? $this->chatBegin($chatBegan)),
        );

        $question = $asked;
        if (null === $question) {
            $question = new Message();
            $question->setUserId(1);
            $question->setChatId(12);
            $question->setText('Was ist meine Lieblingsfarbe?');
        }
        $user = $this->createStub(User::class);
        $user->method('isMemoriesEnabled')->willReturn(true);

        return $loader->loadMemories($question, $user, $options, ['intent' => 'chat'], null, static fn (): ?array => null, new PerfTimer(), $thread)['context'];
    }

    /** The one rule of the renderer this test needs: which turn the prompt leaves out. */
    private function failedTurnsKnown(): ConversationHistoryRenderer
    {
        $history = $this->createStub(ConversationHistoryRenderer::class);
        $history->method('isFailedTurn')->willReturnCallback(static fn (Message $said): bool => Message::FAILED_TOPIC === $said->getTopic());

        return $history;
    }

    private function chatBegin(?int $began): ChatBeginQuery
    {
        $chatBegin = $this->createStub(ChatBeginQuery::class);
        $chatBegin->method('firstMessageTime')->willReturn($began);

        return $chatBegin;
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
