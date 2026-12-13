<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\FileAnalysis;

use App\Entity\Message;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Message\FileAnalysis\AnalysisContext;
use App\Service\Message\FileAnalysis\AnalysisModel;
use App\Service\Message\FileAnalysis\AnalysisReply;
use App\Service\ModelConfigService;
use PHPUnit\Framework\TestCase;

/**
 * A file analysis may name its model: the model picked for Again, or the
 * model of the task prompt. A named model the seat of the account does not
 * reach is not used; the default of the account answers.
 */
final class AnalysisModelSeatTest extends TestCase
{
    private const ACCOUNT = 7;
    private const ABOVE_THE_SEAT = 30;
    private const REACHED = 10;
    private const DEFAULT = 11;

    /** @var list<array{?int, int, ?string}> what the seat was asked */
    private array $asked = [];

    public function testAModelPickedForAgainThatTheSeatDoesNotReachIsSwappedForTheDefault(): void
    {
        $chosen = AnalysisModel::choose($this->models(), $this->seat(), $this->context(['model_id' => self::ABOVE_THE_SEAT]), 'ANALYZE', 'CHAT');

        self::assertSame(self::DEFAULT, $chosen->id);
        self::assertSame('test', $chosen->provider);
        self::assertSame([[self::ACCOUNT, self::ABOVE_THE_SEAT, 'ANALYZE']], $this->asked, 'asked for what the analysis asks a model for');
    }

    public function testTheModelOfATaskPromptThatTheSeatDoesNotReachIsSwappedForTheDefault(): void
    {
        $chosen = AnalysisModel::choose($this->models(), $this->seat(), $this->context(['prompt_metadata' => ['aiModel' => self::ABOVE_THE_SEAT]]), 'PIC2TEXT');

        self::assertSame(self::DEFAULT, $chosen->id);
        self::assertSame([[self::ACCOUNT, self::ABOVE_THE_SEAT, 'PIC2TEXT']], $this->asked);
    }

    public function testANamedModelTheSeatReachesIsUsed(): void
    {
        $chosen = AnalysisModel::choose($this->models(), $this->seat(), $this->context(['model_id' => self::REACHED]), 'ANALYZE', 'CHAT');

        self::assertSame(self::REACHED, $chosen->id);
    }

    public function testWithoutANamedModelTheSeatIsNotAsked(): void
    {
        $chosen = AnalysisModel::choose($this->models(), $this->seat(), $this->context([]), 'ANALYZE', 'CHAT');

        self::assertSame(self::DEFAULT, $chosen->id);
        self::assertSame([], $this->asked);
    }

    public function testACallerWithoutTheSeatQuestionTakesTheNamedModelAsBefore(): void
    {
        $chosen = AnalysisModel::choose($this->models(), null, $this->context(['model_id' => self::ABOVE_THE_SEAT]), 'ANALYZE', 'CHAT');

        self::assertSame(self::ABOVE_THE_SEAT, $chosen->id);
    }

    private function seat(): GroupPolicyService
    {
        $seat = $this->createStub(GroupPolicyService::class);
        $seat->method('seatReaches')->willReturnCallback(function (?int $userId, int $modelId, ?string $capability = null): bool {
            $this->asked[] = [$userId, $modelId, $capability];

            return self::ABOVE_THE_SEAT !== $modelId;
        });

        return $seat;
    }

    private function models(): ModelConfigService
    {
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getEffectiveUserIdForMessage')->willReturn(self::ACCOUNT);
        $models->method('getDefaultModel')->willReturn(self::DEFAULT);
        $models->method('getProviderForModel')->willReturn('test');
        $models->method('getModelName')->willReturn('a-model');

        return $models;
    }

    /**
     * @param array<string, mixed> $classification
     */
    private function context(array $classification): AnalysisContext
    {
        return AnalysisContext::for((new Message())->setUserId(self::ACCOUNT)->setText('What does this file say?'), $classification, null, AnalysisReply::buffered());
    }
}
