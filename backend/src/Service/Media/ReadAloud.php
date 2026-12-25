<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Pipeline\AiAction;
use App\AI\Pipeline\AiCallSource;
use App\AI\Service\AiFacade;
use App\AI\Service\SpeechStreamUsage;
use App\Entity\User;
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
 * A stream that is cut off before its end writes no row, in every mode of
 * `AI.USAGE_HOOK`: the usage hook writes after the last chunk as well.
 */
final readonly class ReadAloud
{
    public function __construct(
        private AiFacade $ai,
        private RateLimitService $rateLimits,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $options voice, format, speed
     *
     * @return array{generator: \Generator, contentType: string, provider: string}
     *
     * @throws RateLimitExceededException when an operator's limit on read-aloud requests is reached
     * @throws BudgetExhaustedException   when the cost budget is used up
     */
    public function open(User $user, string $text, string $language, array $options): array
    {
        SpendAdmission::admit($this->rateLimits, $user, AiAction::ReadAloud->value);
        $speech = $this->ai->synthesizeStream($text, $language, $user->getId(), $options);

        return [
            'generator' => $this->metered($user, $speech['generator'], $speech['usage']),
            'contentType' => $speech['contentType'],
            'provider' => $speech['provider'],
        ];
    }

    private function metered(User $user, \Generator $chunks, SpeechStreamUsage $usage): \Generator
    {
        yield from $chunks;

        // With the usage hook on, the hook wrote the row when the stream
        // ended and this call returns that row. It never writes a second one.
        try {
            LegacyUsageWriter::record($this->rateLimits, $user, AiAction::ReadAloud->value, $usage->rowMetadata(), AiCallSource::Media);
        } catch (\Throwable $e) {
            $this->logger->error('Read-aloud usage was not recorded', ['user_id' => $user->getId(), 'error' => $e->getMessage()]);
        }
    }
}
