<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Multitask\TaskPlanStore;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The step cards of a run that paused. The chat draws a copy the reply took
 * when the run paused, and the history keeps one in the run. Both follow the
 * steps here when the run goes on or ends.
 */
final readonly class SavedTaskStepCards
{
    public function __construct(
        private TaskPlanStore $plans,
        private MessageRepository $messages,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What the run keeps for its history, with the steps as they stand now.
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(SavedTaskRun $run): ?array
    {
        $snapshot = $run->getPlanSnapshot();
        $steps = $this->steps($run);
        if ([] === $steps) {
            return $snapshot;
        }
        $cards = is_array($snapshot['cards'] ?? null) ? $snapshot['cards'] : [];

        return ['cards' => [] === $cards ? array_values($steps) : self::redrawn($cards, $steps)] + ($snapshot ?? []);
    }

    /** A chat that cannot be written is logged and never undoes the run. */
    public function show(SavedTaskRun $run): void
    {
        try {
            $question = null === $run->getMessageId() ? null : $this->messages->find($run->getMessageId());
            if (!$question instanceof Message) {
                return;
            }
            $replies = array_filter(
                $this->messages->findByTrackingId($question->getTrackingId()),
                static fn (Message $reply): bool => 'OUT' === $reply->getDirection() && $reply->getChatId() === $question->getChatId(),
            );
            // A card folds the text that a reply shows in full.
            $shown = array_map(static fn (Message $reply): string => trim($reply->getText()), $replies);
            $steps = array_map(
                static fn (array $step): array => '' !== trim($step['text'] ?? '') && in_array(trim($step['text']), $shown, true) ? [...$step, 'redundant' => true] : $step,
                $this->steps($run),
            );
            foreach ($replies as $reply) {
                self::redraw($reply, $steps);
            }
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('The step cards of a saved task run were not updated', [
                'run_id' => $run->getId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @param array<array-key, array<string, mixed>> $steps the cards by step
     */
    private static function redraw(Message $reply, array $steps): void
    {
        $raw = $reply->getMeta('task_plan');
        $plan = null !== $raw ? json_decode($raw, true) : null;
        if (!is_array($plan) || !is_array($plan['cards'] ?? null)) {
            return;
        }
        $plan['cards'] = self::redrawn($plan['cards'], $steps);
        $encoded = json_encode($plan, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (false !== $encoded && $encoded !== $raw) {
            $reply->setMeta('task_plan', $encoded);
        }
    }

    /**
     * @param array<array-key, mixed>                $cards
     * @param array<array-key, array<string, mixed>> $steps
     *
     * @return array<array-key, mixed>
     */
    private static function redrawn(array $cards, array $steps): array
    {
        foreach ($cards as $position => $card) {
            $step = is_array($card) && is_string($card['nodeId'] ?? null) ? $steps[$card['nodeId']] ?? null : null;
            if (null === $step) {
                continue;
            }
            if ($step['state'] !== ($card['state'] ?? null)) {
                unset($card['error']);
                $cards[$position] = [...$card, ...$step];
            } elseif (true === ($step['redundant'] ?? null)) {
                $cards[$position] = [...$card, 'redundant' => true];
            }
        }

        return $cards;
    }

    /**
     * @return array<array-key, array{nodeId: string, state: string, text?: string}&array<string, mixed>> the cards by step
     */
    private function steps(SavedTaskRun $run): array
    {
        return null === $run->getMessageId() ? [] : array_column($this->plans->loadCards($run->getMessageId()), null, 'nodeId');
    }
}
