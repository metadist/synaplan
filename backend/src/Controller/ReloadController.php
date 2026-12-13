<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\ReloadSettingsView;
use App\Entity\User;
use App\Service\Auth\TokenService;
use App\Service\Billing\Reload\ReloadOverview;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Billing\Reload\ReloadSettingsRejected;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The person's own budget reload: the amount one reload buys, and whether
 * the budget may be reloaded without a click.
 *
 * Both routes act on the signed-in account only and take no id. They need
 * the person's own session: an API key is refused before it gets here
 * ({@see \App\Security\ApiKeyScope::isSessionOnly()}), because switching
 * the automatic reload on is a consent to charges. For the same reason an
 * administrator acting as the person may switch it off and change nothing
 * else. Reading is {@see ReloadOverview}, changing is
 * {@see ReloadSettingsChange}. Nothing is charged here.
 */
#[Route('/api/v1/subscription/reload')]
#[OA\Tag(name: 'Subscription')]
final class ReloadController extends AbstractController
{
    /** The code of a change an administrator may not make while acting as the person. */
    public const IMPERSONATION = 'IMPERSONATION';

    public function __construct(
        private readonly ReloadOverview $overview,
        private readonly ReloadSettingsChange $change,
    ) {
    }

    #[Route('', name: 'subscription_reload_get', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/reload',
        summary: 'The signed-in account\'s reload settings and the state of its reload',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'The chosen amount, the automatic switch with its consent, the open reload, and the limits of this install',
        content: new OA\JsonContent(ref: new Model(type: ReloadSettingsView::class))
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key. The reload settings need the signed-in person')]
    public function show(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($this->overview->for($user));
    }

    /**
     * Stores the amount, the automatic switch, or both. A field that is
     * left out stays as it is.
     */
    #[Route('', name: 'subscription_reload_save', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/subscription/reload',
        summary: 'Choose the reload amount and switch the automatic reload on or off',
        description: 'Switching the automatic reload on is the consent to automatic charges; its time and the subscription it is given under are stored. Switching it off is always accepted and removes the consent. Nothing is charged by this call. An API key cannot call it, and an administrator acting as the person can only switch it off.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'amount_eur', type: 'integer', example: 30, description: 'Whole euros, inside limits.min_eur and limits.max_eur'),
                new OA\Property(property: 'auto', type: 'boolean', example: true, description: 'true agrees to reloads without a click, of the amount stored or sent with it; false withdraws that'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The settings as they apply now',
        content: new OA\JsonContent(ref: new Model(type: ReloadSettingsView::class))
    )]
    #[OA\Response(response: 400, description: 'The body is not a JSON object, or auto is sent and is not a boolean (null included)')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(
        response: 403,
        description: 'Called with an API key: the reload settings need the signed-in person. Or IMPERSONATION: an administrator acting as this person sent an amount or auto true; only switching auto off is accepted then',
        content: new OA\JsonContent(
            required: ['error'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'End the administrator session first. Only the person can agree to charges.'),
                new OA\Property(property: 'code', type: 'string', enum: ['IMPERSONATION'], example: 'IMPERSONATION'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'PAYER_NOT_STRIPE: an app store or a partner bills this account; it can only switch auto off. RELOAD_NEEDS_SAVED_CARD: the automatic reload needs a running Stripe subscription whose payment is settled and did not fail',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'An automatic reload needs a saved card. Without one the budget can be reloaded by hand.'),
                new OA\Property(property: 'code', type: 'string', enum: ['PAYER_NOT_STRIPE', 'RELOAD_NEEDS_SAVED_CARD'], example: 'RELOAD_NEEDS_SAVED_CARD'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 422,
        description: 'RELOAD_AMOUNT_TOO_LOW: under the smallest amount, also when auto is switched on over a stored amount that is. RELOAD_AMOUNT_INVALID: over the largest amount, or not a whole number (null included)',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'The reload amount must be at least 10 euros.'),
                new OA\Property(property: 'code', type: 'string', enum: ['RELOAD_AMOUNT_TOO_LOW', 'RELOAD_AMOUNT_INVALID'], example: 'RELOAD_AMOUNT_TOO_LOW'),
            ],
            type: 'object'
        )
    )]
    public function save(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        try {
            $data = json_decode($request->getContent(), true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        // A field that is sent has its type: `"auto": null` is no boolean, and is not "left out".
        if (!\is_array($data) || ([] !== $data && array_is_list($data)) || (\array_key_exists('auto', $data) && !\is_bool($data['auto']))) {
            return $this->json(['error' => 'Send a JSON object with amount_eur (a whole number), auto (true or false), or both'], Response::HTTP_BAD_REQUEST);
        }
        // An administrator acting as the person may withdraw the consent, but not give it or change its amount.
        if (null !== $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE) && (\array_key_exists('amount_eur', $data) || true === ($data['auto'] ?? null))) {
            return $this->json(['error' => 'End the administrator session first. Only the person can agree to charges.', 'code' => self::IMPERSONATION], Response::HTTP_FORBIDDEN);
        }
        if (\array_key_exists('amount_eur', $data) && null === $data['amount_eur']) {
            return $this->json(['error' => 'The reload amount must be a whole number of euros.', 'code' => ReloadSettingsRejected::AMOUNT_INVALID], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->change->apply($user, $data['amount_eur'] ?? null, $data['auto'] ?? null);
        } catch (ReloadSettingsRejected $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        }

        return $this->show($user);
    }
}
