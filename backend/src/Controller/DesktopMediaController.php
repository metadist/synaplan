<?php

declare(strict_types=1);

namespace App\Controller;

use App\AI\Exception\ProviderException;
use App\Entity\User;
use App\Service\Api\GatewayErrorMapper;
use App\Service\Desktop\DesktopGeneratedMediaService;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Iam\Policy\ModelNotAllowedException;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Generated image / video / speech for paired desktop keys (`desktop:messages`).
 *
 * Lives under `/v1/` so existing pairing keys work without a re-pair or a new
 * scope. The project IMAGE / VIDEO / SPEAK catalog key is required — the
 * account TEXT2PIC / TEXT2SOUND default is never substituted.
 */
#[OA\Tag(name: 'OpenAI Compatible')]
final class DesktopMediaController extends AbstractController
{
    public function __construct(
        private readonly DesktopGeneratedMediaService $media,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/v1/media/generate', name: 'desktop_media_generate', methods: ['POST'])]
    #[OA\Post(
        path: '/v1/media/generate',
        summary: 'Generate an image or video for a Desktop project',
        description: 'Paired desktop keys (`desktop:messages`). `model` is the catalog key from the project IMAGE (TEXT2PIC) or VIDEO (TEXT2VID) slot. The file is stored on the workspace; Desktop downloads it into the project out folder and uploads a searchable copy into `DESKTOP:{projectId}`.',
        security: [['Bearer' => []], ['ApiKey' => []]],
        tags: ['OpenAI Compatible']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['prompt', 'type', 'model'],
            properties: [
                new OA\Property(property: 'prompt', type: 'string', example: 'A cat on a wooden floor'),
                new OA\Property(property: 'type', type: 'string', enum: ['image', 'video'], example: 'image'),
                new OA\Property(property: 'model', type: 'string', description: 'Catalog key `service:providerId:tag`', example: 'openai:gpt-image-2.5-flare:text2pic'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Generated file URL')]
    #[OA\Response(response: 400, description: 'Invalid prompt (empty or over 32000 characters), type, or model')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 422, description: 'Model not available')]
    #[OA\Response(response: 403, description: 'The group allow-list does not contain the model')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 500, description: 'Internal error; the message carries the request id')]
    #[OA\Response(response: 502, description: 'The model provider failed or refused the instance provider key; the message carries the request id')]
    public function generate(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->authRequired();
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $prompt = trim((string) ($data['prompt'] ?? ''));
        $type = trim((string) ($data['type'] ?? ''));
        $model = trim((string) ($data['model'] ?? ''));

        try {
            return new JsonResponse($this->media->generate($user, $prompt, $type, $model));
        } catch (ModelNotAllowedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (RateLimitExceededException|BudgetExhaustedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS, $e instanceof RateLimitExceededException ? $e->headers() : []);
        } catch (NoModelAvailableException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException $e) {
            return $this->failure($e, $request, $user, 'Desktop media generation', ['type' => $type]);
        }
    }

    #[Route('/v1/audio/speech', name: 'desktop_audio_speech', methods: ['POST'])]
    #[OA\Post(
        path: '/v1/audio/speech',
        summary: 'Generate speech audio for a Desktop project',
        description: 'Paired desktop keys (`desktop:messages`). `model` is the catalog key from the project SPEAK (TEXT2SOUND) slot. Returns a stored audio file Desktop saves locally and adds to the project.',
        security: [['Bearer' => []], ['ApiKey' => []]],
        tags: ['OpenAI Compatible']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['text', 'model'],
            properties: [
                new OA\Property(property: 'text', type: 'string', example: 'Good morning'),
                new OA\Property(property: 'model', type: 'string', example: 'google:gemini-3.8-flash-tts:text2sound'),
                new OA\Property(property: 'language', type: 'string', description: 'Language of the spoken text (e.g. de, en). Defaults to the user locale when omitted.', example: 'de', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Generated audio file URL')]
    #[OA\Response(response: 400, description: 'Invalid text, model, or language, or the text has nothing to speak')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 422, description: 'Model not available')]
    #[OA\Response(response: 403, description: 'The group allow-list does not contain the model')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 500, description: 'Internal error; the message carries the request id')]
    #[OA\Response(response: 502, description: 'The model provider failed or refused the instance provider key; the message carries the request id')]
    public function speech(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->authRequired();
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $text = trim((string) ($data['text'] ?? ''));
        $model = trim((string) ($data['model'] ?? ''));
        if (\array_key_exists('language', $data) && null !== $data['language'] && !\is_string($data['language'])) {
            return new JsonResponse(['error' => 'language must be a string'], Response::HTTP_BAD_REQUEST);
        }
        $language = isset($data['language']) && \is_string($data['language'])
            ? trim($data['language'])
            : null;
        if (null !== $language && '' === $language) {
            $language = null;
        }

        try {
            return new JsonResponse($this->media->speak($user, $text, $model, $language));
        } catch (ModelNotAllowedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (RateLimitExceededException|BudgetExhaustedException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS, $e instanceof RateLimitExceededException ? $e->headers() : []);
        } catch (NoModelAvailableException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\RuntimeException $e) {
            return $this->failure($e, $request, $user, 'Desktop speech generation');
        }
    }

    /**
     * A provider or internal failure. The full message goes to the log; the
     * client gets a fixed text and the request id, never provider or SQL text.
     *
     * @param array<string, mixed> $context
     */
    private function failure(\RuntimeException $e, Request $request, User $user, string $what, array $context = []): JsonResponse
    {
        $this->logger->error($what.' failed', [
            'user_id' => $user->getId(),
            'error' => $e->getMessage(),
        ] + $context + ($e instanceof ProviderException ? $e->logContext() : []));
        $error = GatewayErrorMapper::fromThrowable($e, GatewayErrorMapper::requestId($request));

        return new JsonResponse(['error' => $error->message], $error->status, $error->headers);
    }

    private function authRequired(): JsonResponse
    {
        return new JsonResponse(
            [
                'error' => [
                    'message' => 'Authentication required',
                    'type' => 'invalid_request_error',
                    'code' => 'invalid_api_key',
                ],
            ],
            Response::HTTP_UNAUTHORIZED
        );
    }
}
