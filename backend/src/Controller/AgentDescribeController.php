<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\Describe\AgentDescriber;
use App\Service\Agent\Describe\DescribedAgent;
use App\Service\Calendar\TimeZoneName;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'Agents')]
final class AgentDescribeController extends AbstractController
{
    public function __construct(
        private readonly AgentConfig $config,
        private readonly AgentDescriber $describer,
        private readonly RateLimiterFactoryInterface $agentDescribeLimiter,
    ) {
    }

    #[Route('/api/v1/agents/describe', name: 'api_agents_describe', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/agents/describe',
        summary: 'Create an agent draft from a sentence',
        description: 'Reads a plain description ("every morning at 7, mail me the open-source news") and creates an owner-only draft with a name, instructions, what starts it and where the result goes. Nothing runs before the draft is published. When the description cannot be read, it becomes the instructions of the draft as it was typed (openPoints: as_typed, or allowance_used when the plan has no message or budget left for the question to the model).',
        tags: ['Agents'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['text'],
                properties: [
                    new OA\Property(property: 'text', type: 'string', maxLength: AgentDescriber::TEXT_MAX, example: 'Every morning at 7, mail me the most important open-source news'),
                    new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'The zone the times are meant in. Without a known one the zone of the account applies, then UTC.', example: 'Europe/Berlin'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The draft was created',
                content: new OA\JsonContent(
                    required: ['success', 'agentId', 'openPoints'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'agentId', type: 'integer', example: 12),
                        new OA\Property(
                            property: 'mail',
                            type: 'object',
                            nullable: true,
                            description: 'Which mails the agent is meant for and what it does with them, while its mailbox is not chosen (connect_mailbox, choose_mailbox).',
                            required: ['instruction', 'from', 'contains'],
                            properties: [
                                new OA\Property(property: 'instruction', type: 'string', example: 'Name the amount and the due date.'),
                                new OA\Property(property: 'from', type: 'array', items: new OA\Items(type: 'string', example: '@example.com')),
                                new OA\Property(property: 'contains', type: 'array', items: new OA\Items(type: 'string', example: 'invoice')),
                            ]
                        ),
                        new OA\Property(property: 'openPoints', type: 'array', description: 'What the person still has to look at.', items: new OA\Items(type: 'string', enum: DescribedAgent::OPEN_POINTS), example: ['connect_mailbox']),
                    ]
                )
            ),
            new OA\Response(
                response: 400,
                description: 'There is no text, or it is too long',
                content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string', example: 'text must not be empty')])
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Agents are turned off'),
            new OA\Response(
                response: 429,
                description: 'Too many descriptions in a short time',
                content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string', example: 'Too many descriptions. Try again in a minute.')])
            ),
        ]
    )]
    public function describe(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->config->isEnabled((int) $user->getId())) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->agentDescribeLimiter->create('user:'.$user->getId())->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many descriptions. Try again in a minute.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = $request->toArray();
        $text = is_string($data['text'] ?? null) ? $data['text'] : '';
        try {
            $described = $this->describer->describe($user, $text, self::zone($data['timezone'] ?? null, $user));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'success' => true,
            'agentId' => $described->agent->getId(),
            'openPoints' => $described->openPoints,
            'mail' => $described->mail,
        ], Response::HTTP_CREATED);
    }

    private static function zone(mixed $asked, User $user): \DateTimeZone
    {
        $account = $user->getUserDetails()['timezone'] ?? null;

        return TimeZoneName::zone(is_string($asked) ? $asked : null)
            ?? TimeZoneName::zone(is_string($account) ? $account : null)
            ?? new \DateTimeZone('UTC');
    }
}
