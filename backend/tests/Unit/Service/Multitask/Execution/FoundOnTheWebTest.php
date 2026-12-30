<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\FoundOnTheWeb;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\ChatRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\PromptService;
use App\Service\RAG\VectorSearchService;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The schedule of an agent orders a web search and runs one chat step. The
 * search ran, the step answered without it, and the person got a mail with
 * releases that never happened.
 */
final class FoundOnTheWebTest extends TestCase
{
    private const FOUND = [
        'query' => 'open-source news',
        'results' => [['title' => 'OpenSSH 10.7 released', 'url' => 'https://lwn.net/', 'description' => 'An unprecedented number of bug fixes.']],
    ];

    public function testTheStepThatAnswersReadsWhatTheTurnFound(): void
    {
        $sent = [];
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chatStream')->willReturnCallback(static function (array $messages, callable $chunk) use (&$sent): array {
            $sent = $messages;
            $chunk('OpenSSH 10.7 is out [1].');

            return ['provider' => 'groq', 'model' => 'gpt-oss-120b'];
        });
        $runner = new ChatRunner(
            $ai,
            $this->createStub(ModelConfigService::class),
            $this->createStub(VectorSearchService::class),
            new KnowledgeContextFormatter(),
            $this->createStub(PromptService::class),
            new NullLogger(),
        );

        $result = $runner->run(new TaskNode('n1', Capability::Chat), $this->context(['search_results' => self::FOUND], [Capability::Chat->value]));

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('OpenSSH 10.7 released', $sent[0]['content']);
        self::assertStringContainsString('https://lwn.net/', $sent[0]['content']);
    }

    public function testAPlanWithItsOwnSearchStepHandsTheResultsOverItself(): void
    {
        $context = $this->context(['search_results' => self::FOUND], [Capability::WebSearch->value, Capability::Chat->value]);

        self::assertSame('', FoundOnTheWeb::forStep(new TaskNode('n2', Capability::Chat), $context));
    }

    public function testATranslationAndASummaryWorkOnTheirTextOnly(): void
    {
        $context = $this->context(['search_results' => self::FOUND], [Capability::Chat->value, Capability::Translate->value]);

        self::assertSame('', FoundOnTheWeb::forStep(new TaskNode('n2', Capability::Translate), $context));
        self::assertSame('', FoundOnTheWeb::forStep(new TaskNode('n2', Capability::Summarize), $context));
        self::assertNotSame('', FoundOnTheWeb::forStep(new TaskNode('n1', Capability::Chat), $context));
    }

    public function testNothingIsSaidWhenNothingWasFound(): void
    {
        $node = new TaskNode('n1', Capability::Chat);

        self::assertSame('', FoundOnTheWeb::forStep($node, $this->context([], [])));
        self::assertSame('', FoundOnTheWeb::forStep($node, $this->context(['search_results' => null], [])));
        self::assertSame('', FoundOnTheWeb::forStep($node, $this->context(['search_results' => ['query' => 'x', 'results' => []]], [])));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $planCapabilities
     */
    private function context(array $options, array $planCapabilities): NodeContext
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn('Collect the open-source news of today.');
        $message->method('getLanguage')->willReturn('en');
        $message->method('getFiles')->willReturn(new ArrayCollection());

        return new NodeContext($message, [], 1, ['language' => 'en'], $options, $planCapabilities);
    }
}
