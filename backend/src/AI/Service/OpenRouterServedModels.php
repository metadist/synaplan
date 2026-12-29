<?php

declare(strict_types=1);

namespace App\AI\Service;

/**
 * What OpenRouter says about the model ids we send to it (#4145).
 *
 * The key check (`/key`) proves the key and names no model. Two public
 * addresses do, for free and without a key, as they answered on 2026-12-25:
 *
 *   - `GET /api/v1/models` lists every model OpenRouter serves, on one page
 *     (`data[].id`, lowercase, with its variants: `:free`, `:batch`, `:tee`).
 *     One read settles every row whose id it names.
 *   - `GET /api/v1/models/<lab>/<model>/endpoints` answers for one model:
 *     its hosts, or 404 for an id OpenRouter does not know. It is asked only
 *     about an id the list did not name, and it is what makes "not in the
 *     list" into "OpenRouter does not serve this". A routing suffix the list
 *     never names (`:nitro`) is answered there with the hosts of its model.
 *
 * A model without a host at this moment is not gone: `openrouter/auto` has
 * none and answers. Only the 404 retires a row.
 *
 * This class holds the rules and reads no network. {@see ProviderModelInventory}
 * makes the requests.
 */
final class OpenRouterServedModels
{
    public const PROVIDER = 'openrouter';
    public const MODELS_URL = 'https://openrouter.ai/api/v1/models';

    /** `z-ai/glm-5.4`, also with a variant or a routing suffix: `:free`, `:nitro`. */
    private const ID = '#^[a-z0-9][a-z0-9._-]*/[a-z0-9][a-z0-9._-]*(?::[a-z0-9][a-z0-9._-]*)?$#iD';

    private function __construct()
    {
    }

    /**
     * Every id the list names, lowercased.
     *
     * @param array<mixed> $body the decoded answer of {@see MODELS_URL}
     *
     * @return list<string> empty when the body is no model list
     */
    public static function served(array $body): array
    {
        $rows = $body['data'] ?? null;
        if (!\is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = \is_array($row) ? ($row['id'] ?? null) : null;
            if (\is_string($id) && '' !== trim($id)) {
                $ids[] = mb_strtolower(trim($id));
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Where OpenRouter answers for the hosts of this id, or null when the id
     * is not one a request can be built from (a moving `~` alias, a bare name).
     */
    public static function endpointsUrl(string $providerModelId): ?string
    {
        $id = trim($providerModelId);
        if (1 !== preg_match(self::ID, $id)) {
            return null;
        }

        // The pattern leaves only characters a path takes as they are.
        return self::MODELS_URL.'/'.$id.'/endpoints';
    }

    /**
     * The verdict for one id from the answer of {@see endpointsUrl()}.
     *
     * Gone needs OpenRouter's own word that it does not know the model.
     * Every other answer leaves the question open, a list of no hosts too.
     *
     * @param array<mixed> $body the decoded answer, empty unless the status is 2xx
     */
    public static function verdict(int $status, array $body): ModelProbeResult
    {
        if (404 === $status) {
            return ModelProbeResult::Gone;
        }
        if ($status < 200 || $status >= 300) {
            return ModelProbeResult::Inconclusive;
        }

        $endpoints = \is_array($body['data'] ?? null) ? ($body['data']['endpoints'] ?? null) : null;

        return \is_array($endpoints) && [] !== $endpoints ? ModelProbeResult::Alive : ModelProbeResult::Inconclusive;
    }
}
