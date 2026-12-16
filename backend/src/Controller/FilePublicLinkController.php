<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\FilePublicLink;
use App\Entity\File;
use App\Entity\FileLink;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\File\FilePublicLinks;
use App\Service\Moderation\ContentBlockedException;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The owner opens, reads and revokes the public link of one of their files.
 */
#[Route('/api/v1/files', name: 'api_files_public_link_')]
#[OA\Tag(name: 'Files')]
final class FilePublicLinkController extends AbstractController
{
    public function __construct(
        private FileRepository $files,
        private FilePublicLinks $links,
    ) {
    }

    #[Route('/{id}/public-link', name: 'open', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/public-link',
        summary: 'Open a public link to a file, replacing the one it had',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(properties: [
                new OA\Property(property: 'expiry_days', type: 'integer', minimum: 0, maximum: FilePublicLinks::MAX_DAYS, example: 7, description: 'Days until the link ends; 0 for no end. Default 7.'),
            ])
        ),
        responses: [
            new OA\Response(response: 200, description: 'The new link', content: new OA\JsonContent(ref: new Model(type: FilePublicLink::class))),
            new OA\Response(response: 400, description: 'expiry_days is not a whole number from 0 to 365'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The file was removed from sharing after a content report (code content_blocked)'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function open(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $file = $this->own($id, $user);
        if (!$file instanceof File) {
            return $this->json(['error' => 'File not found'], null === $user ? Response::HTTP_UNAUTHORIZED : Response::HTTP_NOT_FOUND);
        }
        $data = '' === trim($request->getContent()) ? [] : $request->toArray();
        $days = $data['expiry_days'] ?? 7;
        if (!\is_int($days) || $days < 0 || $days > FilePublicLinks::MAX_DAYS) {
            return $this->json(['error' => 'expiry_days must be a whole number from 0 to 365'], Response::HTTP_BAD_REQUEST);
        }

        try {
            return $this->json(self::shown($this->links->open($file, $days)));
        } catch (ContentBlockedException $e) {
            return $this->json(['error' => ContentBlockedException::CODE, 'message' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        }
    }

    #[Route('/{id}/public-link', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/public-link',
        summary: 'The public link of a file, if it has one',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'The link, or is_public false', content: new OA\JsonContent(ref: new Model(type: FilePublicLink::class))),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function show(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $file = $this->own($id, $user);
        if (!$file instanceof File) {
            return $this->json(['error' => 'File not found'], null === $user ? Response::HTTP_UNAUTHORIZED : Response::HTTP_NOT_FOUND);
        }
        $link = $this->links->current($file);
        $body = null === $link ? self::none() : self::shown($link);
        $body['share_blocked'] = $this->links->isBlocked($file);

        return $this->json($body);
    }

    #[Route('/{id}/public-link', name: 'close', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/files/{id}/public-link',
        summary: 'Revoke the public link of a file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'The file has no public link now', content: new OA\JsonContent(ref: new Model(type: FilePublicLink::class))),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function close(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        $file = $this->own($id, $user);
        if (!$file instanceof File) {
            return $this->json(['error' => 'File not found'], null === $user ? Response::HTTP_UNAUTHORIZED : Response::HTTP_NOT_FOUND);
        }
        $this->links->close($file);

        return $this->json(self::none());
    }

    private function own(int $id, ?User $user): ?File
    {
        if (null === $user) {
            return null;
        }
        $file = $this->files->find($id);

        return $file instanceof File && $file->getUserId() === $user->getId() ? $file : null;
    }

    /** @return array{is_public: bool, share_url: string, share_token: string, expires_at: int|null, is_expired: bool} */
    private static function shown(FileLink $link): array
    {
        return [
            'is_public' => true,
            'share_url' => FilePublicLinks::path($link),
            'share_token' => $link->getToken(),
            'expires_at' => $link->getExpires(),
            'is_expired' => $link->isExpired(time()),
        ];
    }

    /** @return array{is_public: bool, share_url: null, share_token: null, expires_at: null, is_expired: bool} */
    private static function none(): array
    {
        return ['is_public' => false, 'share_url' => null, 'share_token' => null, 'expires_at' => null, 'is_expired' => false];
    }
}
