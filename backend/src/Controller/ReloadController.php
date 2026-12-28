<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\ReloadChargeView;
use App\DTO\ReloadSettingsView;
use App\Entity\User;
use App\Service\Auth\TokenService;
use App\Service\Billing\Reload\AutoReloadTrigger;
use App\Service\Billing\Reload\ReloadCharger;
use App\Service\Billing\Reload\ReloadOutcome;
use App\Service\Billing\Reload\ReloadOverview;
use App\Service\Billing\Reload\ReloadRefused;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Billing\Reload\ReloadSettingsRejected;
use App\Service\Client\ClientContextResolver;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The person's own budget reload: the amount one reload buys, whether the
 * budget may be reloaded without a click, and the reload by hand.
 *
 * Every route acts on the signed-in account only and takes no id. They
 * need the person's own session: an API key is refused before it gets here
 * ({@see \App\Security\ApiKeyScope::isSessionOnly()}), because switching
 * the automatic reload on is a consent to charges, and a reload is a
 * charge. For the same reason an administrator acting as the person may
 * switch the automatic reload off, and neither change anything else in the
 * settings nor charge a reload.
 * Reading is {@see ReloadOverview}, changing is {@see ReloadSettingsChange},
 * charging is {@see ReloadCharger}. The two charging routes are refused
 * inside the mobile app, where purchases go through the app store. Ending
 * an open reload charges nothing and is refused to nobody who is signed in.
 * The reloads a person had are {@see ReloadRecordsController}.
 */
#[Route('/api/v1/subscription/reload')]
#[OA\Tag(name: 'Subscription')]
final class ReloadController extends AbstractController
{
    /** The code of a change an administrator may not make while acting as the person. */
    public const IMPERSONATION = 'IMPERSONATION';

    /** The numbers a person can store, each with the code of a value that cannot be read. */
    private const NUMBERS = [
        'amount_eur' => ReloadSettingsRejected::AMOUNT_INVALID,
        'trigger_eur' => ReloadSettingsRejected::TRIGGER_INVALID,
        'max_per_period' => ReloadSettingsRejected::PER_PERIOD_INVALID,
    ];

