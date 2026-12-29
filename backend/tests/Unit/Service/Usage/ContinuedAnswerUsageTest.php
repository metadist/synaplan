<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Chat\ChatTranscriptExporter;
use App\Service\Usage\ContinuedAnswerUsage;
use App\Service\Usage\TurnUsageRows;
use PHPUnit\Framework\TestCase;

final class ContinuedAnswerUsageTest extends TestCase
{
    public function testEveryPartKeepsItsCostTokensAndModel(): void
    {
        $answer = $this->answer('OpenAI', 'gpt-5', 3_000, '0.030000');
        $answer->setMeta(TurnUsageRows::KEY, (string) json_encode([['kind' => 'SORT', 'cost' => '0.001000']]));

        ContinuedAnswerUsage::setAside($answer);
        $this->store($answer, 'Anthropic', 'claude-sonnet-5', 2_000, '0.020000');
        ContinuedAnswerUsage::setAside($answer);
        $this->store($answer, 'Anthropic', 'claude-sonnet-5', 1_000, '0.010000');

        $rows = TurnUsageRows::all($answer);
        self::assertSame(['SORT', 'LLM', 'LLM'], array_column($rows, 'kind'));
        self::assertSame(['0.001000', '0.030000', '0.020000'], array_column($rows, 'cost'));
        self::assertSame([3_000, 2_000], array_column($rows, 'totalTokens'));
        self::assertSame(['openai:gpt-5', 'anthropic:claude-sonnet-5'], array_column($rows, 'modelKey'));
        self::assertSame('0.060000', ContinuedAnswerUsage::chatCost($answer));
    }

    public function testAPartWithoutUsageOfItsOwnDoesNotCountTheEarlierOneTwice(): void
    {
        $answer = $this->answer('openai', 'gpt-5', 3_000, '0.030000');

        ContinuedAnswerUsage::setAside($answer);
        ContinuedAnswerUsage::setAside($answer);

        self::assertCount(1, TurnUsageRows::all($answer));
        self::assertSame('0.030000', ContinuedAnswerUsage::chatCost($answer));
    }

    public function testAnUnknownPriceStaysWithThePartItBelongsTo(): void
    {
        $answer = $this->answer('ollama', 'local', 3_000, '0.000000');
        $answer->setMeta('ai_chat_price_known', '0');

        ContinuedAnswerUsage::setAside($answer);

        self::assertFalse(TurnUsageRows::all($answer)[0]['priceKnown']);
        self::assertSame('1', $answer->getMeta('ai_chat_price_known'));
    }

    public function testAnAnswerWithoutUsageGetsNoRow(): void
    {
        $answer = new Message();

        ContinuedAnswerUsage::setAside($answer);

        self::assertSame([], TurnUsageRows::all($answer));
        self::assertNull(ContinuedAnswerUsage::chatCost($answer));
    }

    public function testTheExportShowsTheSumOnlyForAContinuedAnswer(): void
    {
        $plain = $this->answer('openai', 'gpt-5', 3_000, '0.03');
        TurnUsageRows::put($plain, 'run:1', ['kind' => 'LLM', 'cost' => '0.500000']);
        $continued = $this->answer('openai', 'gpt-5', 3_000, '0.030000');
        ContinuedAnswerUsage::setAside($continued);
        $this->store($continued, 'openai', 'gpt-5', 2_000, '0.020000');

        $exporter = new ChatTranscriptExporter();
        $document = $exporter->jsonDocument(new Chat(), [$plain, $continued], 7);

        self::assertSame(['0.03', '0.050000'], array_column($document['messages'], 'cost'));
        self::assertStringContainsString('Cost: 0.050000', $exporter->markdown(new Chat(), [$continued], 7));
    }

    private function answer(string $provider, string $model, int $tokens, string $cost): Message
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('Answer');
        $this->store($answer, $provider, $model, $tokens, $cost);

        return $answer;
    }

    private function store(Message $answer, string $provider, string $model, int $tokens, string $cost): void
    {
        $answer->setMeta('ai_chat_provider', $provider);
        $answer->setMeta('ai_chat_model', $model);
        $answer->setMeta('ai_chat_usage', (string) json_encode(['prompt_tokens' => $tokens - 100, 'completion_tokens' => 100, 'total_tokens' => $tokens]));
        $answer->setMeta('ai_chat_cost', $cost);
    }
}
