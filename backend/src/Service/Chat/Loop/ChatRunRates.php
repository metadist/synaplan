<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Interface\ChatProviderInterface;
use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LongContextTier;
use Symfony\Component\Clock\Clock;

/**
 * The price of the run's model in what the person is billed, markup and
 * the service's fee included: micro-dollars per character sent, and for an answer of
 * {@see ANSWER_TOKENS}. Fixed when the run starts, so an estimate never
 * needs the catalog. A price the provider announced for a fixed date counts
 * from that date on, as in billing, even before the stored row follows.
 *
 * It is the worst case the catalog knows for the model at that moment
 * (#4142): a budget check must not come out lower than the bill.
 *
 * - The input is priced as written to the provider's cache, at the model's
 *   cache-write multiple ({@see CachePriceResolver::cacheWriteMultiplier()}:
 *   1.25 for Anthropic, what the row or a dated price step says for the
 *   others). A prompt read from the cache is cheaper; that is not assumed.
 * - A call whose context can pass the model's long-context limit
 *   ({@see ModelCatalog::contextPricing()}) is priced at the rates above it,
 *   input and answer, in the unit billing reads them in
 *   ({@see LongContextTier::unitOf()}): per million tokens, also on a row
 *   an operator priced per thousand. The limit is compared at {@see TIER_CHARS_PER_TOKEN}
 *   characters per token, fewer than the estimate counts with, so text of
 *   three to four characters a token reaches the higher rates in the
 *   estimate before it does in the bill.
 *
 * Characters stand in for tokens, four to one, as they did before. Text
 * denser than that (Chinese or Japanese, long numbers, some code) holds more
 * tokens than the estimate counts, at any rate: for such text the estimate
 * is no ceiling.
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
    private const TIER_CHARS_PER_TOKEN = 3;
    private const MICRO = 1_000_000;

    /**
     * @param int   $tierChars          characters of a call from which the long-context rates count; 0 when the model has none
     * @param float $tierInMicroPerChar the input rate from there on
     * @param int   $tierAnswerMicro    the answer from there on
     */
    public function __construct(
        public float $inMicroPerChar,
        public int $answerMicro,
        public int $tierChars = 0,
        public float $tierInMicroPerChar = 0.0,
        public int $tierAnswerMicro = 0,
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
        $now = Clock::get()->now();
        $inForce = ScheduledPriceSteps::priceAt($model->getService(), $model->getProviderId(), [
            'priceIn' => $model->getPriceIn(),
            'priceOut' => $model->getPriceOut(),
            'cacheRead' => null,
            'inUnit' => $model->getInUnit(),
            'outUnit' => $model->getOutUnit(),
        ], $now);
        $priceIn = $inForce['priceIn'] ?? $model->getPriceIn();
        $priceOut = $inForce['priceOut'] ?? $model->getPriceOut();
        $markup = (1 + max(0.0, $markupPercent) / 100) * (1 + max(0.0, $feePercent) / 100);
        $written = max(1.0, new CachePriceResolver()->cacheWriteMultiplier(ModelCatalog::normalizeProvider($model->getService()), $model, $now));
        $perChar = $markup * $written * self::MICRO / self::CHARS_PER_TOKEN;
        $perAnswer = $markup * self::MICRO * self::ANSWER_TOKENS;
        $in = CostCalculationService::normaliseToPerUnit($priceIn, $model->getInUnit()) * $perChar;
        $answer = CostCalculationService::normaliseToPerUnit($priceOut, $model->getOutUnit()) * $perAnswer;

        $tier = ModelCatalog::contextPricing($model->getProviderId());
        if (null === $tier) {
            return new self(max(0.0, $in), self::micro($answer));
        }

        return new self(
            max(0.0, $in),
            self::micro($answer),
            $tier['threshold_tokens'] * self::TIER_CHARS_PER_TOKEN,
            max($in, CostCalculationService::normaliseToPerUnit($tier['price_in_above'], LongContextTier::unitOf($model->getInUnit())) * $perChar),
            max(self::micro($answer), self::micro(CostCalculationService::normaliseToPerUnit($tier['price_out_above'], LongContextTier::unitOf($model->getOutUnit())) * $perAnswer)),
        );
    }

    /** The input price of a call that sends this many characters. */
    public function inRate(int $chars): float
    {
        return $this->aboveTheLimit($chars) ? $this->tierInMicroPerChar : $this->inMicroPerChar;
    }

    /**
     * What an answer that cost `$micro` in a call of `$wroteInChars` costs in
     * a call of `$chars`: more when only the new call passes the limit.
     */
    public function answerIn(int $chars, float $micro, int $wroteInChars): float
    {
        if ($this->answerMicro <= 0 || !$this->aboveTheLimit($chars) || $this->aboveTheLimit($wroteInChars)) {
            return $micro;
        }

        return $micro * $this->tierAnswerMicro / $this->answerMicro;
    }

    /**
     * What an answer of this many characters costs in a call of `$callChars`.
     * Thinking is not in the characters, so this is the least it cost.
     */
    public function answerOf(int $chars, int $callChars): float
    {
        $answer = $this->aboveTheLimit($callChars) ? $this->tierAnswerMicro : $this->answerMicro;

        return max(0, $chars) / self::CHARS_PER_TOKEN * $answer / self::ANSWER_TOKENS;
    }

    /** One call that sends this many characters and writes a full answer. */
    public function call(int $chars): int
    {
        return (int) ceil(round(max(0, $chars) * $this->inRate($chars), 3)) + ($this->aboveTheLimit($chars) ? $this->tierAnswerMicro : $this->answerMicro);
    }

    /**
     * The characters this much pays for in a call that already sends
     * `$sent`; null without an input price. Where they would take the call
     * past the limit, the whole call costs the higher rate, what it already
     * sends included: the result is what is left for new characters after
     * that rise, or all that still fits under the limit when that is more.
     */
    public function charsFor(float $micro, int $sent = 0): ?int
    {
        if ($this->inMicroPerChar <= 0.0) {
            return null;
        }
        $micro = max(0.0, $micro);
        $sent = max(0, $sent);
        $chars = floor($micro / $this->inMicroPerChar);
        if ($this->tierChars > 0 && $sent + $chars >= $this->tierChars) {
            $rise = $sent >= $this->tierChars ? 0.0 : $sent * ($this->tierInMicroPerChar - $this->inMicroPerChar);
            $chars = max($this->tierChars - 1 - $sent, floor(($micro - $rise) / $this->tierInMicroPerChar));
        }

        return (int) min(\PHP_INT_MAX, $chars);
    }

    private function aboveTheLimit(int $chars): bool
    {
        return $this->tierChars > 0 && $chars >= $this->tierChars;
    }

    private static function micro(float $micro): int
    {
        return (int) ceil(round(max(0.0, $micro), 3));
    }

    /** @return array{in: float, answer: int, tier?: array{chars: int, in: float, answer: int}} */
    public function encode(): array
    {
        $rates = ['in' => $this->inMicroPerChar, 'answer' => $this->answerMicro];
        if ($this->tierChars > 0) {
            $rates['tier'] = ['chars' => $this->tierChars, 'in' => $this->tierInMicroPerChar, 'answer' => $this->tierAnswerMicro];
        }

        return $rates;
    }

    /** A run stored before the rates knew a long-context limit has none. */
    public static function decode(mixed $raw): ?self
    {
        if (!\is_array($raw) || !is_numeric($raw['in'] ?? null) || !\is_int($raw['answer'] ?? null)) {
            return null;
        }
        $in = max(0.0, (float) $raw['in']);
        $answer = max(0, $raw['answer']);
        $tier = $raw['tier'] ?? null;
        if (!\is_array($tier) || !\is_int($tier['chars'] ?? null) || $tier['chars'] <= 0 || !is_numeric($tier['in'] ?? null) || !\is_int($tier['answer'] ?? null)) {
            return new self($in, $answer);
        }

        return new self($in, $answer, $tier['chars'], max($in, (float) $tier['in']), max($answer, $tier['answer']));
    }
}
