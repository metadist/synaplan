<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Pipeline\AiAction;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\AiCallSource;
use App\AI\Service\AiFacade;
use App\AI\Service\SpeechStreamUsage;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\SpendAdmission;
use Psr\Log\LoggerInterface;

/**
 * Speech that is streamed to its listener: the read-aloud of the web chat,
 * which asks for one sentence at a time.
 *
 * Every request is admitted before the provider is called and leaves one
 * usage row when its stream has ended, with the model and the characters it
 * spoke (#4138). The row is a `READ_ALOUD` row, not an `AUDIOS` row: the
 * `AUDIOS` allowance counts stored audio (a voice reply, a generated file),
 * and a plan's allowance of 3 or 20 of those would be used up by the
 * sentences of one answer. The cost of a `READ_ALOUD` row counts toward the
 * cost budget like every other row, and an operator who wants a limit on the
 * requests sets `READ_ALOUD_HOURLY`, `READ_ALOUD_MONTHLY` or
 * `READ_ALOUD_TOTAL` in the `RATELIMITS_<level>` group.
 *
 * The cost budget is asked only where it is enforced
 * ({@see PremiumFeatureGate::isCostBudgetEnforced()}), as for a chat turn: an
 * install without billing has no budget anybody sold.
 *
 * A listener who leaves before the end still leaves the row: the provider
 * made the sentence. A stream the provider fails in leaves none.
 */
final readonly class ReadAloud
{
    private const ACTION = AiAction::ReadAloud->value;
    private const REFUSED_BY_LIMIT = 'rate_limit';

    public function __construct(
        private AiFacade $ai,
        private RateLimitService $rateLimits,
        private PremiumFeatureGate $budgetGate,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $options voice, format, speed
     *
     * @return array{generator: \Generator, contentType: string, provider: string}
     *
     * @throws RateLimitExceededException when an operator's limit on read-aloud requests is reached
     * @throws BudgetExhaustedException   when the cost budget is enforced and used up
     */
    public function open(User $user, string $text, string $language, array $options): array
    {
        SpendAdmission::limit($this->rateLimits, $user, self::ACTION);
        if ($this->budgetGate->isCostBudgetEnforced()) {
            SpendAdmission::budget($this->rateLimits, $user);
        }

        try {
            $speech = $this->ai->synthesizeStream($text, $language, $user->getId(), $options);
        } catch (AiCallRefusedException $refused) {
            // With the usage hook on, the hook asks the limit again. Another
            // request can take the last one in between: the same refusal.
            throw self::REFUSED_BY_LIMIT === $refused->refusalReason ? $this->overTheLimit($user, $refused) : $refused;
        }

        return [
            'generator' => $this->metered($user, $speech['generator'], $speech['usage']),
            'contentType' => $speech['contentType'],
            'provider' => $speech['provider'],
        ];
    }

    private function overTheLimit(User $user, AiCallRefusedException $refused): RateLimitExceededException
    {
        $check = $this->rateLimits->checkLimit($user, self::ACTION);
        $resetAt = $check['reset_at'] ?? null;

        return new RateLimitExceededException(self::ACTION, (int) ($check['used'] ?? 0), (int) ($check['limit'] ?? 0), $refused, \is_int($resetAt) ? $resetAt : null);
    }

    private function metered(User $user, \Generator $chunks, SpeechStreamUsage $usage): \Generator
    {
        // Outside worker mode PHP ends the script at the first write after
        // the listener left, and the row below would never be written.
        ignore_user_abort(true);
        $spoken = false;
        try {
            foreach ($chunks as $chunk) {
                $spoken = true;
                yield $chunk;
            }
        } catch (\Throwable $failed) {
            $spoken = false;

            throw $failed;
        } finally {
            // Also when the listener left: this runs when the stream is dropped.
            if ($spoken) {
                $this->record($user, $usage);
            }
        }
    }

    private function record(User $user, SpeechStreamUsage $usage): void
    {
        // With the usage hook on, the hook wrote the row when the stream
        // ended and this call returns that row. It never writes a second one.
        try {
            LegacyUsageWriter::record($this->rateLimits, $user, self::ACTION, $usage->rowMetadata(), AiCallSource::Media);
        } catch (\Throwable $e) {
            $this->logger->error('Read-aloud usage was not recorded', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }
}
