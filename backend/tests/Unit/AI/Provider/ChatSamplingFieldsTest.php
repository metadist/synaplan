<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Provider\ChatSamplingFields;
use PHPUnit\Framework\TestCase;

final class ChatSamplingFieldsTest extends TestCase
{
    private const OPTIONS = [
        ChatSamplingFields::STOP => ['END', 'STOP'],
        ChatSamplingFields::SEED => 42,
        ChatSamplingFields::PRESENCE_PENALTY => 0.5,
        ChatSamplingFields::FREQUENCY_PENALTY => -1,
        ChatSamplingFields::END_USER => 'syn-abc',
        'temperature' => 0.3,
    ];

    public function testChatCompletionsKeepsTheOpenAiNamesAndNeverTheEndUser(): void
    {
        self::assertSame(
            ['stop' => ['END', 'STOP'], 'seed' => 42, 'presence_penalty' => 0.5, 'frequency_penalty' => -1.0],
            ChatSamplingFields::chatCompletions(self::OPTIONS),
        );
    }

    public function testChatCompletionsTakesOnlyTheFieldsTheUpstreamAccepts(): void
    {
        self::assertSame(['seed' => 42], ChatSamplingFields::chatCompletions(self::OPTIONS, [ChatSamplingFields::SEED]));
    }

    public function testNothingIsSentWhenTheCallerSetNothing(): void
    {
        self::assertSame([], ChatSamplingFields::chatCompletions(['temperature' => 1.0]));
        self::assertSame([], ChatSamplingFields::google([]));
        self::assertSame([], ChatSamplingFields::anthropic([]));
        self::assertSame([], ChatSamplingFields::openAiResponses([]));
    }

    public function testValuesOfTheWrongTypeAreLeftOut(): void
    {
        $options = [ChatSamplingFields::STOP => 'END', ChatSamplingFields::SEED => '42', ChatSamplingFields::PRESENCE_PENALTY => 'high', ChatSamplingFields::END_USER => ''];

        self::assertSame([], ChatSamplingFields::chatCompletions($options));
        self::assertSame([], ChatSamplingFields::anthropic($options));
    }

    public function testMistralNamesTheSeedRandomSeed(): void
    {
        $fields = ChatSamplingFields::mistral(self::OPTIONS);

        self::assertSame(42, $fields['random_seed']);
        self::assertArrayNotHasKey('seed', $fields);
        self::assertSame(['END', 'STOP'], $fields['stop']);
    }

    public function testGoogleGetsStopSequencesAndTheSeedButNoPenalties(): void
    {
        self::assertSame(['stopSequences' => ['END', 'STOP'], 'seed' => 42], ChatSamplingFields::google(self::OPTIONS));
    }

    public function testAnthropicGetsStopSequencesAndTheHashedUserAsMetadata(): void
    {
        self::assertSame(['stop_sequences' => ['END', 'STOP'], 'metadata' => ['user_id' => 'syn-abc']], ChatSamplingFields::anthropic(self::OPTIONS));
    }

    public function testTheResponsesApiGetsOnlyTheSafetyIdentifier(): void
    {
        self::assertSame(['safety_identifier' => 'syn-abc'], ChatSamplingFields::openAiResponses(self::OPTIONS));
    }
}
