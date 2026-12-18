<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\ChatRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\PromptService;
use App\Service\RAG\VectorSearchService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A text step of a plan answers inside the conversation. The planner sees
 * each earlier answer cut to 200 characters, so it cannot copy a summary
 * into the step it plans. "Lege diese Zusammenfassung als Word-Dokument in
 * meine Dropbox" then reached the answering step as a bare instruction; the
 * model said there was no contract text, and that sentence became the file.
 */
final class ChatRunnerThreadTest extends TestCase
{
    private const CONTRACT = "Wartungsvertrag Nr. WV-1\n2. Laufzeit: 24 Monate.\nStuttgart, den 15. Januar 2027";
    private const SUMMARY = 'Wartungsvertrag WV-1: Laufzeit 24 Monate, Kündigung drei Monate vor Ende.';
    private const STEP = 'Gib die Zusammenfassung des Vertrags aus dem Chat wieder.';

    public function testAFollowUpStepSeesTheEarlierTurnsOfTheChat(): void
    {
        $upload = $this->turn(11, 'IN', 'Fasse den angehängten Vertrag kurz zusammen.');
        $upload->setFile(1);
        $upload->setFileType('pdf');
        $upload->setFileText(self::CONTRACT);
        $current = $this->turn(13, 'IN', 'Lege diese Zusammenfassung als Word-Dokument in meine Dropbox.');

        $messages = $this->send(new NodeContext($current, [$upload, $this->turn(12, 'OUT', self::SUMMARY), $current], 1, ['language' => 'de']));

        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        self::assertStringStartsWith('Fasse den angehängten Vertrag kurz zusammen.', $messages[1]['content']);
        self::assertStringContainsString('Stuttgart, den 15. Januar 2027', $messages[1]['content'], 'the earlier upload rides along with its turn');
        self::assertSame(self::SUMMARY, $messages[2]['content']);
        self::assertSame(self::STEP, $messages[3]['content'], 'the step text stays the last word, and the current message is not repeated');
    }

    public function testFailedTurnsReasoningAndEmptyAnswersAreNotReplayed(): void
    {
        $failedQuestion = $this->turn(21, 'IN', 'Frage, die der Anbieter ablehnte');
        $failedQuestion->setTopic(Message::FAILED_TOPIC);
        $failedAnswer = $this->turn(22, 'OUT', 'Fehler beim Anbieter');
        $failedAnswer->setTopic(Message::FAILED_TOPIC);
        $thread = [
            $failedQuestion,
            $failedAnswer,
            $this->turn(23, 'IN', 'Was steht im Vertrag?'),
            $this->turn(24, 'OUT', "<think>interne Überlegung</think>\n".self::SUMMARY),
            $this->turn(25, 'OUT', '   '),
        ];

        $messages = $this->send(new NodeContext($this->turn(26, 'IN', 'In die Dropbox damit.'), $thread, 1, ['language' => 'de']));

        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        self::assertSame('Was steht im Vertrag?', $messages[1]['content']);
        self::assertSame(self::SUMMARY, trim($messages[2]['content']));
    }

    public function testAnIncognitoThreadOfUnsavedMessagesIsReplayedToo(): void
    {
        $question = $this->turn(null, 'IN', 'Fasse den Vertrag zusammen.');
        $answer = $this->turn(null, 'OUT', self::SUMMARY);
        $current = $this->turn(null, 'IN', 'Lege diese Zusammenfassung in meine Dropbox.');

        $messages = $this->send(new NodeContext($current, [$question, $answer, $current], 1, ['language' => 'de'], ['incognito' => true]));

        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        self::assertSame(self::SUMMARY, $messages[2]['content']);
    }

    public function testASummaryWorksOnTheTextItWasGivenOnly(): void
    {
        $thread = [$this->turn(31, 'IN', 'Fasse den Vertrag zusammen.'), $this->turn(32, 'OUT', self::SUMMARY)];

        $messages = $this->send(new NodeContext($this->turn(33, 'IN', 'Und jetzt meine Mails.'), $thread, 1, ['language' => 'de']), Capability::Summarize);

        self::assertSame(['system', 'user'], array_column($messages, 'role'));
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function send(NodeContext $context, Capability $capability = Capability::Chat): array
    {
        $captured = [];
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chatStream')->willReturnCallback(static function (array $messages, callable $chunk) use (&$captured): array {
            $captured = $messages;
            $chunk(self::SUMMARY);

            return [];
        });
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultModel')->willReturn(7);
        $runner = new ChatRunner(
            $ai,
            $models,
            $this->createStub(VectorSearchService::class),
            new KnowledgeContextFormatter(),
            $this->createStub(PromptService::class),
            new NullLogger(),
        );

        $result = $runner->run(new TaskNode('n1', $capability, [], ['text' => self::STEP]), $context);
        self::assertTrue($result->isSuccessful());

        return $captured;
    }

    private function turn(?int $id, string $direction, string $text): Message
    {
        $message = new Message();
        $message->setUserId(1);
        $message->setDirection($direction);
        $message->setText($text);
        if (null !== $id) {
            (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);
        }

        return $message;
    }
}
