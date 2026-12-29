<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\SearchResultRepository;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\File\DataUrlFixer;
use App\Service\Message\MessageApiFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Covers the taximeter `usage` serialization added to the history/message API
 * (plan 1c): tokens from ai_chat_usage, charged cost from ai_chat_cost, model
 * key from ai_chat_provider/model. Absent meta ⇒ field omitted (null), not a
 * null-filled object.
 */
final class MessageApiFormatterUsageTest extends TestCase
{
    private const PERSON = 7;
    private const SOMEBODY_ELSE = 8;

    private MessageApiFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new MessageApiFormatter(
            $this->createMock(SearchResultRepository::class),
            $this->createMock(DataUrlFixer::class),
            $this->createStub(ProviderDiagnosticsAccess::class),
        );
    }

    private function makeOutMessage(): Message
    {
        return $this->makeMessage('OUT', 'Hello world');
    }

    /**
     * MessageMeta::setMessage() copies the (int) message id, so a transient
     * Message needs an id before setMeta() works. Assign one via reflection.
     */
    private function makeMessage(string $direction, string $text): Message
    {
        $m = new Message();
        $m->setUserId(self::PERSON);
        $m->setDirection($direction);
        $m->setText($text);
        $m->setUnixTimestamp(1_720_000_000);

        (new \ReflectionProperty(Message::class, 'id'))->setValue($m, 4242);

        return $m;
    }

    public function testThinkingSecondsComeFromMetaAndStayAbsentOtherwise(): void
    {
        $with = $this->makeOutMessage();
        $with->setMeta('thinking_seconds', '7');
        self::assertSame(7, $this->formatter->format($with, self::PERSON)['thinking_seconds']);

        $without = $this->makeOutMessage();
        self::assertNull($this->formatter->format($without, self::PERSON)['thinking_seconds']);
    }

    public function testUsageSerializedWithTokensCostAndModelKey(): void
    {
        $m = $this->makeOutMessage();
        $m->setMeta('ai_chat_usage', json_encode([
            'prompt_tokens' => 1234,
            'completion_tokens' => 987,
            'total_tokens' => 2221,
        ]));
        $m->setMeta('ai_chat_cost', '0.031200');
        $m->setMeta('ai_chat_provider', 'OpenAI');
        $m->setMeta('ai_chat_model', 'gpt-4o');

        $usage = $this->formatter->format($m, self::PERSON)['usage'];

        self::assertIsArray($usage);
        self::assertSame(1234, $usage['promptTokens']);
        self::assertSame(987, $usage['completionTokens']);
        self::assertSame(2221, $usage['totalTokens']);
        self::assertSame('0.031200', $usage['cost']);
        self::assertSame('openai:gpt-4o', $usage['modelKey']);
        self::assertSame('LLM', $usage['kind']);
        self::assertTrue($usage['priceKnown']);
    }

    public function testUnknownPriceSurvivesHistorySerialization(): void
    {
        $m = $this->makeOutMessage();
        $m->setMeta('ai_chat_usage', json_encode([
            'prompt_tokens' => 10,
            'completion_tokens' => 4,
            'total_tokens' => 14,
        ]));
        $m->setMeta('ai_chat_cost', '0.000000');
        $m->setMeta('ai_chat_price_known', '0');
        $m->setMeta('ai_usage_extra', json_encode([[
            'promptTokens' => 8,
            'completionTokens' => 2,
            'totalTokens' => 10,
            'cost' => '0.000000',
            'modelKey' => 'openaicompatible:router',
            'kind' => 'SORT',
            'priceKnown' => false,
        ]]));

        $formatted = $this->formatter->format($m, self::PERSON);

        self::assertIsArray($formatted['usage']);
        self::assertFalse($formatted['usage']['priceKnown']);
        self::assertIsArray($formatted['usageExtra']);
        self::assertFalse($formatted['usageExtra'][0]['priceKnown']);
    }

    public function testUsageOmittedWhenNoMetaPresent(): void
    {
        $result = $this->formatter->format($this->makeOutMessage(), self::PERSON);

        self::assertArrayHasKey('usage', $result);
        self::assertNull($result['usage']);
    }

    public function testCostNullWhenChargedCostMetaAbsent(): void
    {
        $m = $this->makeOutMessage();
        $m->setMeta('ai_chat_usage', json_encode([
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'total_tokens' => 15,
        ]));
        // No ai_chat_cost meta (e.g. a non-web channel that skipped the taximeter write).

        $usage = $this->formatter->format($m, self::PERSON)['usage'];

        self::assertIsArray($usage);
        self::assertNull($usage['cost']);
        self::assertSame(15, $usage['totalTokens']);
    }

    public function testTotalTokensDerivedFromPromptPlusCompletionWhenMissing(): void
    {
        $m = $this->makeOutMessage();
        $m->setMeta('ai_chat_usage', json_encode([
            'prompt_tokens' => 40,
            'completion_tokens' => 2,
        ]));

        $usage = $this->formatter->format($m, self::PERSON)['usage'];

        self::assertIsArray($usage);
        self::assertSame(42, $usage['totalTokens']);
    }

    public function testAuxiliaryTurnUsageSurvivesHistorySerialization(): void
    {
        $m = $this->makeOutMessage();
        $m->setMeta('ai_usage_extra', json_encode([[
            'promptTokens' => 12,
            'completionTokens' => 3,
            'totalTokens' => 15,
            'cost' => '0.004200',
            'modelKey' => 'openai:planner',
            'kind' => 'PLANNING',
        ]]));

        $usageExtra = $this->formatter->format($m, self::PERSON)['usageExtra'];

        self::assertIsArray($usageExtra);
        self::assertSame('PLANNING', $usageExtra[0]['kind']);
        self::assertSame('0.004200', $usageExtra[0]['cost']);
    }

    public function testLiveVoiceModelIsListedBesideTheSynaplanModel(): void
    {
        $m = $this->makeOutMessage();
        $m->setTopic('mediamaker');
        $m->setMeta('voice_provider', 'OpenAI');
        $m->setMeta('voice_model_name', 'GPT Live');
        $m->setMeta('voice_model_id', '15');
        $m->setMeta('ai_chat_provider', 'Anthropic');
        $m->setMeta('ai_chat_model', 'Claude Sonnet');
        $m->setMeta('ai_chat_model_id', '5');

        $row = $this->formatter->format($m, self::PERSON);

        self::assertSame('mediamaker', $row['topic']);
        self::assertSame('GPT Live', $row['aiModels']['voice']['model']);
        self::assertSame(15, $row['aiModels']['voice']['model_id']);
        self::assertSame('Claude Sonnet', $row['aiModels']['chat']['model']);
    }

    public function testIncomingMessageHasNoUsage(): void
    {
        $m = $this->makeMessage('IN', 'question');
        $m->setMeta('ai_chat_usage', json_encode(['total_tokens' => 99]));

        self::assertNull($this->formatter->format($m, self::PERSON)['usage']);
    }

    /**
     * The chat badges an answer's media as AI generated by this flag (#2990).
     * Speech a run made came without it; a person's own recording that a
     * task brought into the answer must not get it.
     */
    public function testAFileTheAppMadeIsMarkedGeneratedAndAPersonsOwnFileIsNot(): void
    {
        $made = (new File())->setFilePath('13/speech.wav')->setFileType('audio')->setFileName('speech.wav')->setSource('generated');
        $marked = (new File())->setFilePath('13/old.png')->setFileType('png')->setFileName('old.png')->setGenerated(true);
        $computed = (new File())->setFilePath('13/tone.wav')->setFileType('audio')->setFileName('tone.wav')->setSource('compute');
        $own = (new File())->setFilePath('13/memo.m4a')->setFileType('m4a')->setFileName('memo.m4a')->setSource('nextcloud');
        $message = $this->makeOutMessage()->addFile($made)->addFile($marked)->addFile($computed)->addFile($own);

        $files = $this->formatter->format($message, self::PERSON)['files'];

        self::assertSame([true, true, true, false], array_column($files, 'generated'));
        self::assertSame(['speech.wav', 'old.png', 'tone.wav', 'memo.m4a'], array_column($files, 'filename'));
    }

    /** Each person sees only their own tokens and costs, and nobody those of somebody else. */
    public function testOnlyWhoAskedSeesWhatTheAnswerCost(): void
    {
        $ownersTurn = $this->withAmounts(null);
        $writersTurn = $this->withAmounts(self::SOMEBODY_ELSE);

        foreach ([[$ownersTurn, self::PERSON], [$writersTurn, self::SOMEBODY_ELSE]] as [$answer, $asked]) {
            $row = $this->formatter->format($answer, $asked);
            self::assertSame(['0.012000', 150], [$row['usage']['cost'], $row['usage']['totalTokens']]);
            self::assertSame(['0.001000'], array_column($row['usageExtra'], 'cost'));
        }
        // The owner of the chat reads the writer's answer, the writer the owner's, and a public link has no person.
        foreach ([[$writersTurn, self::PERSON], [$ownersTurn, self::SOMEBODY_ELSE], [$ownersTurn, null], [$writersTurn, null]] as [$answer, $reader]) {
            $row = $this->formatter->format($answer, $reader);
            self::assertNull($row['usage']);
            self::assertNull($row['usageExtra']);
            self::assertSame('gpt-5', $row['aiModels']['chat']['model'], 'the model stays');
        }
    }

    /** Lists and the public link go by the same rule. */
    public function testTheListsKeepTheRule(): void
    {
        $answers = [$this->withAmounts(null), $this->withAmounts(self::SOMEBODY_ELSE)];
        $costs = static fn (array $rows): array => array_map(static fn (array $row): ?string => $row['usage']['cost'] ?? null, $rows);

        self::assertSame(['0.012000', null], $costs($this->formatter->formatMany($answers, self::PERSON)));
        self::assertSame([null, '0.012000'], $costs($this->formatter->formatMany($answers, self::SOMEBODY_ELSE)));
        self::assertNull($this->formatter->formatOne($answers[1], self::PERSON)['usage']);
        self::assertSame([null, null], $costs($this->formatter->formatManyForPublicShare($answers)));
    }

    private function withAmounts(?int $askedBy): Message
    {
        return $this->makeOutMessage()
            ->setAuthorId($askedBy)
            ->setMeta('ai_chat_provider', 'openai')
            ->setMeta('ai_chat_model', 'gpt-5')
            ->setMeta('ai_chat_usage', (string) json_encode(['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150]))
            ->setMeta('ai_chat_cost', '0.012000')
            ->setMeta('ai_usage_extra', (string) json_encode([['kind' => 'SORT', 'cost' => '0.001000', 'totalTokens' => 9]]));
    }
}
