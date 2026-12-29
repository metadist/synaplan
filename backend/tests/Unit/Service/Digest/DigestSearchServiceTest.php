<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Digest;

use App\Entity\Message;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\GoneMemoryQuotes;
use App\Service\Digest\MessageDigestConfig;
use App\Service\VectorSearch\QdrantClientInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DigestSearchServiceTest extends TestCase
{
    private const USER_ID = 7;
    private const NOW = 1_760_000_000;

    private QdrantClientInterface&MockObject $qdrantClient;
    private MessageRepository&MockObject $messageRepository;
    private MessageDigestRepository&MockObject $digestRepository;
    private MessageDigestConfig&MockObject $config;
    private OtherChatTailRepository&MockObject $otherChatTail;
    private DigestSearchService $service;

    /** @var list<int>|null null means every candidate id is an active row */
    private ?array $confirmedIds = null;

    protected function setUp(): void
    {
        $this->qdrantClient = $this->createMock(QdrantClientInterface::class);
        $this->messageRepository = $this->createMock(MessageRepository::class);
        $this->digestRepository = $this->createMock(MessageDigestRepository::class);
        $this->digestRepository->method('findActiveMatches')->willReturnCallback(
            function (int $userId, array $messageIds, array $digestIds): array {
                if (null === $this->confirmedIds) {
                    return [
                        'message_ids' => array_values(array_map(intval(...), $messageIds)),
                        'digest_ids' => array_values(array_map(intval(...), $digestIds)),
                    ];
                }

                $allowed = array_fill_keys($this->confirmedIds, true);

                return [
                    'message_ids' => array_values(array_filter(
                        array_map(intval(...), $messageIds),
                        static fn (int $id): bool => isset($allowed[$id]),
                    )),
                    'digest_ids' => array_values(array_filter(
                        array_map(intval(...), $digestIds),
                        static fn (int $id): bool => isset($allowed[$id]),
                    )),
                ];
            },
        );
        $this->config = $this->createMock(MessageDigestConfig::class);
        $this->otherChatTail = $this->createMock(OtherChatTailRepository::class);

        $this->config->method('getTopK')->willReturn(5);
        $this->config->method('getMinScore')->willReturn(0.5);
        $this->config->method('getRecencyHalfLifeDays')->willReturn(180);
        $this->config->method('getPullTopN')->willReturn(2);
        $this->config->method('getPullMinScore')->willReturn(0.6);

        $this->service = new DigestSearchService(
            $this->qdrantClient,
            $this->messageRepository,
            $this->digestRepository,
            $this->config,
            new NullLogger(),
            $this->otherChatTail,
        );
    }

    public function testEmptyQueryVectorReturnsNoHitsWithoutSearching(): void
    {
        $this->qdrantClient->expects($this->never())->method('searchDigests');

        self::assertSame([], $this->service->search(self::USER_ID, []));
    }

    public function testReturnsHitsWithTitlesAndScores(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1234, 42, 'office rent letter about the increase', 0.9, self::NOW - 86400),
        ]);
        $this->messageRepository->method('find')->willReturn(
            $this->message(1234, self::USER_ID, 'Letter text about the rent increase.')
        );

        $hits = $this->service->search(self::USER_ID, [0.1, 0.2], now: self::NOW);

        self::assertCount(1, $hits);
        self::assertSame(1234, $hits[0]['message_id']);
        self::assertSame('office rent letter about the increase', $hits[0]['title']);
        self::assertSame('Letter text about the rent increase.', $hits[0]['excerpt']);
    }

    public function testRecencyDecayReordersAnOldSlightlyBetterHit(): void
    {
        // Old hit scores 0.80 raw but is one full half-life old (-> 0.40
        // effective); the fresh 0.70 hit must win.
        $halfLife = 180 * 86400;
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'old but slightly better', 0.80, self::NOW - $halfLife),
            $this->qdrantHit(2, 11, 'fresh and nearly as good', 0.70, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame([2, 1], array_column($hits, 'message_id'));
        self::assertEqualsWithDelta(0.40, $hits[1]['effective_score'], 0.001);
    }

    public function testDropsHitsWhoseRowIsInactiveOrMissing(): void
    {
        $this->confirmedIds = [2];
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'row is inactive or missing', 0.9, self::NOW),
            $this->qdrantHit(2, 11, 'row is active', 0.8, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame([2], array_column($hits, 'message_id'));
    }

    public function testReturnsOlderSameChatHitsAndDropsTheVerbatimWindow(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 99, 'older key message in this chat', 0.95, self::NOW - 86400),
            $this->qdrantHit(2, 99, 'already in the prompt window', 0.9, self::NOW),
            $this->qdrantHit(3, 11, 'from another chat', 0.8, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], excludeMessageIds: [2], now: self::NOW);

        self::assertSame([1, 3], array_column($hits, 'message_id'));
    }

    public function testConfirmsAHitByDigestIdWhenTheMessageRowIsNotTheMatch(): void
    {
        $this->confirmedIds = [50];
        $this->qdrantClient->method('searchDigests')->willReturn([
            [
                'id' => 'dig_7_50',
                'score' => 0.9,
                'payload' => [
                    'message_id' => 9,
                    'chat_id' => 3,
                    'title' => 'confirmed via digest id',
                    'channel' => 'web',
                    'source_date' => self::NOW,
                    'digest_id' => 50,
                ],
            ],
        ]);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame([9], array_column($hits, 'message_id'));
    }

    public function testCapsResultsAtTopK(): void
    {
        $rawHits = [];
        for ($i = 1; $i <= 10; ++$i) {
            $rawHits[] = $this->qdrantHit($i, 10 + $i, "digest $i", 1.0 - $i * 0.01, self::NOW);
        }
        $this->qdrantClient->method('searchDigests')->willReturn($rawHits);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertCount(5, $hits);
        self::assertSame([1, 2, 3, 4, 5], array_column($hits, 'message_id'));
    }

    public function testPullsExcerptsOnlyForTopNAboveMinScore(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'first', 0.9, self::NOW),
            $this->qdrantHit(2, 11, 'second', 0.8, self::NOW),
            $this->qdrantHit(3, 12, 'third above pull threshold but budget spent', 0.7, self::NOW),
            $this->qdrantHit(4, 13, 'below pull threshold', 0.55, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturnCallback(
            fn (int $id): Message => $this->message($id, self::USER_ID, "text of message $id")
        );

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame('text of message 1', $hits[0]['excerpt']);
        self::assertSame('text of message 2', $hits[1]['excerpt']);
        self::assertNull($hits[2]['excerpt']);
        self::assertNull($hits[3]['excerpt']);
    }

    public function testNeverPullsAForeignUsersMessage(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'points at someone elses message', 0.9, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(
            $this->message(1, self::USER_ID + 1, 'secret text of another user')
        );

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertCount(1, $hits);
        self::assertNull($hits[0]['excerpt']);
    }

    public function testLongExcerptIsClipped(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'long document', 0.9, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(
            $this->message(1, self::USER_ID, str_repeat('a', 5000))
        );

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertNotNull($hits[0]['excerpt']);
        self::assertSame(1501, mb_strlen($hits[0]['excerpt']));
        self::assertStringEndsWith('…', $hits[0]['excerpt']);
    }

    public function testEffectiveScoreHalvesPerHalfLifeAndToleratesZeroHalfLife(): void
    {
        self::assertEqualsWithDelta(0.8, DigestSearchService::effectiveScore(0.8, 0, 100), 1e-9);
        self::assertEqualsWithDelta(0.4, DigestSearchService::effectiveScore(0.8, 100, 100), 1e-9);
        self::assertEqualsWithDelta(0.2, DigestSearchService::effectiveScore(0.8, 200, 100), 1e-9);
        self::assertEqualsWithDelta(0.8, DigestSearchService::effectiveScore(0.8, 500, 0), 1e-9);
    }

    public function testQdrantOutageReturnsEmptyInsteadOfThrowing(): void
    {
        $this->qdrantClient->method('searchDigests')
            ->willThrowException(new \RuntimeException('qdrant down'));

        self::assertSame([], $this->service->search(self::USER_ID, [0.1], now: self::NOW));
    }

    public function testSkipsMalformedPayloads(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            ['score' => 0.9, 'payload' => ['message_id' => 0, 'title' => 'no message id']],
            ['score' => 0.9, 'payload' => ['message_id' => 5, 'title' => '   ']],
            $this->qdrantHit(6, 10, 'valid', 0.8, self::NOW),
        ]);
        $this->messageRepository->method('find')->willReturn(null);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame([6], array_column($hits, 'message_id'));
    }

    public function testRecentOtherChatTailMapsMessagesAndSkipsWhenNoOtherChat(): void
    {
        self::assertSame([], $this->service->recentOtherChatTail(self::USER_ID, null));
        self::assertSame([], $this->service->recentOtherChatTail(self::USER_ID, 0));

        $other = $this->message(88, self::USER_ID, 'I just said this in the other window');
        $other->setChatId(12);
        $other->setProviderIndex('WEB');
        $other->setUnixTimestamp(self::NOW);
        $this->otherChatTail->method('findRecentOtherChatTail')->willReturn([$other]);

        $tail = $this->service->recentOtherChatTail(self::USER_ID, 55);

        self::assertCount(1, $tail);
        self::assertSame(88, $tail[0]['message_id']);
        self::assertSame(12, $tail[0]['chat_id']);
        self::assertSame('I just said this in the other window', $tail[0]['title']);
        self::assertSame('I just said this in the other window', $tail[0]['excerpt']);
    }

    /**
     * #3527: an older answer is quoted without its citations. The memory
     * behind one may be gone, and its id is not for the model to copy.
     */
    public function testAQuotedAnswerLosesItsCitations(): void
    {
        $answer = $this->message(90, self::USER_ID, 'Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527] Siehe [Message:55].');
        $answer->setDirection('OUT');
        $answer->setChatId(12);
        $answer->setProviderIndex('WEB');
        $answer->setUnixTimestamp(self::NOW);
        $this->otherChatTail->method('findRecentOtherChatTail')->willReturn([$answer]);

        $tail = $this->service->recentOtherChatTail(self::USER_ID, 55);

        self::assertSame('Deine Lieblingsfarbe ist Teal. Siehe.', $tail[0]['title']);
        self::assertSame('Deine Lieblingsfarbe ist Teal. Siehe.', $tail[0]['excerpt']);
    }

    /**
     * #3527: an answer that was written from a memory the account deleted
     * since still states its value, and no memory is left to correct it.
     * Its digest is no hit any more.
     */
    public function testTheDigestOfAnAnswerWrittenFromADeletedMemoryIsNoHit(): void
    {
        $this->otherChatTail->method('findWrittenFromMemories')->willReturn([
            $this->message(31, self::USER_ID, 'Deine Lieblingsfarbe ist Teal [Memory:1796649562357527].'),
            $this->message(32, self::USER_ID, 'Du trinkst gern Tee [Memory:4242].'),
        ]);
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(31, 12, 'Lieblingsfarbe ist Teal', 0.9, self::NOW - 60),
            $this->qdrantHit(32, 12, 'Trinkt gern Tee', 0.8, self::NOW - 60),
            $this->qdrantHit(33, 12, 'Wohnt in Köln', 0.7, self::NOW - 60),
        ]);

        $hits = $this->serviceThatKnowsTheMemories([4242])->search(self::USER_ID, [0.1, 0.2], [], self::NOW);

        self::assertSame([32, 33], array_column($hits, 'message_id'));
    }

    public function testTheTailLeavesOutAnAnswerWrittenFromADeletedMemory(): void
    {
        $question = $this->message(40, self::USER_ID, 'Welche Farbe mag ich?');
        $answer = $this->message(41, self::USER_ID, 'Deine Lieblingsfarbe ist Grün [Memory:1796649562357527].');
        $answer->setDirection('OUT');
        $kept = $this->message(42, self::USER_ID, 'Du trinkst gern Tee [Memory:4242].');
        $kept->setDirection('OUT');
        $this->otherChatTail->method('findRecentOtherChatTail')->willReturn([$question, $answer, $kept]);

        $tail = $this->serviceThatKnowsTheMemories([4242])->recentOtherChatTail(self::USER_ID, 55);

        self::assertSame([40, 42], array_column($tail, 'message_id'));
        self::assertSame('Du trinkst gern Tee.', $tail[1]['excerpt']);
    }

    public function testRecentOtherChatTailUsesFileTextWhenChatTextIsEmpty(): void
    {
        $other = $this->message(89, self::USER_ID, '');
        $other->setFileText('Quarterly numbers from the spreadsheet.');
        $other->setChatId(12);
        $other->setProviderIndex('WEB');
        $other->setUnixTimestamp(self::NOW);
        $this->otherChatTail->method('findRecentOtherChatTail')->willReturn([$other]);

        $tail = $this->service->recentOtherChatTail(self::USER_ID, 55);

        self::assertCount(1, $tail);
        self::assertSame('Quarterly numbers from the spreadsheet.', $tail[0]['title']);
        self::assertSame('Quarterly numbers from the spreadsheet.', $tail[0]['excerpt']);
    }

    public function testOtherChatReferenceShowsTheAnswerWithoutItsReasoning(): void
    {
        $answer = $this->message(90, self::USER_ID, '<think>The user asks about the rent.</think>The rent is due on the 3rd.');
        $answer->setDirection('OUT');
        $answer->setProviderIndex('openrouter');
        $cutOff = $this->message(91, self::USER_ID, '<think>Still thinking when the stream stopped');
        $cutOff->setDirection('OUT');
        $cutOff->setProviderIndex('openrouter');
        $question = $this->message(92, self::USER_ID, 'What does <think>x</think> do in a prompt?');
        $question->setDirection('IN');
        $question->setProviderIndex('WEB');
        foreach ([$answer, $cutOff, $question] as $message) {
            $message->setChatId(12);
            $message->setUnixTimestamp(self::NOW);
        }
        $this->otherChatTail->method('findRecentOtherChatTail')->willReturn([$answer, $cutOff, $question]);

        $tail = $this->service->recentOtherChatTail(self::USER_ID, 55);

        self::assertSame('The rent is due on the 3rd.', $tail[0]['title']);
        self::assertSame('The rent is due on the 3rd.', $tail[0]['excerpt']);
        self::assertSame('(empty)', $tail[1]['title']);
        self::assertNull($tail[1]['excerpt']);
        self::assertSame('What does <think>x</think> do in a prompt?', $tail[2]['excerpt']);
    }

    public function testPulledExcerptOfAnAnswerLeavesOutItsReasoning(): void
    {
        $this->qdrantClient->method('searchDigests')->willReturn([
            $this->qdrantHit(1, 10, 'rent due date', 0.9, self::NOW),
        ]);
        $answer = $this->message(1, self::USER_ID, '<think>'.str_repeat('reasoning ', 300).'</think>The rent is due on the 3rd.');
        $answer->setDirection('OUT');
        $answer->setProviderIndex('openrouter');
        $this->messageRepository->method('find')->willReturn($answer);

        $hits = $this->service->search(self::USER_ID, [0.1], now: self::NOW);

        self::assertSame('The rent is due on the 3rd.', $hits[0]['excerpt']);
    }

    /**
     * @param list<int> $memoryIds the memories the account still has
     */
    private function serviceThatKnowsTheMemories(array $memoryIds): DigestSearchService
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveChangeTimes')->willReturn(array_fill_keys($memoryIds, 0));

        return new DigestSearchService(
            $this->qdrantClient,
            $this->messageRepository,
            $this->digestRepository,
            $this->config,
            new NullLogger(),
            $this->otherChatTail,
            new GoneMemoryQuotes($memories, $this->otherChatTail, new NullLogger()),
        );
    }

    /**
     * @return array{score: float, payload: array<string, mixed>}
     */
    private function qdrantHit(int $messageId, int $chatId, string $title, float $score, int $sourceDate): array
    {
        return [
            'score' => $score,
            'payload' => [
                'message_id' => $messageId,
                'chat_id' => $chatId,
                'title' => $title,
                'channel' => 'web',
                'source_date' => $sourceDate,
            ],
        ];
    }

    private function message(int $id, int $userId, string $text): Message
    {
        $message = new Message();
        $idProperty = new \ReflectionProperty(Message::class, 'id');
        $idProperty->setValue($message, $id);
        $message->setUserId($userId);
        $message->setText($text);
        $message->setUnixTimestamp(self::NOW);

        return $message;
    }
}
