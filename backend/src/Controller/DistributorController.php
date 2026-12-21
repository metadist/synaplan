<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\Iam\DistributorOverviewResponse;
use App\Entity\User;
use App\Service\Iam\Partner\PartnerDirectory;
use App\Service\Iam\Partner\PartnerRoles;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What a distributor sees: its partners and how many customers each has.
 * Numbers only: no account, no address and no id leaves this route.
 */
#[Route('/api/v1/distributor', name: 'distributor_')]
#[OA\Tag(name: 'IAM Partners')]
final class DistributorController extends AbstractController
{
    public function __construct(
        private readonly PartnerRoles $roles,
        private readonly PartnerDirectory $directory,
    ) {
    }

    #[Route('/overview', name: 'overview', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/distributor/overview',
        operationId: 'getDistributorOverview',
        summary: 'The signed-in distributor\'s partners with their customer numbers',
        description: 'Answers 404 for an account that distributes no partner, and while IAM.PARTNERS_ENABLED is off.',
        tags: ['IAM Partners'],
    )]
    #[DistributorOverviewResponse]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 404, description: 'The account is no distributor, or the feature is off')]
    public function overview(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $role = $this->roles->of($user);
        if (!$role->isDistributor()) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->directory->numbers($role->distributes));
    }
}