    public function __construct(
        private readonly ReloadOverview $overview,
        private readonly ReloadSettingsChange $change,
        private readonly ReloadCharger $charger,
        private readonly ClientContextResolver $clients,
        private readonly AutoReloadTrigger $trigger,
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
     * Stores the amount, the automatic switch, the number of automatic
     * reloads a billing month may have, the budget left at which one
     * starts, or several of them. A field that is left out stays as it is.
     */
    #[Route('', name: 'subscription_reload_save', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/subscription/reload',
        summary: 'Choose the reload amount, when and how often the budget reloads by itself, and switch the automatic reload on or off',
        description: 'Switching the automatic reload on is the consent to automatic charges; its time, the subscription it is given under and the number of reloads a billing month shown with it (cap) are stored. Switching it off is always accepted and removes the consent. An amount, trigger_eur or max_per_period sent without auto while the answer reads auto as false (the payment of the subscription is open or failed, the consent was given under another subscription, or the stored amount is under the minimum) stores the automatic reload as off and removes the consent, so it never comes back with an amount, a threshold or a number of reloads the person did not agree to be charged without a click. Nothing is charged by this call. An API key cannot call it, and an administrator acting as the person can only switch it off.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'amount_eur', type: 'integer', example: 30, description: 'Whole euros, inside limits.min_eur and limits.max_eur'),
                new OA\Property(property: 'auto', type: 'boolean', example: true, description: 'true agrees to reloads without a click, of the amount stored or sent with it; false withdraws that'),
                new OA\Property(property: 'max_per_period', type: 'integer', example: 5, description: 'How many automatic reloads one billing month may have at most: a whole number from 1 to limits.max_per_period'),
                new OA\Property(property: 'trigger_eur', type: 'integer', example: 5, description: 'The budget left, in whole euros, at or under which an automatic reload starts: at least 1 and less than the reload amount as it applies after this call'),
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
        description: 'Called with an API key: the reload settings need the signed-in person. Or IMPERSONATION: an administrator acting as this person sent an amount, trigger_eur, max_per_period or auto true; only switching auto off is accepted then. Or NATIVE_CHANNEL_REQUIRES_IAP: the same four from inside the mobile app, where a store sells',
        content: new OA\JsonContent(
            required: ['error'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'End the administrator session first. Only the person can agree to charges.'),
                new OA\Property(property: 'code', type: 'string', enum: ['IMPERSONATION', 'NATIVE_CHANNEL_REQUIRES_IAP'], example: 'IMPERSONATION'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 409,
        description: 'PAYER_NOT_STRIPE: an app store or a partner bills this account; it can only switch auto off. RELOAD_NEEDS_SAVED_CARD: the automatic reload needs a running Stripe subscription whose payment is settled and did not fail. RELOAD_AMOUNT_NOT_SET: auto was switched on without an amount, and the plan has no default reload; send amount_eur with it',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'An automatic reload needs a saved card. Without one the budget can be reloaded by hand.'),
                new OA\Property(property: 'code', type: 'string', enum: ['PAYER_NOT_STRIPE', 'RELOAD_NEEDS_SAVED_CARD', 'RELOAD_AMOUNT_NOT_SET'], example: 'RELOAD_NEEDS_SAVED_CARD'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 422,
        description: 'RELOAD_AMOUNT_TOO_LOW: under the smallest amount, also when auto is switched on over a stored amount that is. RELOAD_AMOUNT_INVALID: over the largest amount, or not a whole number (null included). RELOAD_MAX_PER_PERIOD_INVALID: max_per_period is not a whole number from 1 to limits.max_per_period (null included), or the install starts no automatic reloads. RELOAD_TRIGGER_INVALID: trigger_eur is not a whole number of at least 1 and less than the reload amount (null included)',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'The reload amount must be at least 10 euros.'),
                new OA\Property(property: 'code', type: 'string', enum: ['RELOAD_AMOUNT_TOO_LOW', 'RELOAD_AMOUNT_INVALID', 'RELOAD_MAX_PER_PERIOD_INVALID', 'RELOAD_TRIGGER_INVALID'], example: 'RELOAD_AMOUNT_TOO_LOW'),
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
            return $this->json(['error' => 'Send a JSON object with amount_eur, trigger_eur, max_per_period (whole numbers), auto (true or false), or several of them'], Response::HTTP_BAD_REQUEST);
        }
        // Giving the consent, or changing what it is for, is what only the person may do. Withdrawing it is not.
        $consents = [] !== array_intersect_key($data, self::NUMBERS) || true === ($data['auto'] ?? null);
        // An administrator acting as the person may withdraw the consent, but not give it or change what it is for.
        if ($consents && null !== $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE)) {
            return $this->json(['error' => 'End the administrator session first. Only the person can agree to charges.', 'code' => self::IMPERSONATION], Response::HTTP_FORBIDDEN);
        }
        // Inside the mobile app a store sells: no charge on a card is agreed to there. Switching off still works.
        if ($consents && $this->clients->fromRequest($request)->isMobileApp) {
            return $this->json(['error' => 'In-app purchases are handled through the app store on this device.', 'code' => 'NATIVE_CHANNEL_REQUIRES_IAP'], Response::HTTP_FORBIDDEN);
        }
        // A number that is sent as null is refused, not read as left out.
        foreach (self::NUMBERS as $field => $code) {
            if (\array_key_exists($field, $data) && null === $data[$field]) {
                return $this->json(['error' => \sprintf('%s must be a whole number.', $field), 'code' => $code], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        try {
            $this->change->apply($user, $data['amount_eur'] ?? null, $data['auto'] ?? null, $data['max_per_period'] ?? null, $data['trigger_eur'] ?? null);
        } catch (ReloadSettingsRejected $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        }
        // The budget may be low already: an account that just agreed is checked once, without waiting for usage.
        if ($consents) {
            $this->trigger->afterConsent($user);
        }

        return $this->show($user);
    }

    /**
     * Starts a reload and charges it once. The body repeats the amount the
     * person saw on the button, so a click never charges another sum.
     */
    #[Route('/now', name: 'subscription_reload_now', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/reload/now',
        summary: 'Reload the usage budget now, with one Stripe invoice',
        description: 'Charges the saved card or Link method of the running Stripe subscription once, with the person present. An account without one gets the invoice to pay on its page (state action_required). A reload by hand does not count against the monthly cap of automatic reloads. The credit is the amount excluding tax. An API key cannot call it.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['amount_eur'],
            properties: [
                new OA\Property(property: 'amount_eur', type: 'integer', example: 10, description: 'The amount shown to the person: amount_eur of GET /api/v1/subscription/reload. Refused when another amount applies by now'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Where the reload stands: paid, waiting for the person, declined, or still settling',
        content: new OA\JsonContent(ref: new Model(type: ReloadChargeView::class))
    )]
    #[OA\Response(response: 400, description: 'The body is not a JSON object with amount_eur as a whole number')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key, from inside the mobile app (NATIVE_CHANNEL_REQUIRES_IAP), or by an administrator acting as the person (IMPERSONATION). Nothing was charged')]
    #[OA\Response(
        response: 409,
        description: 'PAYER_NOT_STRIPE: an app store or a partner bills this account. RELOAD_PLAN_UNLIMITED: the plan has no usage limit. RELOAD_AMOUNT_NOT_SET: the plan has no default reload and the account has stored no amount (PUT /api/v1/subscription/reload); nothing was sent to the payment provider. RELOAD_AMOUNT_CHANGED: another amount applies now. RELOAD_ALREADY_OPEN: a reload is in flight; finish or retry it. RELOAD_ENDED: another request ended this reload while it was being made; nothing was charged. RELOAD_TAX_LOCATION_MISSING: the payment provider works out the tax and has no billing address of the customer; the reload was ended, nothing was charged, and the person adds an address in the customer portal (POST /api/v1/subscription/portal) before reloading again',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'A reload is already open. Finish or retry that one first.'),
                new OA\Property(property: 'code', type: 'string', enum: ['PAYER_NOT_STRIPE', 'RELOAD_PLAN_UNLIMITED', 'RELOAD_AMOUNT_NOT_SET', 'RELOAD_AMOUNT_CHANGED', 'RELOAD_ALREADY_OPEN', 'RELOAD_ENDED', 'RELOAD_TAX_LOCATION_MISSING'], example: 'RELOAD_ALREADY_OPEN'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 502, description: 'RELOAD_GATEWAY_UNAVAILABLE: the payment provider did not answer. Nothing was credited')]
    #[OA\Response(response: 503, description: 'STRIPE_NOT_CONFIGURED: billing is not set up on this install')]
    public function now(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $amount = $this->body($request)['amount_eur'] ?? null;
        if ($user instanceof User && !\is_int($amount)) {
            return $this->json(['error' => 'Send a JSON object with amount_eur, the whole euros shown to the person'], Response::HTTP_BAD_REQUEST);
        }

        return $this->charge($request, $user, fn (User $person): ReloadOutcome => $this->charger->now($person, (int) $amount));
    }

