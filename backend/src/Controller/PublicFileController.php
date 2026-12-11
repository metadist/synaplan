<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\File\ConversationFileCatalog;
use App\Service\File\FilePublicLinks;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves a file to anyone with its public link. The token is the only
 * credential; an unknown, ended or revoked link and a missing file all
 * answer the same 404, so a reader learns nothing about other files.
 */
#[OA\Tag(name: 'Files')]
final class PublicFileController extends AbstractController
{
    public function __construct(
        private FilePublicLinks $links,
        private ConversationFileCatalog $catalog,
    ) {
    }

    #[Route('/api/v1/public/files/{token}', name: 'api_public_file', methods: ['GET', 'HEAD'], requirements: ['token' => '[0-9a-f]{64}'])]
    #[OA\Get(
        path: '/api/v1/public/files/{token}',
        summary: 'Download a file through its public link',
        tags: ['Files'],
        security: [],
        parameters: [new OA\Parameter(name: 'token', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9a-f]{64}$'))],
        responses: [
            new OA\Response(response: 200, description: 'The file, as a download'),
            new OA\Response(response: 404, description: 'No file behind this link'),
        ]
    )]
    public function serve(string $token): Response
    {
        $file = $this->links->resolve($token);
        $path = null === $file ? null : $this->catalog->absolutePath($file);
        if (null === $file || null === $path || !is_file($path)) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND, ['X-Robots-Tag' => 'noindex', 'Cache-Control' => 'no-store']);
        }

        $name = $file->getFileName();
        $fallback = (string) preg_replace('/[^\x20-\x7E]|[\\\\\/"%]/', '_', $name);
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, '' === trim($fallback) ? 'file' : $fallback);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
