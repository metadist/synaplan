<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Http\AddressBucket;
use App\Service\Http\ClientAddress;
use App\Service\Message\ContentModerationService;
use App\Service\Moderation\ContentNotReportableException;
use App\Service\Moderation\OwnContentReportException;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Reporting a chat from its public page (DSA Art. 16: anyone who sees content
 * a hosting service publishes can flag it). The visitor needs no account; an
 * address is optional and only used to tell them the decision. Signed-in
 * visitors report under their account.
 */
#[OA\Tag(name: 'Moderation')]
final class SharedChatReportController extends AbstractController
{
    public function __construct(
        private readonly ContentModerationService $moderationService,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $contentReportLimiter,
        private readonly RateLimiterFactoryInterface $contentReportAnonLimiter,
    ) {
    }

    #[Route('/api/v1/chats/shared/{token}/report', name: 'api_chats_shared_report', methods: ['POST'], requirements: ['token' => '[A-Za-z0-9_-]{1,128}'])]
    #[OA\Post(
        path: '/api/v1/chats/shared/{token}/report',
        summary: 'Report a publicly shared chat',
        tags: ['Moderation'],
        parameters: [new OA\Parameter(name: 'token', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['reason'],
            properties: [
                new OA\Property(property: 'reason', type: 'string', enum: ['spam', 'harassment', 'hate_speech', 'violence', 'sexual_content', 'csae', 'illegal', 'other'], example: 'harassment'),
                new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: 12345, description: 'A message of this chat; omit to report the chat as a whole'),
                new OA\Property(property: 'details', type: 'string', nullable: true, description: 'Optional free-text context (max 2000 chars)'),
                new OA\Property(property: 'email', type: 'string', format: 'email', nullable: true, description: 'Optional, for visitors without an account: where to send the decision'),
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Report received',
        content: new OA\JsonContent(
            required: ['success'],
            properties: [new OA\Property(property: 'success', type: 'boolean', example: true)]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid reason or email address, or the reporter owns the chat (code own_content)')]
    #[OA\Response(response: 404, description: 'The chat is not shared (any more), or the message is not part of it')]
    #[OA\Response(response: 429, description: 'Too many reports')]
    public function report(string $token, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $limiter = $user instanceof User
            ? $this->contentReportLimiter->create('user:'.$user->getId())
            : $this->contentReportAnonLimiter->create('ip:'.AddressBucket::of(ClientAddress::resolve($request)));
        if (!$limiter->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many reports. Please try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
        $messageId = is_int($body['messageId'] ?? null) && $body['messageId'] > 0 ? $body['messageId'] : null;
        $details = is_string($body['details'] ?? null) ? $body['details'] : null;
        $email = is_string($body['email'] ?? null) ? $body['email'] : null;

        try {
            $this->moderationService->reportPublicChat($token, $messageId, $user, $reason, $details, $email);
        } catch (ContentNotReportableException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (OwnContentReportException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => OwnContentReportException::CODE], Response::HTTP_BAD_REQUEST);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to store shared chat report', ['error' => $e->getMessage()]);

            return $this->json(['error' => 'Failed to store report'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // The report id stays with the operator: a visitor without an account
        // has nothing to look it up with.
        return $this->json(['success' => true], Response::HTTP_CREATED);
    }
}