    /**
     * Asks how a reload stands and charges it once more when it is still
     * open. The body repeats the amount the person saw on the button, and
     * names the reload the app started.
     */
    #[Route('/retry', name: 'subscription_reload_retry', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/reload/retry',
        summary: 'Ask how a reload stands, and charge it once more while it is open',
        description: 'With reload_id the answer is about that reload of the account: paid, whoever booked the payment, or given up (state none), and nothing is charged for a reload that is closed. An open reload is charged once with the payment method that is saved now, for the amount it was started with, which amount_eur has to confirm. A reload whose invoice was paid in the meantime is credited; one whose invoice was voided is given up (state none). A reload that another request is still making is left alone and reported as pending. Nothing is retried without this call. An API key cannot call it.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['amount_eur'],
            properties: [
                new OA\Property(property: 'amount_eur', type: 'integer', example: 10, description: 'The amount shown to the person: reload_amount_eur of GET /api/v1/subscription/reload, or amount_eur of the last answer to reload/now or reload/retry. Refused when the open reload charges another amount'),
                new OA\Property(property: 'reload_id', type: 'integer', format: 'int64', example: 4711, description: 'The reload the app asks about: reload_id of GET /api/v1/subscription/reload or of the last answer. Left out, the open reload of the account is meant'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Where the reload stands after this attempt',
        content: new OA\JsonContent(ref: new Model(type: ReloadChargeView::class))
    )]
    #[OA\Response(response: 400, description: 'The body is not a JSON object with amount_eur as a whole number, or reload_id is not one')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key, from inside the mobile app (NATIVE_CHANNEL_REQUIRES_IAP), or by an administrator acting as the person (IMPERSONATION). Nothing was charged')]
    #[OA\Response(
        response: 409,
        description: 'PAYER_NOT_STRIPE: an app store or a partner bills this account. NO_OPEN_RELOAD: the account has no reload to ask about: none is open, or reload_id names none of its reloads. RELOAD_AMOUNT_CHANGED: the open reload charges another amount than amount_eur',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'There is no reload to ask about.'),
                new OA\Property(property: 'code', type: 'string', enum: ['PAYER_NOT_STRIPE', 'NO_OPEN_RELOAD', 'RELOAD_AMOUNT_CHANGED'], example: 'NO_OPEN_RELOAD'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 502, description: 'RELOAD_GATEWAY_UNAVAILABLE: the payment provider did not answer. Nothing was credited')]
    #[OA\Response(response: 503, description: 'STRIPE_NOT_CONFIGURED: billing is not set up on this install')]
    public function retry(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $body = $this->body($request);
        $amount = $body['amount_eur'] ?? null;
        $reloadId = $body['reload_id'] ?? null;
        if ($user instanceof User && (!\is_int($amount) || (null !== $reloadId && !\is_int($reloadId)))) {
            return $this->json(['error' => 'Send a JSON object with amount_eur, the whole euros shown to the person, and reload_id, the reload the question is about'], Response::HTTP_BAD_REQUEST);
        }

        return $this->charge($request, $user, fn (User $person): ReloadOutcome => $this->charger->retry($person, (int) $amount, \is_int($reloadId) ? $reloadId : null));
    }

    /**
     * Ends an open reload the person does not want to pay. Nothing is
     * charged by this call, so the mobile app and an administrator acting
     * as the person may make it: it takes an invoice back, and the
     * automatic reload with its consent.
     */
    #[Route('/cancel', name: 'subscription_reload_cancel', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/reload/cancel',
        summary: 'End an open reload without paying it',
        description: 'Takes the invoice of a reload back that failed or waits for the person, frees the account for a new reload, and switches the automatic reload of the account off with its consent, so nothing is charged afterwards until the person says so. A reload whose invoice turns out paid is credited instead (state paid). A reload that is closed already is reported as it stands, and nothing changes. Nothing is charged. An API key cannot call it.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'reload_id', type: 'integer', format: 'int64', example: 4711, description: 'The reload to end: reload_id of GET /api/v1/subscription/reload. Left out, the open reload of the account is meant'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Where the reload stands now: none when it was ended, paid when its invoice was paid after all',
        content: new OA\JsonContent(ref: new Model(type: ReloadChargeView::class))
    )]
    #[OA\Response(response: 400, description: 'reload_id is sent and is not a whole number')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key. Ending a reload needs the signed-in person')]
    #[OA\Response(
        response: 409,
        description: 'NO_OPEN_RELOAD: the account has no reload to end: none is open, or reload_id names none of its reloads. RELOAD_IN_PROGRESS: the payment of the reload is still being processed; ask again with reload/retry',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'There is no reload to ask about.'),
                new OA\Property(property: 'code', type: 'string', enum: ['NO_OPEN_RELOAD', 'RELOAD_IN_PROGRESS'], example: 'NO_OPEN_RELOAD'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 502, description: 'RELOAD_GATEWAY_UNAVAILABLE: the payment provider did not answer. The reload stays open')]
    #[OA\Response(response: 503, description: 'STRIPE_NOT_CONFIGURED: billing is not set up on this install')]
    public function cancel(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        $body = $this->body($request);
        $reloadId = $body['reload_id'] ?? null;
        if (null !== $reloadId && !\is_int($reloadId)) {
            return $this->json(['error' => 'Send reload_id as a whole number, or leave it out to end the open reload'], Response::HTTP_BAD_REQUEST);
        }
        try {
            return $this->json($this->charger->cancel($user, $reloadId)->toArray());
        } catch (ReloadRefused $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        }
    }

    /**
     * The JSON object a charging call was sent, or an empty array when the
     * body is none.
     *
     * @return array<array-key, mixed>
     */
    private function body(Request $request): array
    {
        try {
            $data = json_decode($request->getContent(), true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($data) ? $data : [];
    }

    /**
     * Runs one charging call for the signed-in person and turns its result
     * or its refusal into the response.
     *
     * @param callable(User): ReloadOutcome $reload
     */
    private function charge(Request $request, ?User $user, callable $reload): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        if ($this->clients->fromRequest($request)->isMobileApp) {
            return $this->json(['error' => 'In-app purchases are handled through the app store on this device.', 'code' => 'NATIVE_CHANNEL_REQUIRES_IAP'], Response::HTTP_FORBIDDEN);
        }
        // A reload charges the person; only they agree to that, as to the automatic reload.
        if (null !== $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE)) {
            return $this->json(['error' => 'End the administrator session first. Only the person can agree to charges.', 'code' => self::IMPERSONATION], Response::HTTP_FORBIDDEN);
        }
        try {
            return $this->json($reload($user)->toArray());
        } catch (ReloadRefused $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        }
    }
}
