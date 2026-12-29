<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Repository\RunStepRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The steps of a chat run that stay in the chat after its event log is gone.
 * Each kept event is written once, under the seq the log gave it.
 *
 * Keeping a step never stops a run: a failed write is logged and the run
 * goes on with one line less in its list.
 */
final readonly class ChatRunStepLog
{
    /** The events the step list shows. The answer's text and bare progress marks are not kept. */
    public const KEPT = [
        ChatRunEvents::THOUGHT,
        ChatRunEvents::SAID,
        ChatRunEvents::TOOL_RESULT,
        ChatRunEvents::PLAN,
        ChatRunEvents::NOTES,
        ChatRunEvents::WAITING,
        ChatRunEvents::RESUMED,
        ChatRunEvents::WRAP_UP,
        ChatRunEvents::CIRCLING,
        ChatRunEvents::ENDED,
    ];

    /** The steps of one run the list can ask for at once. */
    public const MAX_STEPS = 500;

    public function __construct(
        private RunStepRepository $steps,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function keep(string $runId, int $seq, string $event, array $data): void
    {
        if (!\in_array($event, self::KEPT, true)) {
            return;
        }
        try {
            $json = json_encode((object) $data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
            $this->steps->record($runId, $seq, $event, $json, (int) $this->clock->now()->format('Uv'));
        } catch (\Throwable $e) {
            $this->logger->warning('A step of a chat run was not kept', ['run_id' => $runId, 'event' => $event, 'exception' => $e]);
        }
    }

    /**
     * @return list<array{seq: int, event: string, data: array<string, mixed>, at: int}> in the order they happened
     */
    public function ofRun(string $runId): array
    {
        $out = [];
        foreach ($this->steps->ofRun($runId, self::MAX_STEPS) as $step) {
            $data = ChatRunEvents::TOOL_RESULT === $step->getEvent() ? ChatRunRejectNote::shown($step->getData()) : $step->getData();
            $out[] = ['seq' => $step->getSeq(), 'event' => $step->getEvent(), 'data' => $data, 'at' => $step->getAt()];
        }

        return $out;
    }
}
