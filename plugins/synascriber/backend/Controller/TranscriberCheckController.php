<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Controller;

use OpenApi\Attributes as OA;
use Plugin\SynaScriber\Service\ProsodyClient;
use Plugin\SynaScriber\Service\ServiceContacts;
use Plugin\SynaScriber\Service\Settings;
use Plugin\SynaScriber\Service\WhisperClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The transcriber's connection check. An administrator of Jitsi or OpenTalk
 * opens the transcriber's /check page; the transcriber asks here, with the
 * shared secret, whether Synaplan accepts it and which meeting apps are on.
 * The transcriber also asks when it starts and every few minutes after; each
 * accepted call is noted as that meeting app's last contact.
 */
#[OA\Tag(name: 'synaScriber Plugin')]
final class TranscriberCheckController extends AbstractController
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ProsodyClient $prosody,
        private readonly WhisperClient $whisper,
        private readonly ServiceContacts $contacts,
    ) {
    }

    #[Route('/api/v1/plugins/synascriber/public/transcriber/check', name: 'api_plugin_synascriber_transcriber_check', methods: ['GET'])]
    #[OA\Get(summary: 'Connection check of a transcriber: the secret is accepted, which meeting apps are on, whether speech and Jitsi answer')]
    #[OA\Parameter(name: 'X-Transcriber-Secret', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'app', in: 'query', required: false, description: 'The meeting app the transcriber serves; noted as its last contact', schema: new OA\Schema(type: 'string', enum: ['jitsi', 'opentalk']), example: 'jitsi')]
    #[OA\Response(response: 200, description: 'The secret matches', content: new OA\JsonContent(
        required: ['jitsi', 'jitsiConnected', 'opentalk', 'speechConfigured', 'speech'],
        properties: [
            new OA\Property(property: 'jitsi', type: 'boolean', description: 'The Jitsi switch is on', example: true),
            new OA\Property(property: 'jitsiConnected', type: 'boolean', description: 'Synaplan reaches mod_synascriber on Jitsi\'s Prosody, and the module accepts the Prosody secret', example: true),
            new OA\Property(property: 'opentalk', type: 'boolean', description: 'The OpenTalk switch is on', example: false),
            new OA\Property(property: 'speechConfigured', type: 'boolean', description: 'A speech-to-text server is set; without one no meeting can start notes', example: true),
            new OA\Property(property: 'speech', type: 'boolean', description: 'The speech-to-text server answers its health route', example: true),
        ],
    ))]
    #[OA\Response(response: 403, description: 'The secret does not match', content: new OA\JsonContent(required: ['error', 'message'], properties: [
        new OA\Property(property: 'error', type: 'string', example: 'not_allowed'),
        new OA\Property(property: 'message', type: 'string'),
    ]))]
    #[OA\Response(response: 503, description: 'Synaplan has no transcriber secret yet', content: new OA\JsonContent(required: ['error', 'message'], properties: [
        new OA\Property(property: 'error', type: 'string', example: 'not_configured'),
        new OA\Property(property: 'message', type: 'string'),
    ]))]
    public function check(Request $request): JsonResponse
    {
        $secret = $this->settings->transcriberSecret();
        if ('' === $secret) {
            return $this->json(['error' => 'not_configured', 'message' => 'Meeting notes have no transcriber secret yet. An administrator sets transcriber_secret.'], 503);
        }
        if (!hash_equals($secret, (string) $request->headers->get(TranscriberController::SECRET_HEADER, ''))) {
            return $this->json(['error' => 'not_allowed', 'message' => 'Only the transcriber may call these routes; the transcriber secret does not match.'], 403);
        }

        $this->contacts->note((string) $request->query->get('app', ''), new \DateTimeImmutable());
        $jitsi = $this->settings->isEnabled();
        $speechConfigured = '' !== $this->settings->sttUrl();

        return $this->json([
            'jitsi' => $jitsi,
            'jitsiConnected' => $jitsi && $this->prosody->accepts(),
            'opentalk' => $this->settings->openTalkEnabled(),
            'speechConfigured' => $speechConfigured,
            'speech' => $speechConfigured && $this->whisper->healthy(),
        ]);
    }
}
