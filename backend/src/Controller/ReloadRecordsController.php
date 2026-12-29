<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\ReloadCardView;
use App\DTO\ReloadHistoryView;
use App\Entity\User;
use App\Service\Billing\Reload\ReloadRecords;
use App\Service\Billing\Reload\ReloadRefused;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What the billing page shows next to the reload settings: the reloads the
 * person had, the invoice of each, and their saved payment method.
 *
 * Every route acts on the signed-in account only and takes no id in its
 * path. Like the routes of {@see ReloadController} they need the person's
 * own session: an API key is refused before it gets here
 * ({@see \App\Security\ApiKeyScope::isSessionOnly()}). Nothing here charges
 * or changes anything, so an administrator acting as the person may read
 * all of it. The work is {@see ReloadRecords}.
 */
#[Route('/api/v1/subscription/reload')]
#[OA\Tag(name: 'Subscription')]
final class ReloadRecordsController extends AbstractController
{
    public function __construct(
        private readonly ReloadRecords $records,
    ) {
    }

    #[Route('/history', name: 'subscription_reload_history', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/reload/history',
        summary: 'The reloads of the signed-in account, newest first',
        description: 'The paid reloads and the one that is open, at most 24. A reload that was given up is not listed. Makes no call to the payment provider.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'The reloads, newest first',
        content: new OA\JsonContent(ref: new Model(type: ReloadHistoryView::class))
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key. The reloads need the signed-in person')]
    public function history(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json(['reloads' => $this->records->history($user)]);
    }

    /**
     * The page of the invoice of one reload. It is asked of the payment
     * provider at this moment, because a page it gave earlier stops working
     * after some weeks.
     */
    #[Route('/invoice', name: 'subscription_reload_invoice', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/reload/invoice',
        summary: 'The page of the invoice of one reload',
        description: 'Returns the address of the invoice page at the payment provider, where the person reads the invoice, downloads it, or pays it while it is open. The reload has to be one of the signed-in account.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['reload_id'],
            properties: [
                new OA\Property(property: 'reload_id', type: 'integer', format: 'int64', example: 4711, description: 'id of a reload in GET /api/v1/subscription/reload/history'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The page of the invoice',
        content: new OA\JsonContent(
            required: ['url'],
            properties: [
                new OA\Property(property: 'url', type: 'string', example: 'https://invoice.stripe.com/i/acct_1/test_abc'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 400, description: 'The body is not a JSON object with reload_id as a whole number')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key. The reloads need the signed-in person')]
    #[OA\Response(
        response: 404,
        description: 'RELOAD_INVOICE_NOT_FOUND: the account has no such reload, or the reload has no invoice with a page',
        content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'This account has no such reload, or the reload has no invoice to show.'),
                new OA\Property(property: 'code', type: 'string', enum: ['RELOAD_INVOICE_NOT_FOUND'], example: 'RELOAD_INVOICE_NOT_FOUND'),
            ],
            type: 'object'
        )
    )]
    #[OA\Response(response: 502, description: 'RELOAD_GATEWAY_UNAVAILABLE: the payment provider did not answer, and no page is stored for this reload')]
    public function invoice(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        try {
            $data = json_decode($request->getContent(), true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        $reloadId = \is_array($data) ? ($data['reload_id'] ?? null) : null;
        if (!\is_int($reloadId)) {
            return $this->json(['error' => 'Send a JSON object with reload_id, the id of one of your reloads'], Response::HTTP_BAD_REQUEST);
        }
        try {
            return $this->json(['url' => $this->records->invoiceUrl($user, $reloadId)]);
        } catch (ReloadRefused $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        }
    }

    #[Route('/card', name: 'subscription_reload_card', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/reload/card',
        summary: 'The saved payment method a reload of the signed-in account charges',
        description: 'Asked of the payment provider at this moment: the default method of the running Stripe subscription, else of the customer. Only a card or Link is charged for a reload. An account without a running Stripe subscription has none, and no call is made for it.',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'The saved method, or null when there is none',
        content: new OA\JsonContent(ref: new Model(type: ReloadCardView::class))
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 403, description: 'Called with an API key. The saved method needs the signed-in person')]
    public function card(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($this->records->card($user));
    }
}
