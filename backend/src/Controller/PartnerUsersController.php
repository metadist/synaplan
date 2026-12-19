<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\Iam\PartnerCustomersResponse;
use App\Entity\Partner;
use App\Entity\User;
use App\Service\Iam\Partner\PartnerDirectory;
use App\Service\Iam\Partner\PartnerRoles;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What a partner's manager sees: the customers of its own partner, to
 * read. The partner comes from the manager's own link and never from the
 * request, so no parameter reaches another partner's customers.
 */
#[Route('/api/v1/partner', name: 'partner_')]
#[OA\Tag(name: 'IAM Partners')]
final class PartnerUsersController extends AbstractController
{
    public function __construct(
        private readonly PartnerRoles $roles,
        private readonly PartnerDirectory $directory,
    ) {
    }

    #[Route('/users', name: 'users', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/partner/users',
        operationId: 'listPartnerUsers',
        summary: 'The customers of the partner the signed-in account manages',
        description: 'Answers 404 for an account that manages no partner, and while IAM.PARTNERS_ENABLED is off.',
        tags: ['IAM Partners'],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: PartnerDirectory::PER_PAGE_DEFAULT, minimum: 1, maximum: PartnerDirectory::PER_PAGE_MAX)),
        ],
    )]
    #[PartnerCustomersResponse(forAdmin: false)]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 404, description: 'The account manages no partner, or the feature is off')]
    public function users(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $partner = $this->roles->of($user)->manages;
        if (!$partner instanceof Partner) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'partner' => ['slug' => $partner->getSlug(), 'name' => $partner->getName(), 'status' => $partner->getStatus()],
        ] + $this->directory->people(
            $partner,
            $request->query->getInt('page', 1),
            $request->query->getInt('perPage', PartnerDirectory::PER_PAGE_DEFAULT),
            false,
        ));
    }
}
