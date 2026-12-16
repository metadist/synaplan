<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Interface\ChatProviderInterface;
use App\Entity\Model;
use App\Model\ScheduledPriceSteps;
use App\Service\Usage\CostCalculationService;
use Symfony\Component\Clock\Clock;

/**
 * The price of the run's model in what the person is billed, markup and
 * the service's fee included: micro-dollars per character sent, and for an answer of
 * {@see ANSWER_TOKENS}. Fixed when the run starts, so an estimate never
 * needs the catalog. A price the provider announced for a fixed date counts
 * from that date on, as in billing, even before the stored row follows.
 */
final readonly class ChatRunRates
{
    /**
     * The answer a wrap-up is assumed to write: the most a provider writes
     * when the call names no limit, thinking included. A shorter guess let a
     * wrap-up that thinks and writes long pass what was left of the month.
     */
    public const ANSWER_TOKENS = ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS;

    private const CHARS_PER_TOKEN = 4;
    private const MICRO = 1_000_000;

    public function __construct(
        public float $inMicroPerChar,
        public int $answerMicro,
    ) {
    }

    /**
     * The rates of a model, or null when it has no price. The fee is what
     * the installation pays on the price of the model's service
     * ({@see \App\Service\Billing\ProviderFee}); the markup comes on top, as in billing.
     */
    public static function of(?Model $model, float $markupPercent, float $feePercent = 0.0): ?self
    {
        if (null === $model || !$model->isPriceKnown() || ($model->getPriceIn() <= 0.0 && $model->getPriceOut() <= 0.0)) {
            return null;
        }
        $inForce = ScheduledPriceSteps::priceAt($model->getService(), $model->getProviderId(), [
            'priceIn' => $model->getPriceIn(),
            'priceOut' => $model->getPriceOut(),
            'cacheRead' => null,
            'inUnit' => $model->getInUnit(),
            'outUnit' => $model->getOutUnit(),
        ], Clock::get()->now());
        $priceIn = $inForce['priceIn'] ?? $model->getPriceIn();
        $priceOut = $inForce['priceOut'] ?? $model->getPriceOut();
        $markup = (1 + max(0.0, $markupPercent) / 100) * (1 + max(0.0, $feePercent) / 100);
        $in = CostCalculationService::normaliseToPerUnit($priceIn, $model->getInUnit()) * $markup * self::MICRO / self::CHARS_PER_TOKEN;
        $answer = CostCalculationService::normaliseToPerUnit($priceOut, $model->getOutUnit()) * $markup * self::MICRO * self::ANSWER_TOKENS;

        return new self(max(0.0, $in), (int) ceil(round(max(0.0, $answer), 3)));
    }

    /** One call that sends this many characters and writes a full answer. */
    public function call(int $chars): int
    {
        return (int) ceil(round(max(0, $chars) * $this->inMicroPerChar, 3)) + $this->answerMicro;
    }

    /** @return array{in: float, answer: int} */
    public function encode(): array
    {
        return ['in' => $this->inMicroPerChar, 'answer' => $this->answerMicro];
    }

    public static function decode(mixed $raw): ?self
    {
        if (!\is_array($raw) || !is_numeric($raw['in'] ?? null) || !\is_int($raw['answer'] ?? null)) {
            return null;
        }

        return new self(max(0.0, (float) $raw['in']), max(0, $raw['answer']));
    }
}
