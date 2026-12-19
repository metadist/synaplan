<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\Iam\PartnerCustomersResponse;
use App\Attribute\OpenApi\Iam\PartnerListResponse;
use App\Attribute\OpenApi\Iam\PartnerOneResponse;
use App\Attribute\OpenApi\Iam\PartnerRefused;
use App\Attribute\OpenApi\Iam\PartnerSchemas;
use App\Entity\Partner;
use App\Entity\User;
use App\Repository\PartnerRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Partner\PartnerAdmin;
use App\Service\Iam\Partner\PartnerDirectory;
use App\Service\Iam\Partner\PartnerRefusal;
use App\Service\Iam\Partner\PartnerRefusedException;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * The partner registry for administrators: partners, their distributor,
 * and which accounts are a partner's customers or managers. Every route
 * answers 404 while `IAM.PARTNERS_ENABLED` is off.
 */
#[Route('/api/v1/admin/partners', name: 'admin_partners_')]
#[OA\Tag(name: 'IAM Partners')]
final class AdminPartnerController extends AbstractController
{
    /** A partner without customers answers `doors: {}`, not `[]`. */
    private const KEEP_EMPTY_MAPS = [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true];

    public function __construct(
        private readonly IamConfig $iamConfig,
        private readonly PartnerRepository $partners,
        private readonly PartnerDirectory $directory,
        private readonly PartnerAdmin $admin,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(path: '/api/v1/admin/partners', operationId: 'listAdminPartners', summary: 'List the sales partners with their numbers', tags: ['IAM Partners'])]
    #[PartnerListResponse]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    #[OA\Response(response: 404, description: 'Feature disabled')]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->json([
            'partners' => $this->directory->all(),
            'activeDays' => $this->iamConfig->partnersActiveDays(),
        ], Response::HTTP_OK, [], self::KEEP_EMPTY_MAPS);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/partners',
        operationId: 'createAdminPartner',
        summary: 'Add a sales partner',
        tags: ['IAM Partners'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['slug', 'name'],
            properties: [
                new OA\Property(property: 'slug', type: 'string', example: 'northwind', description: '1 to 32 lower-case letters, digits and hyphens.'),
                new OA\Property(property: 'name', type: 'string', example: 'Northwind Schools'),
                new OA\Property(property: 'status', type: 'string', enum: PartnerSchemas::STATUSES, example: 'active'),
                new OA\Property(property: 'affiliateRef', type: 'string', nullable: true, example: null),
                new OA\Property(property: 'distributorEmail', type: 'string', nullable: true, example: 'sales@reseller.example', description: 'The address of the distributor\'s account; empty for none.'),
            ],
        )),
    )]
    #[PartnerOneResponse(201, 'The partner was added')]
    #[PartnerRefused(400, 'A field breaks a rule (PARTNER_INVALID)')]
    #[PartnerRefused(404, 'No account has the distributor\'s address (PARTNER_ACCOUNT_NOT_FOUND)')]
    #[PartnerRefused(409, 'The slug or the affiliate reference is taken (PARTNER_TAKEN)')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            fn (User $admin): Partner => $this->admin->create($this->body($request), (int) $admin->getId(), self::ip($request)),
            $user,
            Response::HTTP_CREATED,
        );
    }

    #[Route('/{id}', name: 'update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/admin/partners/{id}',
        operationId: 'updateAdminPartner',
        summary: 'Change a sales partner',
        tags: ['IAM Partners'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            description: 'Only the fields that are sent are changed.',
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Northwind Schools'),
                new OA\Property(property: 'status', type: 'string', enum: PartnerSchemas::STATUSES, example: 'paused'),
                new OA\Property(property: 'affiliateRef', type: 'string', nullable: true, example: null),
                new OA\Property(property: 'distributorEmail', type: 'string', nullable: true, example: null, description: 'Empty or null puts the partner under the operator.'),
            ],
        )),
    )]
    #[PartnerOneResponse]
    #[PartnerRefused(400, 'A field breaks a rule (PARTNER_INVALID)')]
    #[PartnerRefused(404, 'No such partner (PARTNER_NOT_FOUND), or no account has the distributor\'s address (PARTNER_ACCOUNT_NOT_FOUND)')]
    #[PartnerRefused(409, 'The PARTNERS variable names the partner (PARTNER_FROM_ENVIRONMENT), or the affiliate reference is taken (PARTNER_TAKEN)')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function update(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            fn (User $admin): Partner => $this->admin->update($this->partner($id), $this->body($request), (int) $admin->getId(), self::ip($request)),
            $user,
        );
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/admin/partners/{id}',
        operationId: 'deleteAdminPartner',
        summary: 'Remove a sales partner that has no customers',
        tags: ['IAM Partners'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
    )]
    #[OA\Response(response: 204, description: 'The partner was removed')]
    #[PartnerRefused(404, 'No such partner (PARTNER_NOT_FOUND)')]
    #[PartnerRefused(409, 'The partner has customers (PARTNER_IN_USE), or the environment names it (PARTNER_FROM_ENVIRONMENT)')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function delete(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            function (User $admin) use ($id, $request): null {
                $this->admin->remove($this->partner($id), (int) $admin->getId(), self::ip($request));

                return null;
            },
            $user,
        );
    }

    #[Route('/{id}/users', name: 'users', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[OA\Get(
        path: '/api/v1/admin/partners/{id}/users',
        operationId: 'listAdminPartnerUsers',
        summary: 'List the customers of a sales partner',
        tags: ['IAM Partners'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: PartnerDirectory::PER_PAGE_DEFAULT, minimum: 1, maximum: PartnerDirectory::PER_PAGE_MAX)),
        ],
    )]
    #[PartnerCustomersResponse(forAdmin: true)]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    #[PartnerRefused(404, 'No such partner (PARTNER_NOT_FOUND), or the feature is off')]
    public function users(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            fn (): array => $this->directory->people($this->partner($id), $request->query->getInt('page', 1), $request->query->getInt('perPage', PartnerDirectory::PER_PAGE_DEFAULT), true),
            $user,
        );
    }

    #[Route('/{id}/users', name: 'user_put', methods: ['PUT'], requirements: ['id' => '\d+'])]
    #[OA\Put(
        path: '/api/v1/admin/partners/{id}/users',
        operationId: 'putAdminPartnerUser',
        summary: 'Make an account a customer or a manager of a sales partner',
        description: 'Links the account with this address to the partner, moves it there from another partner, or changes its role. An account that signs in through a partner stays that partner\'s customer.',
        tags: ['IAM Partners'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email', 'role'],
            properties: [
                new OA\Property(property: 'email', type: 'string', example: 'ada@northwind.example'),
                new OA\Property(property: 'role', type: 'string', enum: PartnerSchemas::ROLES, example: 'manager'),
            ],
        )),
    )]
    #[OA\Response(response: 200, description: 'The account\'s link to the partner', content: new OA\JsonContent(
        required: ['user'],
        properties: [new OA\Property(property: 'user', type: 'object', required: ['id', 'email', 'via', 'role', 'roleVia'], properties: [
            new OA\Property(property: 'id', type: 'integer', example: 57),
            new OA\Property(property: 'email', type: 'string', example: 'ada@northwind.example'),
            new OA\Property(property: 'via', type: 'string', example: 'admin'),
            new OA\Property(property: 'role', type: 'string', enum: PartnerSchemas::ROLES, example: 'manager'),
            new OA\Property(property: 'roleVia', type: 'string', nullable: true, example: 'admin'),
        ])],
    ))]
    #[PartnerRefused(400, 'The role is not customer or manager (PARTNER_INVALID)')]
    #[PartnerRefused(404, 'No such partner (PARTNER_NOT_FOUND), or no account has the address (PARTNER_ACCOUNT_NOT_FOUND)')]
    #[PartnerRefused(409, 'The account signs in through a partner (PARTNER_SET_BY_SIGN_IN), or the partner is paused (PARTNER_PAUSED)')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function putUser(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            function (User $admin) use ($id, $request): array {
                $body = $this->body($request);

                return ['user' => $this->admin->assign($this->partner($id), $body['email'] ?? null, $body['role'] ?? null, (int) $admin->getId(), self::ip($request))];
            },
            $user,
        );
    }

    #[Route('/{id}/users/{userId}', name: 'user_delete', methods: ['DELETE'], requirements: ['id' => '\d+', 'userId' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/admin/partners/{id}/users/{userId}',
        operationId: 'deleteAdminPartnerUser',
        summary: 'Take an account out of a sales partner',
        tags: ['IAM Partners'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
    )]
    #[OA\Response(response: 204, description: 'The account is no longer the partner\'s customer')]
    #[PartnerRefused(404, 'No such partner (PARTNER_NOT_FOUND), or the account is not its customer (PARTNER_ACCOUNT_NOT_FOUND)')]
    #[PartnerRefused(409, 'The account signs in through the partner (PARTNER_SET_BY_SIGN_IN)')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Admin access required')]
    public function deleteUser(int $id, int $userId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->guard($user) ?? $this->changed(
            function (User $admin) use ($id, $userId, $request): null {
                $this->admin->unlink($this->partner($id), $userId, (int) $admin->getId(), self::ip($request));

                return null;
            },
            $user,
        );
    }

    private function guard(?User $user): ?JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        // The role first: an account that is no administrator never learns whether the registry is on.
        if (!$user->isAdmin()) {
            return $this->json(['error' => 'Admin access required'], Response::HTTP_FORBIDDEN);
        }
        if (!$this->iamConfig->isPartnersEnabled()) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return null;
    }

    /**
     * Runs one read or change for the administrator and answers with its
     * result: a partner, a payload, or nothing.
     *
     * @param \Closure(User): (Partner|array<string, mixed>|null) $action
     */
    private function changed(\Closure $action, ?User $admin, int $status = Response::HTTP_OK): JsonResponse
    {
        \assert($admin instanceof User);
        try {
            $result = $action($admin);
        } catch (PartnerRefusedException $refused) {
            return $this->json(['error' => $refused->getMessage(), 'code' => $refused->reason->value], $refused->reason->status());
        }

        return match (true) {
            null === $result => new JsonResponse(null, Response::HTTP_NO_CONTENT),
            $result instanceof Partner => $this->json(['partner' => $this->directory->one($result)], $status, [], self::KEEP_EMPTY_MAPS),
            default => $this->json($result, $status),
        };
    }

    private function partner(int $id): Partner
    {
        $partner = $this->partners->find($id);
        if (!$partner instanceof Partner) {
            throw new PartnerRefusedException(PartnerRefusal::NotFound, 'No such partner');
        }

        return $partner;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    private static function ip(Request $request): string
    {
        return (string) ($request->getClientIp() ?? '');
    }
}
