<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Memory;

use App\Entity\Message;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\ChatMemoryContextLoader;
use App\Service\Memory\ConversationTimes;
use App\Service\Memory\UserMemoryService;
use App\Service\Message\Chat\ConversationHistoryRenderer;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\ModelConfigService;
use App\Tests\Support\ProjectWallStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Continue response" asks with one fixed sentence. Every turn was handed the
 * end of the person's other chat, to "use when the question continues that
 * conversation": the model then went on with the other chat's text, in the
 * middle of this chat's answer.
 */
final class ContinuationReadsNoOtherChatTest extends TestCase
{
    private const THIS_CHAT = 12;
    private const OTHER_CHAT = 11;

    public function testAContinuationIsNotHandedTheEndOfAnotherChat(): void
    {
        $search = $this->createMock(DigestSearchService::class);
        $search->expects(self::never())->method('recentOtherChatTail');
        $search->expects(self::never())->method('search');

        $loaded = $this->load($search, [TurnHistoryLoader::IS_CONTINUATION => true]);

        self::assertSame(['context' => '', 'digests' => []], $loaded);
    }

    public function testAQuestionIsStillHandedTheEndOfAnotherChat(): void
    {
        $search = $this->createMock(DigestSearchService::class);
        $search->expects(self::once())
            ->method('recentOtherChatTail')
            ->with(1, self::THIS_CHAT)
            ->willReturn([$this->otherChatMessage()]);

        $loaded = $this->load($search, [TurnHistoryLoader::IS_CONTINUATION => false]);

        self::assertStringContainsString('Recent messages from another conversation', $loaded['context']);
        self::assertStringContainsString('The first bridges were accidents of nature.', $loaded['context']);
        self::assertSame([28], array_column($loaded['digests'], 'message_id'));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{context: string, digests: list<array<string, mixed>>}
     */
    private function load(DigestSearchService $search, array $options): array
    {
        $config = $this->createStub(MessageDigestConfig::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getBlockMaxChars')->willReturn(4000);

        $loader = new ChatMemoryContextLoader(
            $this->createStub(UserMemoryService::class),
            $this->createStub(ModelConfigService::class),
            $this->createStub(FeedbackConfigService::class),
            new KnowledgeContextFormatter(),
            $search,
            $config,
            $this->createStub(ConversationHistoryRenderer::class),
            new NullLogger(),
            ProjectWallStub::open(),
            $this->createStub(ConversationTimes::class),
        );

        $request = new Message();
        $request->setUserId(1);
        $request->setChatId(self::THIS_CHAT);
        $request->setText('Continue your previous response.');

        return $loader->loadDigests(
            $request,
            [],
            null,
            $options,
            ['intent' => 'chat'],
            null,
            static fn (): ?array => null,
            new PerfTimer(),
            promptIncludesFileText: false,
        );
    }

    /**
     * @return array{message_id: int, chat_id: int, title: string, channel: string, source_date: int, score: float, effective_score: float, excerpt: string}
     */
    private function otherChatMessage(): array
    {
        return [
            'message_id' => 28,
            'chat_id' => self::OTHER_CHAT,
            'title' => 'The first bridges',
            'channel' => 'WEB',
            'source_date' => 1_797_900_000,
            'score' => 1.0,
            'effective_score' => 1.0,
            'excerpt' => 'The first bridges were accidents of nature.',
        ];
    }
}
