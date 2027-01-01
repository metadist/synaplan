<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Model;
use App\Entity\User;
use App\Security\FreeApiGatewayGuard;
use App\Security\ModelsOnlyKey;
use App\Service\Agent\AssistantAliasResolver;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\RateLimitService;
use App\Service\Usage\SpendAdmission;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admission check shared by every spending route of the OpenAI-compatible
 * gateway: the per-action rate limit (skipped when the Synaplan Demo gate
 * already applied its own limits) and the account's cost budget, which is
 * never skipped so the Demo account keeps a hard spend backstop in core.
 */
final class OpenAiGatewayAdmission
{
    /**
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public static function admit(RateLimitService $rateLimitService, Request $request, User $user, string $action): void
    {
        self::check($rateLimitService, $user, $action, FreeApiGatewayGuard::isGated($request));
    }

    /**
     * Refuses what the key of the request does not cover: one made for the
     * models alone names no assistant and uses none of Synaplan's tools.
     *
     * @throws OpenAiGatewayException 403 `insufficient_scope`
     */
    public static function assertCovered(Request $request, OpenAiChatCompletionRequest $parsed): void
    {
        $asksForMore = [] !== $parsed->flags->serverTools || str_starts_with((string) $parsed->model, AssistantAliasResolver::PREFIX);
        if ($asksForMore && ModelsOnlyKey::sent($request)) {
            throw OpenAiGatewayException::insufficientScope();
        }
    }

    /**
     * Admits a chat completion and says whether it is a step of a turn that
     * was counted before.
     *
     * One coding task takes tens of requests, one for each round of tool
     * calls. Counted as messages they would use up an hour's allowance within
     * a few tasks. So a request that only returns the result of a tool call
     * this account was given ({@see IssuedToolCalls}) is held by the cost
     * budget alone. Where the budget does not hold it, every request counts as
     * a message: the account has no budget, or Synaplan's own tools run, whose
     * web searches the budget does not see. The third case, a model that costs
     * nothing, is for {@see admitStep()}, once the model is known.
     *
     * @param list<string> $serverTools the Synaplan tools the caller asked for
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public static function admitTurn(RateLimitService $rateLimitService, IssuedToolCalls $issued, User $user, OpenAiChatCaller $caller, array $serverTools = []): bool
    {
        if (null !== $caller->returnedCall && !$caller->gated && [] === $serverTools) {
            $budget = $rateLimitService->checkCostBudget($user);
            if ((float) $budget['budget'] > 0 && $issued->takeReturn((int) $user->getId(), $caller->returnedCall)) {
                return $budget['allowed'] ? true : throw OpenAiGatewayException::budgetExhausted();
            }
        }
        self::check($rateLimitService, $user, 'MESSAGES', $caller->gated);

        return false;
    }

    /**
     * Whether a step {@see admitTurn()} let pass stays one on this model.
     * Tokens that cost nothing never use up a budget, so a step on such a
     * model counts as a message after all.
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public static function admitStep(RateLimitService $rateLimitService, User $user, Model $model): bool
    {
        if ($model->getPriceIn() > 0 || $model->getPriceOut() > 0) {
            return true;
        }
        self::check($rateLimitService, $user, 'MESSAGES', false);

        return false;
    }

    /**
     * @param bool $gated the Synaplan Demo gate already applied its own limits
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public static function check(RateLimitService $rateLimitService, User $user, string $action, bool $gated): void
    {
        try {
            if ($gated) {
                SpendAdmission::budget($rateLimitService, $user);
            } else {
                SpendAdmission::admit($rateLimitService, $user, $action);
            }
        } catch (RateLimitExceededException $e) {
            throw OpenAiGatewayException::rateLimited($e);
        } catch (BudgetExhaustedException) {
            throw OpenAiGatewayException::budgetExhausted();
        }
    }
}
