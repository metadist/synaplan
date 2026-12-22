<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\Message;
use App\Service\Agent\AgentConfig;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Capability\TopicIntentRule;
use App\Service\Message\MessageClassifier;
use App\Service\Message\Processing\TurnClassificationResolver;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\ModelConfigService;
use App\Service\Prompt\PromptService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Continue response" sends an internal English sentence. Sorting it cost a
 * model call for a turn whose topic was decided when the answer began, and
 * read the answer's language off that sentence: a German answer went on in
 * English.
 */
final class ContinuationClassificationTest extends TestCase
{
    private MessageClassifier&MockObject $classifier;

    protected function setUp(): void
    {
        $this->classifier = $this->createMock(MessageClassifier::class);
    }

    public function testTheRestOfAnAnswerIsNotSorted(): void
    {
        $this->classifier->expects(self::never())->method('classify');

        $classification = $this->resolver()->classify($this->request('de'), [], [
            TurnHistoryLoader::IS_CONTINUATION => true,
            TurnHistoryLoader::CONTINUED_TOPIC => 'coding',
        ]);

        self::assertSame('coding', $classification['topic']);
        self::assertSame('de', $classification['language']);
        self::assertSame(TurnClassificationResolver::CONTINUATION_SOURCE, $classification['source']);
        self::assertFalse($classification['web_search']);
        self::assertFalse($classification['multi_step']);
    }

    public function testAnAnswerThatWasAFileOrAnErrorGoesOnAsPlainChat(): void
    {
        $this->classifier->expects(self::never())->method('classify');

        foreach (['mediamaker', 'officemaker', 'tools:search', Message::CONTINUE_TOPIC, Message::FAILED_TOPIC, '', null] as $topic) {
            $classification = $this->resolver()->classify($this->request(''), [], [
                TurnHistoryLoader::IS_CONTINUATION => true,
                TurnHistoryLoader::CONTINUED_TOPIC => $topic,
            ]);

            self::assertSame('general', $classification['topic']);
            self::assertSame('en', $classification['language']);
        }
    }

    public function testAPinnedAgentKeepsItsOwnRoute(): void
    {
        self::assertFalse(TurnClassificationResolver::isUnsortedContinuation([TurnHistoryLoader::IS_CONTINUATION => true, 'agentId' => 5]));
        self::assertFalse(TurnClassificationResolver::isUnsortedContinuation([]));
        self::assertTrue(TurnClassificationResolver::isUnsortedContinuation([TurnHistoryLoader::IS_CONTINUATION => true]));
    }

    private function request(string $language): Message
    {
        $request = new Message();
        $request->setLanguage($language);

        return $request;
    }

    private function resolver(): TurnClassificationResolver
    {
        return new TurnClassificationResolver(
            $this->classifier,
            $this->createStub(ModelConfigService::class),
            $this->createStub(AgentConfig::class),
            $this->createStub(PromptService::class),
            new TopicIntentRule(new SystemCapabilityRegistry()),
            new NullLogger(),
        );
    }
}
