<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\VoiceLiveRejectedException;
use App\Service\Voice\VoiceLiveArtifactState;
use App\Service\Voice\VoiceLiveInternalAuth;
use App\Service\Voice\VoiceLiveQuestion;
use App\Service\Voice\VoiceLiveSessionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Callbacks from the voice sidecar. HMAC is the authentication.
 * These routes are not part of the public API document.
 */
#[Route('/internal/voice', name: 'internal_voice_')]
final class InternalVoiceController extends AbstractController
{
    private const NDJSON = 'application/x-ndjson';

    public function __construct(
        private readonly VoiceLiveInternalAuth $auth,
        private readonly VoiceLiveSessionService $sessions,
        private readonly VoiceLiveArtifactState $artifacts,
    ) {
    }

    #[Route('/tickets/redeem', name: 'redeem', methods: ['POST'])]
    public function redeem(Request $request): JsonResponse
    {
        return $this->run($request, function (array $body): array {
            $ticket = $body['ticket'] ?? '';

            return $this->sessions->redeem(is_string($ticket) ? $ticket : '');
        });
    }

    #[Route('/sessions/{id}/usage', name: 'usage', methods: ['POST'])]
    public function usage(int $id, Request $request): JsonResponse
    {
        return $this->run($request, fn (array $body): array => $this->sessions->applyUsage($id, $body));
    }

    /**
     * With `stream: true` the answer comes as one JSON object per line:
     * `{"type":"say","text":…}` for each finished sentence, then
     * `{"type":"done",…}` with what is left to say. Without it, one JSON body.
     */
    #[Route('/sessions/{id}/delegate', name: 'delegate', methods: ['POST'])]
    public function delegate(int $id, Request $request): Response
    {
        try {
            $this->auth->assertValid($request);
            $body = $this->body($request);
            $question = VoiceLiveQuestion::fromBody($body);
            if (true !== ($body['stream'] ?? false)) {
                return $this->json($this->sessions->delegate($id, $question));
            }
            $answer = $this->sessions->delegateInSentences($id, $question);
        } catch (VoiceLiveRejectedException $e) {
            return $this->json($e->payload(), $e->statusCode());
        }

        return new StreamedResponse(static function () use ($answer): void {
            self::line(['type' => 'done'] + $answer(static fn (string $text) => self::line(['type' => 'say', 'text' => $text])));
        }, Response::HTTP_OK, [
            'Content-Type' => self::NDJSON,
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    #[Route('/sessions/{id}/artifacts/{messageId}', name: 'artifact', methods: ['POST'])]
    public function artifact(int $id, int $messageId, Request $request): JsonResponse
    {
        return $this->run($request, fn (): array => $this->artifacts->of($id, $messageId));
    }

    #[Route('/sessions/{id}/transcript', name: 'transcript', methods: ['POST'])]
    public function transcript(int $id, Request $request): JsonResponse
    {
        return $this->run($request, function (array $body) use ($id): array {
            return $this->sessions->recordTranscript($id, $body);
        });
    }

    #[Route('/sessions/{id}/closed', name: 'closed', methods: ['POST'])]
    public function closed(int $id, Request $request): JsonResponse
    {
        return $this->run($request, function (array $body) use ($id): array {
            $this->sessions->markClosed($id, $body);

            return ['ok' => true];
        });
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $action
     */
    private function run(Request $request, callable $action): JsonResponse
    {
        try {
            $this->auth->assertValid($request);

            return $this->json($action($this->body($request)));
        } catch (VoiceLiveRejectedException $e) {
            return $this->json($e->payload(), $e->statusCode());
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function line(array $payload): void
    {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        if ('' === $request->getContent()) {
            return [];
        }

        try {
            return $request->toArray();
        } catch (JsonException) {
            return [];
        }
    }
}
