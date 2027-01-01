<?php

declare(strict_types=1);

namespace App\Service\Api;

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

    /**
     * The message limit alone, for a request whose budget is known already.
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public static function checkLimit(RateLimitService $rateLimitService, User $user, string $action): void
    {
        try {
            SpendAdmission::limit($rateLimitService, $user, $action);
        } catch (RateLimitExceededException $e) {
            throw OpenAiGatewayException::rateLimited($e);
        }
    }
}
