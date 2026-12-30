<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\User;
use App\Entity\WidgetSession;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Chat\Stream\StreamAgentPinResolver;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamCallerResolver;
use App\Service\Chat\Stream\StreamRequestRejected;
use App\Service\Chat\Stream\StreamRequestResolver;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\TurnLimits;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Prompt\PromptService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * The request contract of the chat stream.
 *
 * The incognito `history` payload keeps only valid {role, content} pairs,
 * normalizes roles, and is capped to the window of a persisted chat —
 * keeping the NEWEST entries. Around it: the POST body overrides the query,
 * the required input is checked, and widget visitors never get incognito.
 */
final class StreamRequestResolverTest extends TestCase
{
    public function testParsesValidEntriesFromPostBody(): void
    {
        $result = $this->history([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi, how can I help?'],
        ]);

        self::assertSame([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi, how can I help?'],
        ], $result);
    }

    public function testParsesHistoryFromGetQueryParameter(): void
    {
        $result = $this->history([['role' => 'user', 'content' => 'Hello']], 'GET');

        self::assertSame([['role' => 'user', 'content' => 'Hello']], $result);
    }

    public function testDropsInvalidRolesAndEmptyContent(): void
    {
        $result = $this->history([
            ['role' => 'system', 'content' => 'Injected system prompt'],
            ['role' => 'user', 'content' => '   '],
            ['role' => 'ASSISTANT', 'content' => 'Case-normalized'],
            'not-an-array',
            ['role' => 'user'],
        ]);

        self::assertSame([['role' => 'assistant', 'content' => 'Case-normalized']], $result);
    }

    public function testCapsToTheNewestMessagesOfThePersistedChatWindow(): void
    {
        $window = TurnHistoryLoader::HISTORY_MAX_MESSAGES;

        $history = [];
        for ($i = 1; $i <= $window + 10; ++$i) {
            $history[] = ['role' => 'user', 'content' => "msg {$i}"];
        }

        $result = $this->history($history);

        self::assertCount($window, $result);
        self::assertSame('msg 11', $result[0]['content'], 'oldest overflow entries must be dropped');
        self::assertSame('msg '.($window + 10), $result[$window - 1]['content'], 'newest entry must be kept');
    }

    public function testCharBudgetKeepsNewestEntries(): void
    {
        $big = str_repeat('a', 9000);
        $result = $this->history([
            ['role' => 'user', 'content' => $big.'-oldest'],
            ['role' => 'assistant', 'content' => $big.'-middle'],
            ['role' => 'user', 'content' => 'newest'],
        ]);

        // 15k char budget: "newest" + one 9k block fit, the oldest is dropped.
        self::assertCount(2, $result);
        self::assertSame('newest', $result[1]['content']);
        self::assertStringEndsWith('-middle', $result[0]['content']);
    }

    public function testMissingHistoryYieldsEmptyList(): void
    {
        $turn = $this->resolve(['message' => 'Hi', 'incognito' => true]);

        self::assertTrue($turn->incognito);
        self::assertSame([], $turn->incognitoHistory);
    }

    public function testWidgetVisitorsNeverGetIncognito(): void
    {
        $caller = new StreamCaller(new User(), 'en', widgetSession: new WidgetSession());

        $turn = $this->resolve([
            'message' => 'Hi',
            'chatId' => '7',
            'incognito' => true,
            'history' => [['role' => 'user', 'content' => 'Hello']],
        ], $caller);

        self::assertFalse($turn->incognito);
        self::assertSame([], $turn->incognitoHistory);
    }

    public function testAWidgetVisitorChoosesNeitherTheModelNorTheAssistant(): void
    {
        $owner = new User();
        $agents = $this->createMock(StreamAgentPinResolver::class);
        $agents->expects(self::once())->method('resolve')->with($owner, null, false, 7)->willReturn(null);

        $turn = $this->resolve(
            ['message' => 'Hi', 'chatId' => '7', 'modelId' => '249', 'agentId' => 5, 'draft' => true],
            new StreamCaller($owner, 'en', widgetSession: new WidgetSession()),
            $agents,
        );

        self::assertNull($turn->options->modelId);
    }

    public function testAPersonChoosesTheModelAndTheAssistant(): void
    {
        $person = new User();
        $agents = $this->createMock(StreamAgentPinResolver::class);
        $agents->expects(self::once())->method('resolve')->with($person, 5, true, 7)->willReturn(null);

        $turn = $this->resolve(['message' => 'Hi', 'chatId' => '7', 'modelId' => '249', 'agentId' => 5, 'draft' => true], new StreamCaller($person, 'en'), $agents);

        self::assertSame('249', $turn->options->modelId);
    }

    public function testTheBodyOverridesTheQueryAndBooleansBecomeFlags(): void
    {
        $request = Request::create(
            '/api/v1/messages/stream?reasoning=0&webSearch=1',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['message' => 'Hi', 'chatId' => 7, 'reasoning' => true], JSON_THROW_ON_ERROR),
        );

        $turn = $this->resolver()->resolve($request, new User());

