<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Controller;

use App\Entity\User;
use OpenApi\Attributes as OA;
use Plugin\SynaScriber\Service\PartnerSetup;
use Plugin\SynaScriber\Service\ProsodyClient;
use Plugin\SynaScriber\Service\ServiceContacts;
use Plugin\SynaScriber\Service\SessionException;
use Plugin\SynaScriber\Service\Settings;
use Plugin\SynaScriber\Service\SpeechLanguages;
use Plugin\SynaScriber\Service\SpeechOptions;
use Plugin\SynaScriber\Service\SpeechTrial;
use Plugin\SynaScriber\Service\WhisperClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Administrator settings and the honest status lines of the plugin page.
 */
#[Route('/api/v1/plugins/synascriber/admin', name: 'api_plugin_synascriber_admin_')]
#[OA\Tag(name: 'synaScriber Plugin')]
final class AdminController extends AbstractController
{
    /** The speech settings "Try it" takes from the page, saved or not. */
    private const TRY_FIELDS = ['stt_url', 'stt_server', 'stt_model', 'stt_quality', 'stt_words'];

    public function __construct(
        private readonly Settings $settings,
        private readonly ProsodyClient $prosody,
        private readonly WhisperClient $whisper,
        private readonly ServiceContacts $contacts,
        private readonly PartnerSetup $setup,
        private readonly SpeechTrial $trial,
    ) {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    #[OA\Get(summary: 'Settings (secrets as set / not set), connection checks, the last contact of each subtitles service, and what the meeting app administrators need')]
    #[OA\Response(response: 200, description: 'Settings and checks, plus the languages Whisper knows and the longest words list')]
    public function status(#[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->denied($user)) {
            return $denied;
        }

        return $this->json($this->statusBody());
    }

    #[Route('/settings', name: 'settings', methods: ['PUT'])]
    #[OA\Put(summary: 'Update settings')]
    #[OA\RequestBody(content: new OA\JsonContent(properties: [
        new OA\Property(property: 'enabled', type: 'boolean'),
        new OA\Property(property: 'languages', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'default_language', type: 'string'),
        new OA\Property(property: 'default_folder', type: 'string'),
        new OA\Property(property: 'stt_url', type: 'string'),
        new OA\Property(property: 'stt_model', type: 'string'),
        new OA\Property(property: 'stt_server', type: 'string', enum: SpeechOptions::SERVERS),
        new OA\Property(property: 'stt_quality', type: 'string', enum: SpeechOptions::QUALITIES),
        new OA\Property(property: 'stt_words', type: 'string', maxLength: SpeechOptions::MAX_WORDS),
        new OA\Property(property: 'stt_api_key', type: 'string'),
        new OA\Property(property: 'prosody_url', type: 'string'),
        new OA\Property(property: 'jitsi_url', type: 'string'),
        new OA\Property(property: 'prosody_secret', type: 'string'),
        new OA\Property(property: 'transcriber_secret', type: 'string'),
        new OA\Property(property: 'timezone', type: 'string'),
        new OA\Property(property: 'share_with_participants', type: 'boolean'),
        new OA\Property(property: 'captions', type: 'boolean'),
    ]))]
    #[OA\Response(response: 200, description: 'Saved; returns the new status')]
    #[OA\Response(response: 422, description: 'A value was rejected')]
    public function update(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->denied($user)) {
            return $denied;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return $this->json(['error' => 'invalid_request', 'message' => 'Expected a JSON object of settings.'], 400);
        }

        try {
            $this->settings->update($body);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => 'invalid_setting', 'message' => $e->getMessage()], 422);
        }

        return $this->json($this->statusBody());
    }

    #[Route('/speech/try', name: 'speech_try', methods: ['POST'])]
    #[OA\Post(summary: 'Run a short recording through the speech server with the speech settings on the page, saved or not')]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(
        required: ['audio'],
        properties: [
            new OA\Property(property: 'audio', type: 'string', format: 'binary', description: 'At most 2 MiB; the plugin page sends 16 kHz mono WAV'),
            new OA\Property(property: 'language', type: 'string', example: 'auto'),
            new OA\Property(property: 'stt_url', type: 'string', example: 'http://stt.example:8080', description: 'The saved API key goes along only when this has the saved server\'s scheme, host and port'),
            new OA\Property(property: 'stt_server', type: 'string', enum: SpeechOptions::SERVERS),
            new OA\Property(property: 'stt_model', type: 'string', example: 'whisper'),
            new OA\Property(property: 'stt_quality', type: 'string', enum: SpeechOptions::QUALITIES),
            new OA\Property(property: 'stt_words', type: 'string', example: 'Synaplan, OpenTalk, Jitsi'),
        ],
    )))]
    #[OA\Response(response: 200, description: 'What the speech server heard', content: new OA\JsonContent(
        required: ['text', 'dropped', 'language', 'ms'],
        properties: [
            new OA\Property(property: 'text', type: 'string', example: 'Guten Tag, hier spricht Synaplan.'),
            new OA\Property(property: 'dropped', type: 'string', enum: ['no_speech', 'hallucination'], nullable: true, example: null),
            new OA\Property(property: 'language', type: 'string', nullable: true, example: 'de'),
            new OA\Property(property: 'ms', type: 'integer', example: 840),
        ],
    ))]
    #[OA\Response(response: 400, description: 'No recording in the field "audio"')]
    #[OA\Response(response: 403, description: 'Not an administrator')]
    #[OA\Response(response: 413, description: 'The recording is larger than 2 MiB')]
    #[OA\Response(response: 422, description: 'A speech setting or the language was rejected')]
    #[OA\Response(response: 502, description: 'The speech server did not answer, or answered with an error')]
    #[OA\Response(response: 503, description: 'No speech server is set')]
    public function trySpeech(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->denied($user)) {
            return $denied;
        }
        $audio = $request->files->get('audio');
        if (!$audio instanceof UploadedFile || !$audio->isValid()) {
            return $this->json(['error' => 'invalid_request', 'message' => 'Send the recording as the multipart field "audio".'], 400);
        }
        if ((int) $audio->getSize() > SpeechTrial::MAX_BYTES) {
            return $this->json(['error' => 'too_large', 'message' => 'The recording may be at most 2 MiB.'], 413);
        }
        $values = [];
        foreach (self::TRY_FIELDS as $key) {
            if ($request->request->has($key)) {
                $values[$key] = (string) $request->request->get($key);
            }
        }
        $language = (string) $request->request->get('language', SpeechLanguages::AUTO);

        try {
            return $this->json($this->trial->run($audio->getContent(), $language, $values));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => 'invalid_setting', 'message' => $e->getMessage()], 422);
        } catch (SessionException $e) {
            return $this->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function statusBody(): array
    {
        return [
            'settings' => $this->settings->publicView(),
            'checks' => [
                'jitsi' => '' !== $this->settings->prosodyUrl() && $this->prosody->healthy(),
                'speech' => $this->whisper->healthy(),
                'secret' => '' !== $this->settings->prosodySecret(),
                'transcriber' => '' !== $this->settings->transcriberSecret(),
            ],
            'contacts' => $this->contacts->all(),
            'setup' => $this->setup->view(),
            'speech' => ['languages' => SpeechLanguages::CODES, 'maxWords' => SpeechOptions::MAX_WORDS],
        ];
    }

    private function denied(?User $user): ?JsonResponse
    {
        if (!$user instanceof User || !$user->isAdmin()) {
            return $this->json(['error' => 'not_allowed', 'message' => 'Only administrators manage meeting notes.'], 403);
        }

        return null;
    }
}
