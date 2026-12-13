<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Model;
use App\Model\ModelClass;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\NoModelInPlanException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the seat of an account reaches the model a provider is about to
 * answer a chat call with when the call names none.
 *
 * A step that finds no usable model for the account sends its call without
 * one, and the provider answers with the model it picks by itself. Nobody
 * was asked about that model. This class is asked about it before the
 * call. The model is known by its chat row in the catalog. A model without
 * a row has no price, and a model without a price is regular.
 *
 * A refused call means the installation has no usable model in the classes
 * of the seat, which an operator has to know. The first refusal of a
 * request is logged as a warning with the seat and its classes, the later
 * ones of the same request are not.
 *
 * It answers "reached" for every account while the seat rule does not act,
 * and for every account whose level the rule does not limit, without a
 * lookup.
 */
final class SeatChatCall implements ResetInterface
{
    private const CAPABILITY = 'CHAT';

    private const TAG = 'chat';

    /** Whether this request already logged that the seat has no usable model. */
    private bool $warned = false;

    public function __construct(
        private readonly SeatModelPolicy $policy,
        private readonly ModelRepository $models,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** A new request logs its first refusal again. */
    public function reset(): void
    {
        $this->warned = false;
    }

    /**
     * The refusal for a model the seat of the account does not reach, or
     * null when the call may go ahead.
     *
     * @param string $provider the name the provider reports, in any case
     * @param string $model    the model the provider would answer with
     */
    public function refusal(?int $userId, string $provider, string $model): ?NoModelInPlanException
    {
        $seat = $this->policy->limitedSeatOf($userId);
        if (null === $seat) {
            return null;
        }

        $id = $this->models->findIdByServiceProviderIdAndTag($provider, $model, self::TAG);
        $row = null === $id ? null : $this->models->find($id);
        $reached = $row instanceof Model
            ? $this->policy->allowsAccount($userId, $row, self::CAPABILITY)
            : $this->policy->allowsUnlisted($userId);
        if ($reached) {
            return null;
        }

        if (!$this->warned) {
            $this->warned = true;
            $this->logger->warning('No usable model in the classes of the {seat} seat: a call without a model was stopped before the provider.', [
                'seat' => $seat,
                'classes' => array_map(static fn (ModelClass $class): string => $class->value, $this->policy->classesFor($seat) ?? []),
                'user_id' => $userId,
                'provider' => $provider,
                'model' => $model,
            ]);
        }

        return new NoModelInPlanException($model);
    }
}
