<?php

namespace App\Service\Message\Handler\Media;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Phase 5 of a media turn: the user's limit for the media type (IMAGES,
 * VIDEOS, AUDIOS) and, where billing enforces it, the monthly cost budget.
 * Media spend counts toward the budget here too, which also covers the
 * worker and multitask paths (the chat entry checks it first).
 */
final readonly class MediaTurnBudget
{
    public function __construct(
        private EntityManagerInterface $em,
        private RateLimitService $rateLimitService,
        private PremiumFeatureGate $premiumFeatureGate,
        private LoggerInterface $logger,
        private MediaJobService $jobs,
    ) {
    }

    public function user(Message $message): ?User
    {
        return $this->em->getRepository(User::class)->find($message->getUserId());
    }

    public function refusal(MediaTurnRequest $request, ?User $user): ?MediaRefusal
    {
        if (null === $user) {
            return null;
        }

        $mediaAction = $request->mediaAction();
        $rateLimitCheck = $this->withJobsBeingMade($user, $request->mediaType, $this->rateLimitService->checkLimit($user, $mediaAction));
        if (!$rateLimitCheck['allowed']) {
            $errorMessage = "Rate limit exceeded for {$mediaAction}. Used: {$rateLimitCheck['used']}/{$rateLimitCheck['limit']}";
            $this->logger->warning('MediaGenerationHandler: Rate limit exceeded', [
                'user_id' => $request->message->getUserId(),
                'action' => $mediaAction,
                'used' => $rateLimitCheck['used'],
                'limit' => $rateLimitCheck['limit'],
            ]);

            return new MediaRefusal($errorMessage, [
                'error' => 'rate_limit_exceeded',
                'action' => $mediaAction,
                'used' => $rateLimitCheck['used'],
                'limit' => $rateLimitCheck['limit'],
            ]);
        }

        // Cost-budget backstop: media spend (incl. the +markup) counts toward
        // the user's monthly budget. Primary enforcement is at the chat entry
        // (StreamController); this also covers worker/multitask media paths.
        if ($this->premiumFeatureGate->isCostBudgetEnforced()) {
            $budgetCheck = $this->rateLimitService->checkCostBudget($user);
            if (!$budgetCheck['allowed']) {
                $lang = $request->language();
                $budgetMessage = 'de' === $lang
                    ? 'Dein monatliches Nutzungsbudget ist aufgebraucht. Du kannst zusätzliches Guthaben in 100-EUR-Schritten aufladen, um weiterzumachen.'
                    : 'Your monthly usage budget is used up. You can top up in EUR 100 steps to keep generating.';

                return new MediaRefusal($budgetMessage, [
                    'error' => 'cost_budget_exceeded',
                    'code' => 'COST_BUDGET_EXCEEDED',
                    'limit_type' => 'monthly',
                    'budget' => $budgetCheck['budget'],
                    'used' => $budgetCheck['used_cost'],
                    'remaining' => $budgetCheck['remaining'],
                    'topup_available' => true,
                ]);
            }
        }

        return null;
    }

    /**
     * A medium that a job in the background makes counts against the plan
     * when the job ends: its usage row is written then. The jobs of the
     * account that are still being made are therefore held against what the
     * plan has left, so turns sent one after the other cannot start more
     * files than the plan pays for.
     *
     * @param array<string, mixed> $check the answer of the plan's own check
     *
     * @return array<string, mixed>
     */
    private function withJobsBeingMade(User $user, string $kind, array $check): array
    {
        $monthlyLeft = \is_int($check['remaining'] ?? null) ? $check['remaining'] : \PHP_INT_MAX;
        $hourly = \is_array($check['hourly'] ?? null) ? $check['hourly'] : [];
        $hourlyLeft = \is_int($hourly['remaining'] ?? null) ? $hourly['remaining'] : \PHP_INT_MAX;
        $left = min($monthlyLeft, $hourlyLeft);
        if (!($check['allowed'] ?? false) || \PHP_INT_MAX === $left) {
            return $check;
        }

        $beingMade = \count(array_filter(
            $this->jobs->findActiveForUser((int) $user->getId(), \PHP_INT_MAX),
            static fn (MediaJob $job): bool => $kind === $job->getType(),
        ));
        if ($beingMade < $left) {
            return $check;
        }

        // The refusal names the limit that is used up: the hour's when it is the tighter one.
        $reached = $hourlyLeft < $monthlyLeft ? $hourly + $check : $check;

        return ['allowed' => false, 'used' => (int) ($reached['used'] ?? 0) + $beingMade, 'remaining' => 0] + $reached;
    }
}