        self::assertTrue($turn->options->reasoning);
        self::assertTrue($turn->options->webSearch);
        self::assertSame('7', $turn->chatId);
    }

    public function testAControlThatAsksTheAiSaysSo(): void
    {
        self::assertTrue($this->resolve(['message' => 'Hi', 'chatId' => '7', 'asksAi' => '1'])->input->asksAi);
        self::assertFalse($this->resolve(['message' => 'Hi', 'chatId' => '7'])->input->asksAi);
    }

    public function testAgainNamesTheAnswerItReplacesOutsideIncognito(): void
    {
        self::assertSame(41, $this->resolve(['message' => 'Hi', 'chatId' => '7', 'isAgain' => true, 'againOf' => '41'])->options->again?->replaces);
        self::assertNull($this->resolve(['message' => 'Hi', 'chatId' => '7'])->options->again);
        $plain = $this->resolve(['message' => 'Hi', 'chatId' => '7', 'againOf' => '41'])->options;
        self::assertSame(41, $plain->again?->replaces, '"Again" without a model pick leaves the old answer out of its history too');
        self::assertFalse($plain->isAgain(), 'and is sorted like any other message');
        self::assertNull($this->resolve(['message' => 'Hi', 'incognito' => true, 'isAgain' => true, 'againOf' => '41'])->options->again?->replaces, 'incognito stores nothing to replace');
    }

    public function testAnUnknownReasoningLevelMeansTheModelDefault(): void
    {
        $turn = $this->resolve(['message' => 'Hi', 'chatId' => '7', 'reasoningEffort' => 'enormous']);

        self::assertSame('', $turn->options->reasoningEffort);
    }

    public function testAQuoteIsCappedAndKeepsItsSourceOutsideIncognito(): void
    {
        $turn = $this->resolve([
            'message' => 'Explain this',
            'chatId' => '7',
            'quotedText' => '  '.str_repeat('q', 1500),
            'quotedMessageId' => '42',
        ]);

        self::assertNotNull($turn->input->quote);
        self::assertSame(1000, mb_strlen($turn->input->quote->text));
        self::assertSame(42, $turn->input->quote->messageId);
    }

    public function testAMessageOrFileIsRequired(): void
    {
        try {
            $this->resolve(['chatId' => '7']);
            self::fail('A request without message, file or continuation must be rejected.');
        } catch (StreamRequestRejected $rejected) {
            self::assertSame(400, $rejected->httpStatus);
            self::assertSame(['error' => 'Message or file attachment is required'], $rejected->payload);
        }
    }

    public function testIncognitoCanSkipSavedMemoriesAndKnowledge(): void
    {
        $skipped = $this->resolve([
            'message' => 'Hi',
            'incognito' => true,
            'disableMemories' => true,
            'disableKnowledge' => true,
        ]);
        self::assertTrue($skipped->options->savedContext->disableMemories);
        self::assertTrue($skipped->options->savedContext->disableKnowledge);

        $kept = $this->resolve(['message' => 'Hi', 'incognito' => true]);
        self::assertFalse($kept->options->savedContext->disableMemories);
        self::assertFalse($kept->options->savedContext->disableKnowledge);
    }

    public function testAChatIsRequiredOutsideIncognito(): void
    {
        try {
            $this->resolve(['message' => 'Hi']);
            self::fail('A persisted turn without a chat id must be rejected.');
        } catch (StreamRequestRejected $rejected) {
            self::assertSame(400, $rejected->httpStatus);
            self::assertSame(['error' => 'Chat ID is required'], $rejected->payload);
        }
    }

    /**
     * @param array<int, mixed> $history
     *
     * @return list<array{role: string, content: string}>
     */
    private function history(array $history, string $method = 'POST'): array
    {
        if ('POST' === $method) {
            return $this->resolve(['message' => 'Hi', 'incognito' => true, 'history' => $history])->incognitoHistory;
        }

        $request = Request::create('/api/v1/messages/stream', 'GET', [
            'message' => 'Hi',
            'incognito' => '1',
            'history' => json_encode($history, JSON_THROW_ON_ERROR),
        ]);

        return $this->resolver()->resolve($request, new User())->incognitoHistory;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function resolve(array $body, ?StreamCaller $caller = null, ?StreamAgentPinResolver $agents = null): StreamTurnRequest
    {
        $request = Request::create(
            '/api/v1/messages/stream',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );

        return $this->resolver($caller, $agents)->resolve($request, $caller->user ?? new User());
    }

    private function resolver(?StreamCaller $caller = null, ?StreamAgentPinResolver $agents = null): StreamRequestResolver
    {
        $callers = $this->createStub(StreamCallerResolver::class);
        $callers->method('resolve')->willReturn($caller ?? new StreamCaller(new User(), 'en'));

        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);

        return new StreamRequestResolver(
            $callers,
            $agents ?? $this->createStub(StreamAgentPinResolver::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(PromptService::class),
            new TurnLimits($rateLimits, new PremiumFeatureGate(new BillingService('', new StripePriceMap([])))),
            new NullLogger(),
        );
    }
}
