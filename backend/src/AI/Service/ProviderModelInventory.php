<?php

declare(strict_types=1);

namespace App\AI\Service;

use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCapability;
use App\Model\ModelCatalog;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks a cloud provider which models it currently serves.
 *
 * Reuses the listing endpoints already declared in {@see ProviderKeyCatalog}
 * for API-key validation — those requests hit `/models` (or the provider's
 * equivalent) and throw the response body away. This service keeps the body.
 *
 * Two provider shapes cover all supported APIs: OpenAI-compatible payloads
 * expose `data[].id`, Google exposes `models[].name` prefixed with `models/`.
 * Both are read on every response rather than switched per provider, so a
 * provider that changes shape degrades to "unreachable" instead of silently
 * reporting an empty catalog.
 *
 * Google and Anthropic paginate; every page is fetched and merged. A partial
 * list must never be returned — discovery baselines whatever we report.
 *
 * Two providers have a key endpoint that names no model while another free
 * endpoint does: HuggingFace (`whoami-v2`, and the router's public list of
 * models and their partners, {@see HuggingFaceRouterPins}) and OpenRouter
 * (`/key`, and its public list of models, {@see OpenRouterServedModels}).
 * For both the key is asked first, then the public list.
 */
final readonly class ProviderModelInventory implements ProviderModelInventoryInterface
{
    private const TIMEOUT_SECONDS = 20;
    private const PROBE_TIMEOUT_SECONDS = 10;

    /** Safety stop so a broken cursor cannot loop forever. */
    private const MAX_PAGES = 10;

    /**
     * xAI's documentation names of its two speech endpoints. Neither is an id
     * the API knows: the catalog rows carry them as identifiers only.
     */
    private const XAI_TEXT_TO_SPEECH = 'grok-tts';
    private const XAI_SPEECH_TO_TEXT = 'grok-stt';

    /** The checks an xAI name can have in place of `GET /v1/models/{id}`. */
    private const XAI_CHECK_VOICE = 'voice';
    private const XAI_CHECK_TRANSCRIPTION = 'transcription';
    private const XAI_CHECK_IMAGE = 'image';

    /** The standard refusal of a plain request on a WebSocket path. */
    private const HTTP_UPGRADE_REQUIRED = 426;

    /** Providers whose served models come from a public list next to their key check. */
    private const ROUTED = [HuggingFaceRouterPins::PROVIDER, OpenRouterServedModels::PROVIDER];

    private AiCallPipeline $pipeline;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ProviderKeyStore $keyStore,
        private LoggerInterface $logger,
        private ProviderKeyCatalog $keyCatalog,
        ?AiCallPipeline $pipeline = null,
    ) {
        $this->pipeline = $pipeline ?? new AiCallPipeline();
    }

    public function fetch(string $provider, bool $keyAccepted = false): ProviderModelListing
    {
        $provider = ModelCatalog::normalizeProvider($provider);

        if (!$this->keyCatalog->has($provider)) {
            return ProviderModelListing::noListingEndpoint('Provider is not key-managed (self-hosted or per-install endpoint).');
        }

        // A key-validation endpoint that is not a model listing (whoami,
        // account page) can never contribute an availability verdict.
        $routed = \in_array($provider, self::ROUTED, true);
        $listing = $this->keyCatalog->get($provider)['validation'];
        if (null === $listing || (!$routed && !$this->keyCatalog->listsModels($provider))) {
            return ProviderModelListing::noListingEndpoint('Provider exposes no model-listing endpoint.');
        }

        $key = $this->keyStore->getKey($provider);
        if (null === $key) {
            return ProviderModelListing::notConfigured();
        }

        $headers = [];
        foreach ($listing['headers'] as $name => $value) {
            $headers[$name] = str_replace('{key}', $key, $value);
        }

        if ($routed) {
            // One key check per run: a second one that is rate limited would
            // leave the run without a list although the key is fine.
            $refused = $keyAccepted ? null : $this->keyRefused($provider, $listing['method'], $listing['url'], $headers);

            return $refused ?? $this->fetchPublicList($provider);
        }

        try {
            $modelIds = [];
            $releasedAt = [];
            $baseUrl = $listing['url'];
            $url = $baseUrl;
            $pagesLeft = self::MAX_PAGES;

            do {
                $response = $this->httpClient->request($listing['method'], $url, [
                    'headers' => $headers,
                    'timeout' => self::TIMEOUT_SECONDS,
                ]);
                $status = $response->getStatusCode();
                if ($status < 200 || $status >= 300) {
                    return ProviderModelListing::unreachable(sprintf('The provider API returned HTTP %d.', $status));
                }

                $body = $response->toArray(false);
                $modelIds = array_merge($modelIds, $this->extractModelIds($body));
                $releasedAt += $this->extractReleaseDates($body);
                $url = ModelListPageCursor::nextUrl($baseUrl, $body);
            } while (null !== $url && --$pagesLeft > 0);

            if (null !== $url) {
                return ProviderModelListing::unreachable('The provider model list has more pages than this check reads.');
            }

            $modelIds = array_values(array_unique($modelIds));
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability listing failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return ProviderModelListing::unreachable('Could not read the provider model list: '.$e->getMessage());
        }

        if ([] === $modelIds) {
            return ProviderModelListing::unreachable('The provider returned no recognisable model list.');
        }

        return ProviderModelListing::ok($modelIds, $releasedAt);
    }

    /**
     * Ask the provider about one specific model id.
     *
     * This is the reliable oracle, and the bulk listing is only a cheap
     * pre-filter for it. A listing can omit a model that is very much alive:
     * Gemini serves `imagen-4.0-generate-001` through `:predict` and leaves it
     * out of `models.list`, while `GET /v1beta/models/imagen-4.0-generate-001`
     * answers 200. Judging by listing membership alone reports such models as
     * discontinued, and hides the opposite case just as easily.
     *
     * Every supported provider addresses a single model as `{listUrl}/{id}`,
     * except four xAI names. Speech-to-speech ids are absent from
     * `/v1/models` and `GET /v1/models/grok-voice-3.0` answers 404 while
     * `wss://api.x.ai/v1/realtime` still serves the model. The quality image
     * alias `grok-imagine-image-quality` is the same shape: omitted from
     * `/v1/models`, 404 on `GET /v1/models/{id}`, and still accepted by
     * image generation. The free voice roster and the image-generation
     * roster are the checks that do not retire a working alias.
     *
     * `grok-tts` and `grok-stt` are no model ids at all. They are xAI's
     * documentation names of `POST /v1/tts` and `POST /v1/stt`, which the
     * catalog rows carry as identifiers; neither endpoint is sent one. That
     * 404 retired both rows from 2026-08-20 until #4078. Text to speech asks
     * the voice roster. Speech to text has no roster, so its own path is
     * asked ({@see probeXaiTranscription()}).
     */
    public function probe(string $provider, string $providerModelId): ModelProbeResult
    {
        $provider = ModelCatalog::normalizeProvider($provider);
        if (!$this->keyCatalog->has($provider)) {
            return ModelProbeResult::Inconclusive;
        }

        $routed = \in_array($provider, self::ROUTED, true);
        $listing = $this->keyCatalog->get($provider)['validation'];
        if (null === $listing || (!$routed && !$this->keyCatalog->listsModels($provider))) {
            return ModelProbeResult::Inconclusive;
        }

        $key = $this->keyStore->getKey($provider);
        if (null === $key) {
            return ModelProbeResult::Inconclusive;
        }

        if ($routed) {
            return $this->probePublicModel($provider, $providerModelId);
        }

        $headers = [];
        foreach ($listing['headers'] as $name => $value) {
            $headers[$name] = str_replace('{key}', $key, $value);
        }

        $ownCheck = 'xai' === $provider ? self::xaiCheckOf($providerModelId) : null;
        if (null !== $ownCheck) {
            return match ($ownCheck) {
                self::XAI_CHECK_VOICE => $this->probeXaiVoice($provider, $providerModelId, $listing['url'], $headers),
                self::XAI_CHECK_TRANSCRIPTION => $this->probeXaiTranscription($provider, $providerModelId, $listing['url'], $headers),
                self::XAI_CHECK_IMAGE => $this->probeXaiImage($provider, $providerModelId, $listing['url'], $headers),
            };
        }

        $call = new AiCall(
            capability: AiCapability::Probe,
            provider: $provider,
            model: $providerModelId,
            context: AiCallContext::probe(),
            payload: new AiCallPayload(),
            options: AiCallOptions::fromArray(['skip_circuit_breaker' => true, 'skip_model_health' => true]),
        );

        try {
            /** @var int $status */
            $status = $this->pipeline->run(
                $call,
                fn (): int => $this->httpClient->request('GET', rtrim($listing['url'], '/').'/'.ltrim($providerModelId, '/'), [
                    'headers' => $headers,
                    'timeout' => self::PROBE_TIMEOUT_SECONDS,
                ])->getStatusCode(),
            )->value;
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability probe failed', [
                'provider' => $provider,
                'model' => $providerModelId,
                'error' => $e->getMessage(),
            ]);

            return ModelProbeResult::Inconclusive;
        }

        // 400 is included because OpenAI-compatible providers answer an unknown
        // model with "model_not_found" under either status. 401/403/429/5xx say
        // nothing about the model and must stay inconclusive.
        return match (true) {
            $status >= 200 && $status < 300 => ModelProbeResult::Alive,
            404 === $status, 400 === $status => ModelProbeResult::Gone,
            default => ModelProbeResult::Inconclusive,
        };
    }

    /**
     * The public list proves nothing about the key. A provider that lists
     * its models behind the key is unreachable when the key is rejected, and
     * so is this one: the key endpoint is asked first, and without its yes
     * the public list is not asked at all. The health probe has checked the
     * key by then and says so ({@see fetch()}, `$keyAccepted`); the
     * availability check has not.
     *
     * @param array<string, string> $headers the headers of the key check, with the key filled in
     *
     * @return ProviderModelListing|null null when the provider accepted the key
     */
    private function keyRefused(string $provider, string $method, string $url, array $headers): ?ProviderModelListing
    {
        try {
            $status = $this->httpClient->request($method, $url, [
                'headers' => $headers,
                'timeout' => self::TIMEOUT_SECONDS,
            ])->getStatusCode();
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability key check failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return ProviderModelListing::unreachable('Could not check the provider key: '.$e->getMessage());
        }

        return $status >= 200 && $status < 300
            ? null
            : ProviderModelListing::unreachable(sprintf('The provider API returned HTTP %d.', $status));
    }

    /**
     * Every id the provider's public list serves right now: the pins of the
     * HuggingFace router, the models of OpenRouter. The list is public, so
     * the key is not sent. A list that cannot be read, or that names nothing
     * that is served, is unreachable and never an empty catalog.
     */
    private function fetchPublicList(string $provider): ProviderModelListing
    {
        $openRouter = OpenRouterServedModels::PROVIDER === $provider;
        $name = $openRouter ? 'OpenRouter' : 'The HuggingFace router';

        try {
            $response = $this->httpClient->request('GET', $openRouter ? OpenRouterServedModels::MODELS_URL : HuggingFaceRouterPins::MODELS_URL, [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                return ProviderModelListing::unreachable(sprintf('%s returned HTTP %d.', $name, $status));
            }

            $body = $response->toArray(false);
            $served = $openRouter ? OpenRouterServedModels::served($body) : HuggingFaceRouterPins::served($body);
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability listing failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return ProviderModelListing::unreachable(sprintf('Could not read %s model list: %s', $openRouter ? 'the OpenRouter' : 'the HuggingFace router', $e->getMessage()));
        }

        if ([] !== $served) {
            return ProviderModelListing::ok($served);
        }

        return ProviderModelListing::unreachable($openRouter ? 'OpenRouter returned no recognisable model list.' : 'The HuggingFace router returned no model with a live partner.');
    }

    /**
     * Ask the provider's public single-model address about one id: the
     * HuggingFace router about the model of a pin, OpenRouter about the
     * hosts of a model. The verdict is {@see HuggingFaceRouterPins::verdict()}
     * or {@see OpenRouterServedModels::verdict()}: gone only on the
     * provider's own word, open on everything else.
     */
    private function probePublicModel(string $provider, string $providerModelId): ModelProbeResult
    {
        $openRouter = OpenRouterServedModels::PROVIDER === $provider;
        $url = $openRouter ? OpenRouterServedModels::endpointsUrl($providerModelId) : HuggingFaceRouterPins::modelUrl($providerModelId);
        if (null === $url) {
            return ModelProbeResult::Inconclusive;
        }

        $call = new AiCall(
            capability: AiCapability::Probe,
            provider: $provider,
            model: $providerModelId,
            context: AiCallContext::probe(),
            payload: new AiCallPayload(),
            options: AiCallOptions::fromArray(['skip_circuit_breaker' => true, 'skip_model_health' => true]),
        );

        try {
            /** @var array{status: int, body: array<mixed>} $answer */
            $answer = $this->pipeline->run(
                $call,
                function () use ($url): array {
                    $response = $this->httpClient->request('GET', $url, [
                        'headers' => ['Accept' => 'application/json'],
                        'timeout' => self::PROBE_TIMEOUT_SECONDS,
                        'max_redirects' => 0,
                    ]);
                    $status = $response->getStatusCode();

                    return [
                        'status' => $status,
                        'body' => $status >= 200 && $status < 300 ? $response->toArray(false) : [],
                    ];
                },
            )->value;
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability probe failed', [
                'provider' => $provider,
                'model' => $providerModelId,
                'error' => $e->getMessage(),
            ]);

            return ModelProbeResult::Inconclusive;
        }

        return $openRouter
            ? OpenRouterServedModels::verdict($answer['status'], $answer['body'])
            : HuggingFaceRouterPins::verdict($providerModelId, $answer['status'], $answer['body']);
    }

    /**
     * The check an xAI name has of its own, or null when it is an id of
     * `/v1/models` and is asked there like every other model.
     *
     * @return self::XAI_CHECK_*|null
     */
    private static function xaiCheckOf(string $providerModelId): ?string
    {
        $id = mb_strtolower($providerModelId);

        return match (true) {
            str_starts_with($id, 'grok-voice-'), self::XAI_TEXT_TO_SPEECH === $id => self::XAI_CHECK_VOICE,
            self::XAI_SPEECH_TO_TEXT === $id => self::XAI_CHECK_TRANSCRIPTION,
            'grok-imagine-image-quality' === $id => self::XAI_CHECK_IMAGE,
            default => null,
        };
    }

    /**
     * Confirm an xAI speech-to-speech id, or xAI text to speech, through the
     * voice roster.
     *
     * The roster is shared by Grok Voice and xAI text-to-speech, and it is
     * the only free read that stays 200 while the realtime socket is up.
     * `POST /v1/tts` reads its voices from it. An empty or unreadable roster
     * says nothing, so it stays inconclusive.
     *
     * A roster that is not there retires a Grok Voice id: the roster is the
     * voice product. It never retires text to speech. That row is called at
     * `POST /v1/tts`, and the roster is its neighbour: a provider may move
     * the list and keep the endpoint. Requests that fail are what takes the
     * row offline then (ModelHealthRecorder), as for speech to text.
     *
     * @param array<string, string> $headers
     */
    private function probeXaiVoice(string $provider, string $providerModelId, string $listingUrl, array $headers): ModelProbeResult
    {
        $roster = $this->fetchXaiRoster($provider, $providerModelId, $listingUrl, '/tts/voices', $headers);
        if (null === $roster) {
            return ModelProbeResult::Inconclusive;
        }

        $status = $roster['status'];
        if ($status >= 200 && $status < 300) {
            $voices = $roster['body']['voices'] ?? null;

            return is_array($voices) && [] !== $voices
                ? ModelProbeResult::Alive
                : ModelProbeResult::Inconclusive;
        }

        // Auth and rate-limit answers say nothing about the model, and a
        // missing roster says nothing about the endpoint next to it.
        if (404 !== $status || self::XAI_TEXT_TO_SPEECH === mb_strtolower($providerModelId)) {
            return ModelProbeResult::Inconclusive;
        }

        return ModelProbeResult::Gone;
    }

    /**
     * Ask whether xAI still routes speech to text, without a transcription.
     *
     * No roster and no list names transcription. The free read is the path
     * itself: `GET /v1/stt` is where streaming transcription upgrades to a
     * WebSocket, behind the same key check as the upload. A plain GET with
     * an accepted key is refused there for the missing upgrade (400
     * "Connection header did not include 'upgrade'", read 2026-12-24), and
     * that refusal shows the path is served. A refused key answers 400 as
     * well, with another text, so the status alone is no answer: the text
     * has to name the upgrade and the connection, header or WebSocket it is
     * missing on. "Upgrade your plan" is no such answer.
     *
     * Never gone. The check asks the neighbour of the upload, not the upload:
     * a 404 here would say that the streaming handshake left, and a provider
     * may drop that and keep `POST /v1/stt`. Requests that fail are what
     * takes the row offline then (ModelHealthRecorder).
     *
     * @param array<string, string> $headers
     */
    private function probeXaiTranscription(string $provider, string $providerModelId, string $listingUrl, array $headers): ModelProbeResult
    {
        $answer = $this->askXaiSibling($provider, $providerModelId, $listingUrl, '/stt', $headers);
        if (null === $answer) {
            return ModelProbeResult::Inconclusive;
        }

        $asksForTheUpgrade = self::HTTP_UPGRADE_REQUIRED === $answer['status']
            || (400 === $answer['status'] && self::namesTheMissingUpgrade($answer['content']));

        return $asksForTheUpgrade ? ModelProbeResult::Alive : ModelProbeResult::Inconclusive;
    }

    private static function namesTheMissingUpgrade(string $body): bool
    {
        return 1 === preg_match('/upgrade/i', $body)
            && 1 === preg_match('/connection|websocket|header/i', $body);
    }

    /**
     * Confirm xAI's quality image alias through the image-generation roster.
     *
     * `grok-imagine-image-quality` is accepted by image generation and is not
     * a row of `GET /v1/models`. A 404 there used to mark the alias offline
     * and route traffic away from a model that still draws. The roster is
     * the free read: alive when it offers the base image model or this id,
     * gone only when the roster itself is missing.
     *
     * @param array<string, string> $headers
     */
    private function probeXaiImage(string $provider, string $providerModelId, string $listingUrl, array $headers): ModelProbeResult
    {
        $roster = $this->fetchXaiRoster($provider, $providerModelId, $listingUrl, '/image-generation-models', $headers);
        if (null === $roster) {
            return ModelProbeResult::Inconclusive;
        }

        $status = $roster['status'];
        if ($status >= 200 && $status < 300) {
            return $this->xaiImageRosterConfirms($roster['body'], $providerModelId)
                ? ModelProbeResult::Alive
                : ModelProbeResult::Inconclusive;
        }

        // A missing roster means the image product itself is gone. Auth and
        // rate-limit answers still say nothing about the alias.
        return 404 === $status ? ModelProbeResult::Gone : ModelProbeResult::Inconclusive;
    }

    /**
     * Read a sibling xAI roster (`/tts/voices`, `/image-generation-models`).
     * A roster that answers 2xx with something else than a JSON object says
     * nothing, as a roster that cannot be reached.
     *
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: array<mixed>}|null
     */
    private function fetchXaiRoster(string $provider, string $providerModelId, string $listingUrl, string $rosterPath, array $headers): ?array
    {
        $answer = $this->askXaiSibling($provider, $providerModelId, $listingUrl, $rosterPath, $headers);
        if (null === $answer) {
            return null;
        }
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return ['status' => $answer['status'], 'body' => []];
        }

        $body = json_decode($answer['content'], true);

        return is_array($body) ? ['status' => $answer['status'], 'body' => $body] : null;
    }

    /**
     * GET a sibling of xAI's `/models` listing (`/tts/voices`, `/stt`,
     * `/image-generation-models`) through the probe pipeline.
     *
     * @param array<string, string> $headers
     *
     * @return array{status: int, content: string}|null null when the path cannot be derived or the call fails
     */
    private function askXaiSibling(string $provider, string $providerModelId, string $listingUrl, string $path, array $headers): ?array
    {
        $url = preg_replace('#/models$#', $path, rtrim($listingUrl, '/'));
        if (!is_string($url) || $url === rtrim($listingUrl, '/')) {
            return null;
        }

        $call = new AiCall(
            capability: AiCapability::Probe,
            provider: $provider,
            model: $providerModelId,
            context: AiCallContext::probe(),
            payload: new AiCallPayload(),
            options: AiCallOptions::fromArray(['skip_circuit_breaker' => true, 'skip_model_health' => true]),
        );

        try {
            /** @var array{status: int, content: string} $answer */
            $answer = $this->pipeline->run(
                $call,
                function () use ($url, $headers): array {
                    $response = $this->httpClient->request('GET', $url, [
                        'headers' => $headers,
                        'timeout' => self::PROBE_TIMEOUT_SECONDS,
                    ]);

                    return ['status' => $response->getStatusCode(), 'content' => $response->getContent(false)];
                },
            )->value;

            return $answer;
        } catch (\Throwable $e) {
            $this->logger->warning('Model availability probe failed', [
                'provider' => $provider,
                'model' => $providerModelId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The quality alias has no row of its own. The base image model, or the
     * alias id if xAI starts listing it, is enough to keep it.
     *
     * @param array<mixed> $body
     */
    private function xaiImageRosterConfirms(array $body, string $providerModelId): bool
    {
        $models = $body['models'] ?? null;
        if (!is_array($models)) {
            return false;
        }

        $wanted = [
            'grok-imagine-image' => true,
            mb_strtolower($providerModelId) => true,
        ];
        foreach ($models as $entry) {
            $id = is_string($entry) ? $entry : (is_array($entry) ? ($entry['id'] ?? null) : null);
            if (is_string($id) && isset($wanted[mb_strtolower($id)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    private function extractModelIds(array $payload): array
    {
        $ids = [];

        foreach ($this->entries($payload, 'data') as $entry) {
            $id = $entry['id'] ?? null;
            if (is_string($id) && '' !== $id) {
                $ids[] = $id;
            }
        }

        foreach ($this->entries($payload, 'models') as $entry) {
            $name = $entry['name'] ?? null;
            if (is_string($name) && '' !== $name) {
                $ids[] = preg_replace('#^models/#', '', $name) ?? $name;
            }
        }

        return $ids;
    }

    /**
     * Release dates from `data[].created` (unix seconds: OpenAI, xAI, Groq)
     * or `data[].created_at` (RFC 3339: Anthropic). Google lists none.
     *
     * @param array<mixed> $payload
     *
     * @return array<string, int>
     */
    private function extractReleaseDates(array $payload): array
    {
        $dates = [];

        foreach ($this->entries($payload, 'data') as $entry) {
            $id = $entry['id'] ?? null;
            if (!is_string($id) || '' === $id) {
                continue;
            }

            $raw = $entry['created'] ?? $entry['created_at'] ?? null;
            $timestamp = match (true) {
                is_int($raw) => $raw,
                is_string($raw) && '' !== $raw => strtotime($raw),
                default => false,
            };
            if (false !== $timestamp && $timestamp > 0) {
                $dates[$id] = $timestamp;
            }
        }

        return $dates;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return list<array<mixed>>
     */
    private function entries(array $payload, string $key): array
    {
        $list = $payload[$key] ?? null;
        if (!is_array($list)) {
            return [];
        }

        $entries = [];
        foreach ($list as $entry) {
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
