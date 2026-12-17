<?php

declare(strict_types=1);

namespace App\AI\Pipeline\Hook;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallHookInterface;
use App\AI\Pipeline\AiCallRefusal;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\AsAiCallHook;
use App\Service\Billing\SeatChatCall;

/**
 * Stops a chat call that names no model before it runs on the model the
 * provider picks by itself, when the seat of the account does not reach
 * that model (priority 850: after the request stamp, before the limits).
 *
 * Whoever names a model has asked the seat about it. A call without a
 * model was never asked: a step sends one when it found no usable model
 * for the account, and the facade fills in the model of the provider. Here
 * is the one place every such call passes, so here the seat is asked about
 * that model. A refused call ends as a refusal of the pipeline, with the
 * refusal of the seat as its cause, and no request goes to the provider.
 *
 * A call that carries the catalog row of its model names its model, like
 * one that carries the model id. Media, speech and embedding calls are
 * left alone: no plan limits their models. Reading a picture asks the seat
 * in its own walk over the providers
 * ({@see \App\Service\Billing\SeatVisionCall}).
 *
 * While the seat rule does not act, and for an account whose level it does
 * not limit, every call passes unchanged.
 */
#[AsAiCallHook(priority: 850, blocking: true, budgetMs: 50)]
final readonly class SeatModelHook implements AiCallHookInterface
{
    /** The reason of the refusal, as the pipeline names a refusal by policy. */
    private const REASON = 'policy';

    public function __construct(
        private SeatChatCall $seat,
    ) {
    }

    /**
     * Passes every call that is no chat call, and every chat call that
     * names its model. Any other is asked about with the model the facade
     * reported for the provider, and ends here when the seat refuses it.
     */
    public function before(AiCall $call): AiCall|AiCallRefusal
    {
        if (!\in_array($call->capability, [AiCapability::Chat, AiCapability::ChatStream], true) || self::namesItsModel($call)) {
            return $call;
        }

        $refusal = $this->seat->refusal($call->context->userId, $call->provider, (string) $call->model);
        if (null === $refusal) {
            return $call;
        }

        return new AiCallRefusal(
            self::REASON,
            $refusal->getMessage(),
            $call->provider,
            new AiCallRefusedException(self::REASON, $refusal->getMessage(), $call->provider, $refusal),
        );
    }

    public function after(AiCall $call, AiCallResult $result): void
    {
    }

    /** Whether the caller chose the model of the call: by its id, or by its catalog row. */
    private static function namesItsModel(AiCall $call): bool
    {
        $named = $call->options->providerOptions['model'] ?? null;

        return null !== $call->options->modelId || (\is_string($named) && '' !== trim($named));
    }
}
