<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamModelRouting;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\ModelConfigService;
use App\Service\Prompt\PromptService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Continue response" sends no model. The default model took over then: an
 * answer a small model began was finished by the default one at its price,
 * and the answer changed its model half-way.
 */
final class ContinuedAnswerModelTest extends TestCase
{
    private const WROTE_THE_START = 448;

    public function testTheRestIsWrittenByTheModelThatWroteTheStart(): void
    {
        $options = $this->routing()->withContinuedModel(['web_search' => false], $this->answerBy(self::WROTE_THE_START));

        self::assertSame(['web_search' => false, 'override_model_id' => self::WROTE_THE_START], $options);
    }

    public function testThatModelIsAlsoTheOneTheStreamIsRoutedFor(): void
    {
        $routing = $this->routing();
        $options = $routing->withContinuedModel([], $this->answerBy(self::WROTE_THE_START));

        self::assertSame(self::WROTE_THE_START, $routing->expectedModelId($this->turn(), $options, ['id' => 249, 'name' => 'default', 'provider' => 'anthropic']));
    }

    public function testAnAnswerWithoutAStoredModelLeavesTheChoiceToTheDefault(): void
    {
        self::assertSame([], $this->routing()->withContinuedModel([], new Message()));
    }

    public function testAChosenModelAndAnOrdinaryTurnAreLeftAlone(): void
    {
        $answer = $this->answerBy(self::WROTE_THE_START);

        self::assertSame(['override_model_id' => 7], $this->routing()->withContinuedModel(['override_model_id' => 7], $answer));
        self::assertSame(['model_id' => 7], $this->routing()->withContinuedModel(['model_id' => 7], $answer));
        self::assertSame(['web_search' => true], $this->routing()->withContinuedModel(['web_search' => true], null));
    }

    private function routing(): StreamModelRouting
    {
        return new StreamModelRouting($this->createStub(ModelConfigService::class), $this->createStub(PromptService::class), new NullLogger());
    }

    private function answerBy(int $modelId): Message
    {
        $answer = (new Message())->setDirection('OUT');
        $answer->setMeta('ai_chat_model_id', (string) $modelId);

        return $answer;
    }

    private function turn(): StreamTurnRequest
    {
        return new StreamTurnRequest(
            caller: new StreamCaller(new User(), 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('', continueMessageId: '11'),
            options: new StreamTurnOptions(),
            incognito: false,
        );
    }
}
