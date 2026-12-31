<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Service\Auth\TokenService;
use App\Service\CodingClient\CodingClientConfig;
use App\Service\CodingClient\CodingClientSetup;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginKeys;
use App\Service\CodingClient\CodingLoginMovedException;
use App\Service\CodingClient\CodingLoginStatus;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Coding clients such as Kilo Code: what the app shows about connecting one,
 * the page where a person allows a terminal to sign in, and the configuration
 * the client loads with its key.
 *
 * No API key reaches the login routes
 * ({@see \App\Security\ApiKeyScope::isSessionOnly()}): a key must not be able
 * to make another key.
 */
#[OA\Tag(name: 'Coding clients')]
final readonly class CodingClientController
{
    public function __construct(
        private CodingClientConfig $config,
        private CodingClientSetup $setup,
        private CodingLogin $login,
        private CodingLoginKeys $keys,
    ) {
    }

    #[Route('/v1/coding/config', name: 'coding_client_config', methods: ['GET'])]
    #[OA\Get(
        path: '/v1/coding/config',
        operationId: 'codingClientConfig',
        summary: 'The configuration Kilo Code and OpenCode load from Synaplan',
        description: 'A Kilo Code / OpenCode configuration with Synaplan as provider: the coding models the account may use, with context window, output limit and price. Loaded by the client on every start after `kilo auth login`. An empty object when no model qualifies.',
        security: [['Bearer' => []], ['ApiKey' => []]],
        tags: ['Coding clients'],
        responses: [
            new OA\Response(response: 200, description: 'The configuration', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'model', type: 'string', example: 'synaplan/z-ai/glm-5.3', description: 'The model a new session starts with.'),
                    new OA\Property(property: 'small_model', type: 'string', example: 'synaplan/z-ai/glm-5.3-flash', description: 'The model for side jobs such as naming a session.'),
                    new OA\Property(property: 'provider', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'object')),
                ],
            )),
            new OA\Response(response: 401, description: 'Authentication required'),
        ],
    )]
    public function config(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return self::json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        return self::json((object) $this->config->forUser((int) $user->getId()));
    }

    #[Route('/api/v1/coding-client', name: 'coding_client_setup', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/coding-client',
        operationId: 'codingClientSetup',
        summary: 'How to connect Kilo Code to this Synaplan',
        security: [['CookieAuth' => []]],
        tags: ['Coding clients'],
        responses: [
            new OA\Response(response: 200, description: 'The setup', content: new OA\JsonContent(
                required: ['command', 'apiBaseUrl', 'model', 'sideJobModel', 'models'],
                properties: [
                    new OA\Property(property: 'command', type: 'string', example: 'kilo auth login https://web.synaplan.com'),
                    new OA\Property(property: 'apiBaseUrl', type: 'string', example: 'https://web.synaplan.com/v1'),
                    new OA\Property(property: 'model', type: 'string', nullable: true, example: 'z-ai/glm-5.3', description: 'The id of the model a new session starts with. Null when no model here is fit for coding.'),
                    new OA\Property(property: 'sideJobModel', type: 'string', nullable: true, example: 'z-ai/glm-5.3-flash', description: 'The id of the model for side jobs such as naming a session. The client keeps it when the person chooses another model.'),
                    new OA\Property(property: 'models', type: 'array', items: new OA\Items(
                        type: 'object',
                        required: ['id', 'name', 'provider', 'contextWindow', 'workingWindow', 'maxOutput', 'vision'],
                        properties: [
                            new OA\Property(property: 'id', type: 'string', example: 'z-ai/glm-5.3'),
                            new OA\Property(property: 'name', type: 'string', example: 'GLM 5.3'),
                            new OA\Property(property: 'provider', type: 'string', example: 'TensorX'),
                            new OA\Property(property: 'contextWindow', type: 'integer', example: 1048576),
                            new OA\Property(property: 'workingWindow', type: 'integer', example: 256000, description: 'Tokens of conversation after which the client condenses it.'),
                            new OA\Property(property: 'maxOutput', type: 'integer', example: 64000),
                            new OA\Property(property: 'vision', type: 'boolean', example: false),
                        ],
                    )),
                ],
            )),
            new OA\Response(response: 401, description: 'Not signed in'),
        ],
    )]
    public function setup(#[CurrentUser] ?User $user): JsonResponse
    {
        return $user instanceof User
            ? self::json($this->setup->forUser((int) $user->getId()))
            : self::json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
    }

    #[Route('/api/v1/coding-client/login', name: 'coding_client_login_show', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/coding-client/login',
        operationId: 'codingClientLoginShow',
        summary: 'Where the sign-in of a terminal stands',
        security: [['CookieAuth' => []]],
        tags: ['Coding clients'],
        parameters: [new OA\Parameter(name: 'code', in: 'query', required: true, schema: new OA\Schema(type: 'string'), example: '7K3MPQ9XWR2T')],
        responses: [
            new OA\Response(response: 200, description: 'The state', content: new OA\JsonContent(
                required: ['status', 'sameNetwork'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: CodingLoginStatus::class, example: 'waiting'),
                    new OA\Property(property: 'sameNetwork', type: 'boolean', nullable: true, example: true, description: 'Whether the terminal and this browser reach Synaplan from the same address. Null when that cannot be told.'),
                ],
            )),
            new OA\Response(response: 401, description: 'Not signed in'),
        ],
    )]
    public function show(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return self::json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        $code = strtoupper(trim((string) $request->query->get('code', '')));
        if (!CodingLogin::isCode($code)) {
            return self::json(['status' => CodingLoginStatus::Expired->value, 'sameNetwork' => null]);
        }

        return self::json([
            'status' => $this->login->status($code)->value,
            'sameNetwork' => $this->login->isSameNetwork($code, $request->getClientIp() ?? ''),
        ]);
    }

    #[Route('/api/v1/coding-client/login', name: 'coding_client_login_decide', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/coding-client/login',
        operationId: 'codingClientLoginDecide',
        summary: 'Allow or deny the sign-in of a terminal',
        description: 'Allowing it creates an API key for the models of this account, which the waiting terminal collects. Nothing changes when the answer is not 200.',
        security: [['CookieAuth' => []]],
        tags: ['Coding clients'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['code', 'approve'],
            properties: [
                new OA\Property(property: 'code', type: 'string', example: '7K3MPQ9XWR2T'),
                new OA\Property(property: 'approve', type: 'boolean', example: true),
                new OA\Property(property: 'sameNetwork', type: 'boolean', nullable: true, example: true, description: 'With `approve`: what the person was told about the network of the terminal, as `GET` answered it. Left out is the same as null.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Decided', content: new OA\JsonContent(
                required: ['status'],
                properties: [new OA\Property(property: 'status', type: 'string', enum: CodingLoginStatus::class, example: 'approved')],
            )),
            new OA\Response(response: 400, description: 'A field is missing or no true or false (invalid_request)'),
            new OA\Response(response: 401, description: 'Not signed in'),
            new OA\Response(response: 403, description: 'The plan has no API access, the address is not confirmed, or an administrator is acting as this person'),
            new OA\Response(response: 404, description: 'No terminal waits with this code, or it was decided before'),
            new OA\Response(response: 409, description: 'The account cannot hold another API key (api_key_limit), or the terminal is in another network than the person was told (network_changed): show the state again and let them decide again'),
            new OA\Response(response: 415, description: 'The body is not JSON'),
        ],
    )]
    public function decide(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return self::json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        if (null !== $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE)) {
            return self::json(['error' => 'impersonation'], Response::HTTP_FORBIDDEN);
        }
        if ('json' !== $request->getContentTypeFormat()) {
            return self::json(['error' => 'invalid_content_type'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $decision = json_decode($request->getContent(), true);
        $approve = $decision['approve'] ?? null;
        $shown = $decision['sameNetwork'] ?? null;
        if (!\is_array($decision) || !\is_string($decision['code'] ?? null) || !\is_bool($approve) || !(null === $shown || \is_bool($shown))) {
            return self::json(['error' => 'invalid_request'], Response::HTTP_BAD_REQUEST);
        }
        $code = strtoupper(trim($decision['code']));
        if (!CodingLogin::isCode($code) || CodingLoginStatus::Waiting !== $this->login->status($code)) {
            return self::json(['error' => 'unknown_code'], Response::HTTP_NOT_FOUND);
        }

        return $this->decided($code, $user, $approve, $request->getClientIp() ?? '', $shown);
    }

    private function decided(string $code, User $user, bool $approve, string $ip, ?bool $shown): JsonResponse
    {
        try {
            $decided = $approve ? $this->keys->approve($code, $user, $ip, $shown) : $this->login->deny($code);
        } catch (CodingLoginMovedException) {
            return self::json(['error' => 'network_changed'], Response::HTTP_CONFLICT);
        } catch (ApiKeyLimitReachedException $e) {
            return self::json(['error' => 'api_key_limit', 'limit' => $e->limit], Response::HTTP_CONFLICT);
        }

        return $decided
            ? self::json(['status' => ($approve ? CodingLoginStatus::Approved : CodingLoginStatus::Denied)->value])
            : self::json(['error' => 'unknown_code'], Response::HTTP_NOT_FOUND);
    }

    /** @param array<string, mixed>|object $data */
    private static function json(array|object $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
