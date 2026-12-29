<?php

declare(strict_types=1);

namespace App\AI\Provider\Mistral;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The voices of a Mistral account, read from `GET /v1/audio/voices` (#4144).
 *
 * As the API answered on 2026-12-25:
 *
 * - the voices are under `items`, in pages: `{"items": [...], "total": 73,
 *   "page": 1, "page_size": 10, "total_pages": 8}` without a query;
 * - `limit` sets the page size and is refused above 100 (HTTP 422);
 * - `offset` moves through the list; `page` is ignored;
 * - a voice names its `languages` (`de`, `en_us`, `fr_fr`), its `type`
 *   (`preset` for the ones Mistral ships) and the speech models it works with
 *   (`compatible_tts_models`, missing on some).
 *
 * A list that could not be read is logged and not kept: the next call asks
 * again. A list that was read is kept for the lifetime of the instance and
 * for the key it was read with: another key is another account, whose own
 * voices differ.
 */
final class MistralVoiceCatalog
{
    public const ENDPOINT = 'https://api.mistral.ai/v1/audio/voices';

    /** The largest page the API serves. */
    public const PAGE_SIZE = 100;

    /** Stops a list whose `total` is never reached. */
    private const MAX_PAGES = 50;

    private const TIMEOUT_SECONDS = 30;

    private const PRESET = 'preset';

    /** @var list<array<string, mixed>>|null */
    private ?array $read = null;

    /** A fingerprint of the key the list was read with: another key is another account, with voices of its own. */
    private ?string $readWith = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Every voice the key can use, or null when the list could not be read.
     *
     * @return list<array<string, mixed>>|null
     */
    public function voices(#[\SensitiveParameter] string $apiKey): ?array
    {
        $with = hash('sha256', $apiKey);
        if (null !== $this->read && $with === $this->readWith) {
            return $this->read;
        }

        $voices = [];
        try {
            for ($page = 0; $page < self::MAX_PAGES; ++$page) {
                $response = $this->httpClient->request('GET', self::ENDPOINT, [
                    'auth_bearer' => $apiKey,
                    'query' => ['limit' => self::PAGE_SIZE] + ([] === $voices ? [] : ['offset' => \count($voices)]),
                    'timeout' => self::TIMEOUT_SECONDS,
                ]);
                $status = $response->getStatusCode();
                if (200 !== $status) {
                    $this->logger->warning('Mistral: the voice list was refused', ['status' => $status, 'read_so_far' => \count($voices)]);

                    return null;
                }
                $data = $response->toArray(false);
                $items = self::items($data);
                $voices = [...$voices, ...$items];
                $total = $data['total'] ?? null;
                if ([] === $items || !\is_int($total) || \count($voices) >= $total) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Mistral: the voice list could not be read', ['error' => $e->getMessage()]);

            return null;
        }

        $this->readWith = $with;

        return $this->read = $voices;
    }

    /**
     * A voice Mistral ships for a text nobody chose a voice for: one that
     * speaks the language and works with the speech model, else any that
     * works with the model. Null when the list holds none or was not read.
     */
    public function defaultFor(?string $language, string $model, #[\SensitiveParameter] string $apiKey): ?string
    {
        $usable = [];
        foreach ($this->voices($apiKey) ?? [] as $voice) {
            $slug = self::slug($voice);
            if (null !== $slug && self::isPreset($voice) && self::worksWith($voice, $model)) {
                $usable[$slug] = $voice;
            }
        }
        if (null !== $language) {
            foreach ($usable as $slug => $voice) {
                if (self::speaks($voice, $language)) {
                    return (string) $slug;
                }
            }
        }

        $first = array_key_first($usable);

        return null === $first ? null : (string) $first;
    }

    /**
     * The voices of one page: under `items`, under `voices` as older answers
     * had them, or the answer itself when it is a list.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function items(array $data): array
    {
        $items = $data['items'] ?? $data['voices'] ?? (array_is_list($data) ? $data : []);

        return \is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /**
     * The speech endpoint takes the readable `slug` and the `id` alike.
     *
     * @param array<string, mixed> $voice
     */
    private static function slug(array $voice): ?string
    {
        $slug = $voice['slug'] ?? ($voice['id'] ?? ($voice['voice_id'] ?? null));

        return \is_string($slug) && '' !== $slug ? $slug : null;
    }

    /**
     * A voice a customer cloned is theirs to choose, never a default.
     *
     * @param array<string, mixed> $voice
     */
    private static function isPreset(array $voice): bool
    {
        return !isset($voice['type']) || self::PRESET === $voice['type'];
    }

    /**
     * A voice that names its speech models works with those only.
     *
     * @param array<string, mixed> $voice
     */
    private static function worksWith(array $voice, string $model): bool
    {
        $models = $voice['compatible_tts_models'] ?? null;

        return !\is_array($models) || \in_array($model, $models, true);
    }

    /**
     * `de` speaks German also as `de_DE`, and `en` matches `en_us` and `en_GB`.
     *
     * @param array<string, mixed> $voice
     */
    private static function speaks(array $voice, string $language): bool
    {
        $target = strtolower(substr($language, 0, 2));
        $languages = $voice['languages'] ?? null;
        if ('' === $target || !\is_array($languages)) {
            return false;
        }
        foreach ($languages as $spoken) {
            if (\is_string($spoken) && str_starts_with(strtolower($spoken), $target)) {
                return true;
            }
        }

        return false;
    }
}
