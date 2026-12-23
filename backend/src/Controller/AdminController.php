<?php

namespace App\Controller;

use App\Attribute\OpenApi\Iam\ConfirmManagedHeader;
use App\Attribute\OpenApi\Iam\ManagedAccountConflict;
use App\DTO\LevelChangeNotice;
use App\DTO\LevelGrantView;
use App\Entity\Prompt;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Model\AccountLevel;
use App\Model\AccountOrigin;
use App\Model\AdminUserSort;
use App\Model\ManagedAccountAction;
use App\Repository\ExternalIdentityRepository;
use App\Repository\PromptRepository;
use App\Repository\UseLogRepository;
use App\Repository\UserRepository;
use App\Service\Admin\AdminPeopleAccountService;
use App\Service\Iam\GroupService;
use App\Service\Iam\IamConfig;
use App\Service\Iam\ManagedAccountGuard;
use App\Service\Iam\UserDeletionService;
use App\Service\Usage\UsageStatsService;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/admin')]
#[OA\Tag(name: 'Admin')]
class AdminController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $userRepository,
        private PromptRepository $promptRepository,
        private UseLogRepository $useLogRepository,
        private UsageStatsService $usageStatsService,
        private UserDeletionService $userDeletionService,
        private IamConfig $iamConfig,
        private GroupService $groupService,
        private ExternalIdentityRepository $externalIdentityRepository,
        private LoggerInterface $logger,
        private AdminPeopleAccountService $peopleAccounts,
    ) {
    }

    /**
     * Get all users (admin only).
     */
    #[Route('/users', name: 'admin_get_users', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/users',
        summary: 'Get all users',
        description: 'Get list of all users (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'page',
        in: 'query',
        description: 'Page number',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1)
    )]
    #[OA\Parameter(
        name: 'limit',
        in: 'query',
        description: 'Items per page',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 50)
    )]
    #[OA\Parameter(
        name: 'search',
        in: 'query',
        description: 'Search by email',
        required: false,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(
        name: 'sort',
        in: 'query',
        description: 'newest: newest account first. lastActive: most recently active first, never active last. inactive: never active first, then the longest inactive.',
        required: false,
        schema: new OA\Schema(type: 'string', enum: AdminUserSort::VALUES, default: 'newest')
    )]
    #[OA\Parameter(
        name: 'origin',
        in: 'query',
        description: 'Only accounts that came through this kind of door. An unknown value lists every account.',
        required: false,
        schema: new OA\Schema(type: 'string', enum: AccountOrigin::VALUES)
    )]
    #[OA\Response(
        response: 200,
        description: 'List of users',
        content: new OA\JsonContent(
            required: ['users', 'total', 'page', 'limit'],
            properties: [
                new OA\Property(
                    property: 'users',
                    type: 'array',
                    items: new OA\Items(
                        type: 'object',
                        required: ['id', 'level', 'type', 'providerId', 'managed', 'origin', 'originRef', 'emailVerified', 'created', 'isAdmin', 'locale', 'lastActive', 'lastActiveVia'],
                        properties: [
                            new OA\Property(property: 'id', type: 'integer', example: 1),
                            new OA\Property(property: 'email', type: 'string', description: 'Email address or phone number (if no email available)', example: 'user@example.com', nullable: true),
                            new OA\Property(property: 'level', type: 'string', enum: AccountLevel::WITH_ANONYMOUS, example: 'PRO'),
                            new OA\Property(property: 'type', type: 'string', example: 'email'),
                            new OA\Property(property: 'providerId', type: 'string', example: 'email'),
                            new OA\Property(property: 'managed', description: 'Its sign-in manages the account (single sign-on); a change asks to confirm first', type: 'boolean', example: false),
                            new OA\Property(property: 'origin', type: 'string', enum: AccountOrigin::VALUES, description: 'How the account was created. Set once by the door that created it.', example: 'signup'),
                            new OA\Property(property: 'originRef', type: 'string', description: 'Which door of that kind: a sign-up method, an issuer, an integration, or the id of the administrator. `backfill` marks an estimate for an account from before origins were recorded.', example: 'google', nullable: true),
                            new OA\Property(property: 'emailVerified', type: 'boolean', example: true),
                            new OA\Property(property: 'created', type: 'string', format: 'date-time', example: '2024-01-15T10:30:00+00:00'),
                            new OA\Property(property: 'isAdmin', type: 'boolean', example: false),
                            new OA\Property(property: 'locale', type: 'string', example: 'en'),
                            new OA\Property(property: 'lastActive', type: 'integer', description: 'Unix time of the latest sign-in, token refresh, authenticated call or channel turn; null when the account was never active.', example: 1797267600, nullable: true),
                            new OA\Property(property: 'lastActiveVia', type: 'string', enum: AccountActivityChannel::VALUES, description: 'How the account was last active; null when it was never active.', example: 'web', nullable: true),
                            new OA\Property(
                                property: 'grants',
                                type: 'array',
                                description: 'Why the account has its level. The level is the highest of these.',
                                items: new OA\Items(ref: new Model(type: LevelGrantView::class)),
                            ),
                            new OA\Property(
                                property: 'groups',
                                type: 'array',
                                description: 'Present when IAM groups are enabled.',
                                items: new OA\Items(
                                    type: 'object',
                                    properties: [
                                        new OA\Property(property: 'id', type: 'integer'),
                                        new OA\Property(property: 'name', type: 'string'),
                                        new OA\Property(property: 'role', type: 'string'),
                                    ]
                                )
                            ),
                            new OA\Property(
                                property: 'identities',
                                type: 'array',
                                description: 'Present when IAM groups are enabled.',
                                items: new OA\Items(type: 'string', example: 'OIDC')
                            ),
                        ]
                    )
                ),
                new OA\Property(property: 'total', type: 'integer', example: 150),
                new OA\Property(property: 'page', type: 'integer', example: 1),
                new OA\Property(property: 'limit', type: 'integer', example: 50),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not authorized')]
    public function getUsers(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 50)));
        ['users' => $users, 'total' => $total] = $this->userRepository->findAdminPage(
            trim((string) $request->query->get('search', '')),
            AdminUserSort::fromQuery($request->query->get('sort')),
            ($page - 1) * $limit,
            $limit,
            AccountOrigin::tryFrom((string) $request->query->get('origin', '')),
        );

        $iamEnabled = $this->iamConfig->isGroupsEnabled((int) $user->getId());
        $groupsByUser = [];
        $identitiesByUser = [];
        if ($iamEnabled) {
            $userIds = array_values(array_filter(array_map(
                static fn (User $u): ?int => $u->getId(),
                $users,
            )));
            $groupsByUser = $this->groupService->groupsByUserIds($userIds);
            foreach ($this->externalIdentityRepository->findByUserIds($userIds) as $identity) {
                $identitiesByUser[$identity->getUserId()][] = $identity->badge();
            }
        }

        $usersData = $this->peopleAccounts->listRows($users, $iamEnabled, $groupsByUser, $identitiesByUser);

        return $this->json([
            'users' => $usersData,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    /**
     * Update user level (admin only).
     */
    #[Route('/users/search', name: 'admin_search_users', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/users/search',
        operationId: 'searchAdminUsers',
        summary: 'Search accounts by name or email',
        description: 'Admin-only lookup for adding people to a group. Matches the stored name and the email. This is not the public share picker and does not depend on the user-search flag.',
        tags: ['Admin'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: 'ada')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Matching accounts',
                content: new OA\JsonContent(
                    required: ['users'],
                    properties: [
                        new OA\Property(
                            property: 'users',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'email', 'displayName'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer', example: 4),
                                    new OA\Property(property: 'email', type: 'string', example: 'ada@example.com'),
                                    new OA\Property(property: 'displayName', type: 'string', example: 'Ada Lovelace'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 403, description: 'Admin access required'),
        ]
    )]
    public function searchUsers(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $query = trim((string) $request->query->get('q', ''));
        $users = $this->userRepository->searchByEmailOrName($query, 8);

        return $this->json([
            'users' => array_map(static fn (User $match): array => [
                'id' => (int) $match->getId(),
                'email' => $match->getMail(),
                'displayName' => $match->getDisplayName(),
            ], $users),
        ]);
    }

    #[Route('/users/{id}/level', name: 'admin_update_user_level', methods: ['PATCH'])]
    #[OA\Patch(
        path: '/api/v1/admin/users/{id}/level',
        summary: 'Update user level',
        description: 'Update user level (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'User ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['level'],
            properties: [
                new OA\Property(property: 'level', type: 'string', enum: AccountLevel::CODES, example: 'PRO'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'User level updated. level is the highest grant, which can be higher than the requested one.',
        content: new OA\JsonContent(
            required: ['success', 'user', 'notice'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'user',
                    type: 'object',
                    required: ['id', 'email', 'level', 'grants'],
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 2),
                        new OA\Property(property: 'email', type: 'string', example: 'user@example.com'),
                        new OA\Property(property: 'level', type: 'string', enum: AccountLevel::WITH_ANONYMOUS, example: 'BUSINESS'),
                        new OA\Property(property: 'grants', type: 'array', items: new OA\Items(ref: new Model(type: LevelGrantView::class))),
                    ]
                ),
                new OA\Property(
                    property: 'notice',
                    type: 'object',
                    nullable: true,
                    allOf: [new OA\Schema(ref: new Model(type: LevelChangeNotice::class))],
                ),
            ]
        )
    )]
    #[ConfirmManagedHeader]
    #[OA\Response(response: 400, description: 'Invalid level')]
    #[OA\Response(response: 403, description: 'Not authorized or cannot change own level')]
    #[OA\Response(response: 404, description: 'User not found')]
    #[ManagedAccountConflict('Cannot demote the last administrator')]
    public function updateUserLevel(
        int $id,
        Request $request,
        ManagedAccountGuard $managedAccounts,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = $this->userRepository->find($id);
        if (!$targetUser) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }
        $managedAccounts->assertConfirmed($user, $targetUser, $request, ManagedAccountAction::Level);

        $data = json_decode($request->getContent(), true);
        $newLevel = is_array($data) ? (string) ($data['level'] ?? '') : '';
        $previousLevel = $targetUser->getUserLevel();

        try {
            $result = $this->peopleAccounts->changeLevel($user, $targetUser, $newLevel, (string) $request->getClientIp());
        } catch (\InvalidArgumentException) {
            return $this->json(['error' => 'Invalid level'], Response::HTTP_BAD_REQUEST);
        }

        if ('conflict' === $result['outcome']) {
            return $this->json(['error' => 'Cannot demote the last administrator'], Response::HTTP_CONFLICT);
        }
        if ('forbidden' === $result['outcome']) {
            return $this->json(['error' => 'Cannot change your own level'], Response::HTTP_FORBIDDEN);
        }
        $this->logger->info('Admin updated user level', [
            'admin_id' => $user->getId(),
            'target_user_id' => $id,
            'old_level' => $previousLevel,
            'new_level' => $newLevel,
        ]);

        return $this->json([
            'success' => true,
            'user' => [
                'id' => $targetUser->getId(),
                'email' => $targetUser->getMail(),
                'level' => $targetUser->getUserLevel(),
                'grants' => $result['grants'],
            ],
            'notice' => $result['notice'],
        ]);
    }

    /**
     * Delete user (admin only).
     */
    #[Route('/users/accounts', name: 'admin_create_user_account', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/users/accounts',
        summary: 'Create a verified account',
        description: 'Creates a ready-to-use email/password account. The password is not stored in the audit log and is not emailed.',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'password', 'level'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'display_name', type: 'string'),
                new OA\Property(property: 'level', type: 'string', enum: AccountLevel::ASSIGNABLE),
                new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 8),
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Account created',
        content: new OA\JsonContent(
            required: ['success', 'user'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'user',
                    required: ['id', 'email', 'level', 'emailVerified', 'providerId'],
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 12),
                        new OA\Property(property: 'email', type: 'string', example: 'ada@example.com'),
                        new OA\Property(property: 'level', type: 'string', example: 'NEW'),
                        new OA\Property(property: 'emailVerified', type: 'boolean', example: true),
                        new OA\Property(property: 'providerId', type: 'string', example: 'local'),
                    ],
                    type: 'object',
                ),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid input', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    #[OA\Response(response: 403, description: 'Admin access required', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    public function createUserAccount(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }
        try {
            $created = $this->peopleAccounts->create(
                $user,
                (string) ($data['email'] ?? ''),
                (string) ($data['display_name'] ?? ''),
                (string) ($data['level'] ?? 'NEW'),
                (string) ($data['password'] ?? ''),
                (string) $request->getClientIp(),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => true, 'user' => $this->peopleUserPayload($created)], Response::HTTP_CREATED);
    }

    #[Route('/users/{id}/verify', name: 'admin_verify_user', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/admin/users/{id}/verify',
        summary: 'Mark an account email as verified',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(
        response: 200,
        description: 'Account verified',
        content: new OA\JsonContent(
            required: ['success', 'user'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'user',
                    required: ['id', 'email', 'level', 'emailVerified', 'providerId'],
                    properties: [
                        new OA\Property(property: 'id', type: 'integer'),
                        new OA\Property(property: 'email', type: 'string'),
                        new OA\Property(property: 'level', type: 'string'),
                        new OA\Property(property: 'emailVerified', type: 'boolean', example: true),
                        new OA\Property(property: 'providerId', type: 'string'),
                    ],
                    type: 'object',
                ),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Admin access required', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    #[OA\Response(response: 404, description: 'User not found', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    #[ConfirmManagedHeader]
    #[ManagedAccountConflict]
    public function verifyUser(int $id, Request $request, ManagedAccountGuard $managedAccounts, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }
        $target = $this->userRepository->find($id);
        if (!$target instanceof User) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }
        $managedAccounts->assertConfirmed($user, $target, $request, ManagedAccountAction::MarkVerified);
        $this->peopleAccounts->markVerified($user, $target, (string) $request->getClientIp());

        return $this->json(['success' => true, 'user' => $this->peopleUserPayload($target)]);
    }

    #[Route('/users/{id}/resend-verification', name: 'admin_resend_user_verification', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/admin/users/{id}/resend-verification',
        summary: 'Resend the verification email',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Email sent', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)]))]
    #[ManagedAccountConflict('Mail is not configured')]
    #[OA\Response(response: 403, description: 'Admin access required', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    #[OA\Response(response: 404, description: 'User not found', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string')]))]
    #[ConfirmManagedHeader]
    public function resendUserVerification(int $id, Request $request, ManagedAccountGuard $managedAccounts, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }
        $target = $this->userRepository->find($id);
        if (!$target instanceof User) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }
        $managedAccounts->assertConfirmed($user, $target, $request, ManagedAccountAction::ResendVerification);
        $result = $this->peopleAccounts->resendVerification($user, $target, (string) $request->getClientIp());
        if ('unconfigured' === $result) {
            return $this->json([
                'error' => 'Mail is not configured, so the verification email was not sent. Mark the account verified instead.',
            ], Response::HTTP_CONFLICT);
        }

        return $this->json(['success' => true]);
    }

    /**
     * @return array{id: int, email: string, level: string, emailVerified: bool, providerId: string}
     */
    private function peopleUserPayload(User $user): array
    {
        return [
            'id' => (int) $user->getId(),
            'email' => $user->getMail(),
            'level' => $user->getUserLevel(),
            'emailVerified' => $user->isEmailVerified(),
            'providerId' => $user->getProviderId(),
        ];
    }

    #[Route('/users/{id}', name: 'admin_delete_user', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/admin/users/{id}',
        summary: 'Delete user',
        description: 'Delete user account (admin only). An API key gets 409 account_in_use when the account is still used elsewhere.',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'User ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[ConfirmManagedHeader]
    #[OA\Response(response: 200, description: 'User deleted')]
    #[OA\Response(response: 403, description: 'Not authorized or cannot delete self')]
    #[OA\Response(response: 404, description: 'User not found')]
    #[ManagedAccountConflict('With an API key, the account is still used elsewhere (account_in_use)')]
    public function deleteUser(
        int $id,
        Request $request,
        ManagedAccountGuard $managedAccounts,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        if ($user->getId() === $id) {
            return $this->json(['error' => 'Cannot delete your own account'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = $this->userRepository->find($id);
        if (!$targetUser) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }
        $managedAccounts->assertConfirmed($user, $targetUser, $request, ManagedAccountAction::Delete);

        $this->logger->info('Admin initiated user deletion', [
            'admin_id' => $user->getId(),
            'target_user_id' => $id,
            'target_email' => $targetUser->getMail(),
        ]);

        try {
            $this->userDeletionService->deleteUser($targetUser);

            return $this->json(['success' => true, 'message' => 'User deleted']);
        } catch (\Throwable $e) {
            $this->logger->error('Admin user deletion failed', [
                'admin_id' => $user->getId(),
                'target_user_id' => $id,
                'exception' => $e,
            ]);

            return $this->json([
                'error' => 'Failed to delete user. Please contact support.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get all system prompts (admin only).
     */
    #[Route('/prompts', name: 'admin_get_prompts', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/prompts',
        summary: 'Get all system prompts',
        description: 'Get all system prompts (ownerId = 0) (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of prompts',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'prompts', type: 'array', items: new OA\Items(type: 'object')),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not authorized')]
    public function getSystemPrompts(
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $prompts = $this->promptRepository->findBy(['ownerId' => 0], ['topic' => 'ASC']);

        $promptsData = array_map(function (Prompt $p) {
            return [
                'id' => $p->getId(),
                'topic' => $p->getTopic(),
                'language' => $p->getLanguage(),
                'shortDescription' => $p->getShortDescription(),
                'prompt' => $p->getPrompt(),
                'selectionRules' => $p->getSelectionRules(),
            ];
        }, $prompts);

        return $this->json(['prompts' => $promptsData]);
    }

    /**
     * Update system prompt (admin only).
     */
    #[Route('/prompts/{id}', name: 'admin_update_prompt', methods: ['PATCH'])]
    #[OA\Patch(
        path: '/api/v1/admin/prompts/{id}',
        summary: 'Update system prompt',
        description: 'Update system prompt (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'path',
        description: 'Prompt ID',
        required: true,
        schema: new OA\Schema(type: 'integer')
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'prompt', type: 'string'),
                new OA\Property(property: 'shortDescription', type: 'string'),
                new OA\Property(property: 'selectionRules', type: 'string'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Prompt updated')]
    #[OA\Response(response: 403, description: 'Not authorized')]
    #[OA\Response(response: 404, description: 'Prompt not found')]
    public function updatePrompt(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $prompt = $this->promptRepository->find($id);
        if (!$prompt || 0 !== $prompt->getOwnerId()) {
            return $this->json(['error' => 'System prompt not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);

        if (isset($data['prompt'])) {
            $prompt->setPrompt($data['prompt']);
        }
        if (isset($data['shortDescription'])) {
            $prompt->setShortDescription($data['shortDescription']);
        }
        if (isset($data['selectionRules'])) {
            $prompt->setSelectionRules($data['selectionRules']);
        }

        $this->em->flush();

        $this->logger->info('Admin updated system prompt', [
            'admin_id' => $user->getId(),
            'prompt_id' => $id,
            'topic' => $prompt->getTopic(),
        ]);

        return $this->json([
            'success' => true,
            'prompt' => [
                'id' => $prompt->getId(),
                'topic' => $prompt->getTopic(),
                'language' => $prompt->getLanguage(),
                'shortDescription' => $prompt->getShortDescription(),
                'prompt' => $prompt->getPrompt(),
                'selectionRules' => $prompt->getSelectionRules(),
            ],
        ]);
    }

    /**
     * Get usage statistics (admin only).
     */
    #[Route('/usage-stats', name: 'admin_get_usage_stats', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/usage-stats',
        summary: 'Get usage statistics',
        description: 'Get system-wide usage statistics (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'period',
        in: 'query',
        description: 'Rolling window ending now: day = last 24 hours, week = last 7 days, month = last 30 days, all = no limit',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['day', 'week', 'month', 'all'], default: 'week')
    )]
    #[OA\Response(
        response: 200,
        description: 'Usage statistics',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'period', type: 'string'),
                new OA\Property(property: 'total_requests', type: 'integer'),
                new OA\Property(property: 'total_tokens', type: 'integer'),
                new OA\Property(property: 'total_cost', type: 'number'),
                new OA\Property(property: 'avg_latency', type: 'number', description: 'Mean latency in milliseconds of the calls whose latency was measured; 0 when none was', example: 1840.5),
                new OA\Property(property: 'byAction', type: 'object'),
                new OA\Property(property: 'byProvider', type: 'object'),
                new OA\Property(property: 'byModel', type: 'object'),
                new OA\Property(
                    property: 'topUsers',
                    type: 'array',
                    items: new OA\Items(
                        properties: [
                            new OA\Property(property: 'id', type: 'integer'),
                            new OA\Property(property: 'email', type: 'string'),
                            new OA\Property(property: 'level', type: 'string'),
                            new OA\Property(property: 'requests', type: 'integer'),
                            new OA\Property(property: 'tokens', type: 'integer'),
                            new OA\Property(property: 'cost', type: 'number'),
                        ],
                        type: 'object'
                    )
                ),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not authorized')]
    public function getUsageStats(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $period = $request->query->get('period', 'all');
        $stats = $this->usageStatsService->getOverallStats($period);

        return $this->json($stats);
    }

    /**
     * Get system overview (admin only).
     */
    #[Route('/overview', name: 'admin_get_overview', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/overview',
        summary: 'Get system overview',
        description: 'Get system-wide overview (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Response(
        response: 200,
        description: 'System overview',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'totalUsers', type: 'integer'),
                new OA\Property(property: 'usersByLevel', type: 'object'),
                new OA\Property(property: 'recentUsers', type: 'array', items: new OA\Items(type: 'object')),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not authorized')]
    public function getOverview(
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        // Total users
        $totalUsers = $this->userRepository->count([]);

        // Users by level
        $qb = $this->em->createQueryBuilder();
        $usersByLevel = $qb->select('u.userLevel as level, COUNT(u.id) as count')
            ->from('App\Entity\User', 'u')
            ->groupBy('u.userLevel')
            ->getQuery()
            ->getResult();

        $levelCounts = [];
        foreach ($usersByLevel as $row) {
            $levelCounts[$row['level']] = (int) $row['count'];
        }

        // Recent users (last 10)
        $recentUsers = $this->userRepository->findBy([], ['id' => 'DESC'], 10);
        $recentUsersData = array_map(function (User $u) {
            return [
                'id' => $u->getId(),
                'email' => $u->getMail(),
                'level' => $u->getUserLevel(),
                'created' => $u->getCreated(),
                'emailVerified' => $u->isEmailVerified(),
            ];
        }, $recentUsers);

        return $this->json([
            'totalUsers' => $totalUsers,
            'usersByLevel' => $levelCounts,
            'recentUsers' => $recentUsersData,
        ]);
    }

    /**
     * Get user registration analytics (admin only).
     */
    #[Route('/analytics/registrations', name: 'admin_get_registrations', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/analytics/registrations',
        summary: 'Get user registration analytics',
        description: 'Get user registration data over time (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin']
    )]
    #[OA\Parameter(
        name: 'period',
        in: 'query',
        description: 'Time period',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['7d', '30d', '90d', '1y', 'all'], default: '30d')
    )]
    #[OA\Parameter(
        name: 'groupBy',
        in: 'query',
        description: 'Group by',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['day', 'week', 'month'], default: 'day')
    )]
    #[OA\Response(
        response: 200,
        description: 'Registration analytics',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'timeline', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'byProvider', type: 'object'),
                new OA\Property(property: 'byType', type: 'object'),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Not authorized')]
    public function getRegistrationAnalytics(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user || !$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }

        $period = $request->query->get('period', '30d');
        $groupBy = $request->query->get('groupBy', 'day');

        // Calculate date range
        $now = new \DateTime();
        $since = match ($period) {
            '7d' => (clone $now)->modify('-7 days'),
            '30d' => (clone $now)->modify('-30 days'),
            '90d' => (clone $now)->modify('-90 days'),
            '1y' => (clone $now)->modify('-1 year'),
            default => new \DateTime('2020-01-01'), // All time
        };

        // Get all users within period
        $qb = $this->userRepository->createQueryBuilder('u');

        if ('all' !== $period) {
            $qb->where('u.created >= :since')
                ->setParameter('since', $since->format('Y-m-d H:i:s'));
        }

        $users = $qb->orderBy('u.created', 'ASC')
            ->getQuery()
            ->getResult();

        // Group by timeline
        $timeline = [];
        $byProvider = [];
        $byType = [];

        foreach ($users as $user) {
            $created = new \DateTime($user->getCreated());

            // Determine group key based on groupBy
            $groupKey = match ($groupBy) {
                'week' => $created->format('o-\WW'),
                'month' => $created->format('Y-m'),
                default => $created->format('Y-m-d'), // day
            };

            // Timeline data
            if (!isset($timeline[$groupKey])) {
                $timeline[$groupKey] = [
                    'date' => $groupKey,
                    'count' => 0,
                    'byProvider' => [],
                    'byType' => [],
                ];
            }
            ++$timeline[$groupKey]['count'];

            // By provider
            $providerId = $user->getProviderId();
            if (!isset($timeline[$groupKey]['byProvider'][$providerId])) {
                $timeline[$groupKey]['byProvider'][$providerId] = 0;
            }
            ++$timeline[$groupKey]['byProvider'][$providerId];

            if (!isset($byProvider[$providerId])) {
                $byProvider[$providerId] = 0;
            }
            ++$byProvider[$providerId];

            // By type
            $type = $user->getType();
            if (!isset($timeline[$groupKey]['byType'][$type])) {
                $timeline[$groupKey]['byType'][$type] = 0;
            }
            ++$timeline[$groupKey]['byType'][$type];

            if (!isset($byType[$type])) {
                $byType[$type] = 0;
            }
            ++$byType[$type];
        }

        // Convert timeline to array and sort
        $timelineArray = array_values($timeline);
        usort($timelineArray, function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });

        return $this->json([
            'timeline' => $timelineArray,
            'byProvider' => $byProvider,
            'byType' => $byType,
            'period' => $period,
            'groupBy' => $groupBy,
        ]);
    }
}
