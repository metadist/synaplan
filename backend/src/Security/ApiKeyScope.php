<?php

declare(strict_types=1);

namespace App\Security;

/**
 * API key scope vocabulary and the path → required-scope enforcement map.
 *
 * Historically {@see \App\Entity\ApiKey::hasScope()} was never called: any
 * `sk_*` key had full account access. That is the CORE-3 / July-local-agent
 * blocker this class closes. It is a *security fix*, so it must not break the
 * integrations that already rely on unscoped keys.
 *
 * `*` and {@see LEGACY} reach every path. Every other list is *restricted*
 * and reaches exactly the paths {@see requiredScopesForPath()} maps to it;
 * an empty list reaches nothing but the self-service paths. Migration
 * Version20261210120000 marked the keys that used to be full access (an
 * empty list, or only webhook scopes) as {@see LEGACY}, so they keep working.
 *
 * A manual key gets {@see API} unless its owner picks more
 * ({@see ApiKeyScopeVocabulary}). Desktop pairing ({@see pairingScopes()})
 * and the Outlook add-in connect flow ({@see addinScopes()}) mint their own
 * narrow lists, so a stolen laptop or mailbox is a revoke, not an account
 * takeover. No key, not even `*`, manages keys ({@see isSessionOnly()}).
 *
 * This class is pure logic (no I/O), so it is unit-testable in isolation and is
 * the single source of truth shared by the entity and the enforcement
 * subscriber ({@see ApiKeyScopeSubscriber}).
 */
final class ApiKeyScope
{
    /** Explicit full access. */
    public const WILDCARD = '*';

    /**
     * A key from before scopes were enforced. It reaches every path, as it
     * always did, but no tool or hub grant that needs `*` or its own scope.
     * Only the migration sets it; no form or API can choose it.
     */
    public const LEGACY = 'legacy';

    /**
     * The model gateway and nothing else: the OpenAI and Anthropic compatible
     * routes in {@see API_GATEWAY_PATHS}. The default for a manual key.
     */
    public const API = 'api';

    /** @var list<string> */
    public const API_GATEWAY_PATHS = [
        '/v1/chat/completions',
        '/v1/models',
        '/v1/embeddings',
        '/v1/images/generations',
        '/v1/messages',
        '/v1/messages/count_tokens',
        '/v1/coding/config',
    ];

    /** Chat models without assistants and Synaplan's tools ({@see ModelsOnlyKey}). */
    public const MODELS = 'models';

    /** The same and pictures, for the assistant in the office editor ({@see ModelsOnlyKey}). */
    public const OFFICE_ASSISTANT = 'office:assistant';

    /** Inbound webhooks: `webhooks:*` reaches every `/api/v1/webhooks` route. */
    public const WEBHOOKS_ALL = 'webhooks:*';
    public const WEBHOOKS_EMAIL = 'webhooks:email';
    public const WEBHOOKS_WHATSAPP = 'webhooks:whatsapp';

    /**
     * The WordPress plugin key. It maps to no path: the plugin's `/api.php`
     * calls look the key up themselves.
     */
    public const WIDGETS = 'widgets';

    /** `/v1/messages`, `/v1/models`, `/v1/messages/count_tokens`. */
    public const DESKTOP_MESSAGES = 'desktop:messages';

    /** `/mcp`. */
    public const DESKTOP_MCP = 'desktop:mcp';

    /** `/api/v1/files*` — upload/list/download the owner already may. */
    public const DESKTOP_FILES = 'desktop:files';

    /** Check-in / report (declared in Sprint A1, first enforced in Sprint A3). */
    public const DESKTOP_JOBS = 'desktop:jobs';

    /** Umbrella over every `desktop:` scope. */
    public const DESKTOP_ALL = 'desktop:*';

    /**
     * Add-in area scopes, minted by the Outlook add-in connect flow
     * (`AddinConnectView.vue`) since long before enforcement existed. They are
     * a live contract with every already-issued Synamail key, so the strings
     * are frozen — see the prefix map in {@see requiredScopesForPath()} for
     * what each one grants.
     */

    /** `/api/v1/messages*`, `/api/v1/tts*`, `/api/v1/config/models*`, plugin routes — the AI-action surface. */
    public const ADDIN_MESSAGES = 'messages:*';

    /** `/api/v1/chats*` — chat persistence (create chat, load history). */
    public const ADDIN_CHATS = 'chats:*';

    /** `/api/v1/files*` — upload/list/download the owner already may. */
    public const ADDIN_FILES = 'files:*';

    /** `/api/v1/rag*` — semantic search over the owner's documents. */
    public const ADDIN_RAG = 'rag:*';

    /** `GET /api/v1/groups*` — list groups the key's owner belongs to. */
    public const IAM_READ = 'iam:read';

    /** `/api/v1/admin/groups*` — create/rename/delete groups and memberships. Implies iam:read. */
    public const IAM_MANAGE = 'iam:manage';

    /** `/api/v1/agents*` — owner CRUD for Agent Builder assistants. */
    public const AGENTS_ALL = 'agents:*';

    /**
     * Platform-link scopes minted for a linked Nextcloud / ownCloud user.
     * Frozen strings (`POST /api/v1/admin/users/{id}/api-keys`); do not rename.
     */
    public const PLATFORM_CHAT = 'chat';

    public const PLATFORM_FILES = 'files';

    public const PLATFORM_RAG = 'rag';

    public const PLATFORM_MEMORIES = 'memories';

    /**
     * Unattended watches and trials. Existing linked and provisioned keys
     * never gain this; a person grants it on purpose.
     */
    public const PLATFORM_WATCH = 'cloud:watch';

    /**
     * Routes outside the prefix map that the platform-link apps call with a
     * person's key: summarize and translate, chat, media, and the memory
     * check before a chat (provisioned keys never carry `memories`). Exact
     * method and path, so a platform key never gains a whole prefix; the
     * scopes are added to whatever the prefix map already grants there.
     *
     * @var array<string, list<string>> "METHOD /path" => scopes
     */
    private const PLATFORM_ROUTES = [
        'POST /api/v1/summary/generate' => [self::PLATFORM_CHAT],
        'POST /api/v1/media/generate' => [self::PLATFORM_CHAT],
        'POST /v1/chat/completions' => [self::PLATFORM_CHAT],
        'GET /api/v1/config/memory-service/check' => [self::PLATFORM_CHAT, self::PLATFORM_MEMORIES],
        'POST /api/v1/cloud/status' => [self::PLATFORM_FILES],
        'POST /api/v1/cloud/trials' => [self::PLATFORM_WATCH],
    ];

    /**
     * Tool grant for `code_execution` / `code_run`. Not a path scope: `/v1/*`
     * stays gated by {@see DESKTOP_MESSAGES} or {@see API}. Only an explicit
     * `compute:run` or `*` grants it.
     */
    public const COMPUTE_RUN = 'compute:run';

    /**
     * `/v1/audio/transcriptions*` and Meeting notes. A meeting key cannot chat.
     */
    public const AUDIO_TRANSCRIBE = 'audio:transcribe';

    /**
     * The hub: the services a person shared, relayed through `/api/v1/hub`
     * and the MCP server. Read reaches the tools a service declares
     * read-only; write implies read. Like {@see COMPUTE_RUN}, only an explicit
     * grant or `*` reaches them ({@see grantsTool()}).
     */
    public const HUB_READ = 'hub:read';
    public const HUB_WRITE = 'hub:write';

    /**
     * Synaplan Demo key, minted by the private `synafreeapi_server` plugin with
     * exactly this one scope. It reaches the four gateway routes in
     * {@see FREEAPI_GATEWAY_PATHS} and `/v1/free/*`, nothing else, and only
     * after that plugin's gate marked the request ({@see FreeApiGatewayGuard}).
     */
    public const FREEAPI = 'freeapi';

    /** @var list<string> */
    public const FREEAPI_GATEWAY_PATHS = [
        '/v1/chat/completions',
        '/v1/embeddings',
        '/v1/images/generations',
        '/v1/models',
    ];

    /**
     * Paths an authenticated key may reach regardless of scopes: identity
     * introspection of the key's own account ("who am I") and the public
     * health probe. Both are read-only; `/api/health` carries no owner data
     * and is already reachable without a key, so presenting a restricted key
     * must not make it fail (Nextcloud "Test connection" calls this path).
     *
     * @var list<string>
     */
    private const SELF_SERVICE_PATHS = ['/api/v1/auth/me', self::HEALTH_PATH];
    private const HEALTH_PATH = '/api/health';

    /**
     * Paths no API key reaches ({@see isSessionOnly()}).
     *
     * @var list<string>
     */
    private const SESSION_ONLY_PREFIXES = ['/api/v1/apikeys', '/api/v1/cloud/watches/from-message', '/api/v1/oauth/consent', '/api/v1/hub/sharing', '/api/v1/subscription/reload', '/api/v1/coding-client/login'];

    private function __construct()
    {
    }

    /**
     * The exact scope set minted for a paired computer. Deliberately narrow:
     * a desktop key can chat, use MCP, move its own files, and run the job
     * loop — and nothing else (no admin, users, widgets, or webhooks).
     *
     * @return list<string>
     */
    public static function pairingScopes(): array
    {
        return [
            self::DESKTOP_MESSAGES,
            self::DESKTOP_MCP,
            self::DESKTOP_FILES,
            self::DESKTOP_JOBS,
        ];
    }

    /**
     * A key minted for a paired computer. A general `*` key is not included:
     * Claude Code and other full keys must still name a model.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function isPairedDesktop(array $scopes): bool
    {
        $normalized = self::normalize($scopes);
        if (\in_array(self::WILDCARD, $normalized, true)) {
            return false;
        }

        foreach ($normalized as $scope) {
            if (self::DESKTOP_ALL === $scope || str_starts_with($scope, 'desktop:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scope set the Outlook add-in connect flow mints
     * (`App\Service\PlatformLink\OutlookConnectService`). Frozen: already-issued
     * Synamail keys carry exactly this list.
     *
     * @return list<string>
     */
    public static function addinScopes(): array
    {
        return [
            self::ADDIN_MESSAGES,
            self::ADDIN_CHATS,
            self::ADDIN_FILES,
            self::ADDIN_RAG,
        ];
    }

    /**
     * Scopes minted for a linked Nextcloud / ownCloud user. Equal to the
     * strings `POST /api/v1/admin/users/{id}/api-keys` receives from the
     * partner apps (`chat`, `files`, `rag`, `cloud:watch`) plus `memories`
     * when the partner admin enabled them. A key already issued keeps the
     * list it was minted with; {@see requiredScopesForPath()} maps them.
     *
     * @return list<string>
     */
    public static function platformLinkScopes(bool $withMemories = false): array
    {
        $scopes = [self::PLATFORM_CHAT, self::PLATFORM_FILES, self::PLATFORM_RAG, self::PLATFORM_WATCH];
        if ($withMemories) {
            $scopes[] = self::PLATFORM_MEMORIES;
        }

        return $scopes;
    }

    /**
     * The scope list a provisioned Nextcloud / ownCloud user key carries
     * when memories are off. Kept next to {@see platformLinkScopes()} so
     * tests can assert equality without importing the partner app.
     *
     * @return list<string>
     */
    public static function provisionedPlatformScopes(): array
    {
        return [self::PLATFORM_CHAT, self::PLATFORM_FILES, self::PLATFORM_RAG, self::PLATFORM_WATCH];
    }

    /**
     * Actions of the signed-in person in Synaplan itself: pinning a chat
     * turn into a watch, allowing a cloud to act for them (OAuth consent; a
     * key that could consent would turn itself into a grant that outlives
     * it), and choosing what the hub shares (a key could widen its own
     * reach), and managing API keys (a leaked key could mint, re-enable or
     * widen keys and outlive its own revocation), and the reload settings
     * (switching the automatic reload on is the person's consent to
     * charges; one a key gave would outlive the key). Every API key is
     * refused, including a `*` key; a key may still revoke itself
     * ({@see isSelfRevoke()}).
     * Every method is refused: `$method` is part of the call shape and is
     * not a filter.
     */
    public static function isSessionOnly(string $method, string $path): bool
    {
        $path = self::decodedPath($path);
        foreach (self::SESSION_ONLY_PREFIXES as $prefix) {
            if (self::matchesPrefix($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Symfony matches the decoded path. One decode is not enough for a
     * double-encoded segment (`%2566` → `%66` → `f`).
     */
    private static function decodedPath(string $path): string
    {
        $current = $path;
        for ($i = 0; $i < 3; ++$i) {
            $next = rawurldecode($current);
            if ($next === $current) {
                return $current;
            }
            $current = $next;
        }

        return $current;
    }

    /**
     * A Synaplan Demo key: the scope list is exactly `['freeapi']`. Only such a
     * key is ever gated by the Demo plugin.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function isFreeApiKey(array $scopes): bool
    {
        return [self::FREEAPI] === self::normalize($scopes);
    }

    /**
     * Any restricted key that names `freeapi`, including a malformed mix such
     * as `['freeapi', 'chat']`. Such a key must pass the Demo gate on every
     * `/v1` route, or it is refused.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function carriesFreeApi(array $scopes): bool
    {
        return self::isRestricted($scopes) && \in_array(self::FREEAPI, self::normalize($scopes), true);
    }

    /**
     * A key is restricted unless its scope list contains `*` or {@see LEGACY}.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function isRestricted(array $scopes): bool
    {
        $normalized = self::normalize($scopes);

        return !\in_array(self::WILDCARD, $normalized, true) && !\in_array(self::LEGACY, $normalized, true);
    }

    /**
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function isLegacy(array $scopes): bool
    {
        return \in_array(self::LEGACY, self::normalize($scopes), true);
    }

    /**
     * Whether a restricted key with $scopes may reach $path.
     *
     * Only meaningful for restricted keys — callers gate with
     * {@see isRestricted()} first (an unrestricted key is always allowed).
     *
     * Prefix map (v1):
     *   /v1/free/                → freeapi
     *   /v1/chat/completions, /v1/embeddings, /v1/images/generations,
     *   /v1/models               → api OR freeapi OR desktop:messages
     *   /v1/messages, /v1/messages/count_tokens,
     *   /v1/coding/config        → api OR desktop:messages
     *   /v1/chat/completions, /v1/models, /v1/coding/config → also models
     *   /v1/chat/completions, /v1/models, /v1/images/generations
     *                            → also office:assistant
     *   /v1/                     → desktop:messages
     *   /mcp                     → desktop:mcp OR hub:read OR hub:write
     *   /api/v1/hub              → hub:read OR hub:write (not /sharing: session only)
     *   /api/v1/desktop/         → desktop:jobs
     *   /api/v1/files            → desktop:files OR files:* OR files
     *                              (platform-link keys mint the bare name)
     *   /api/v1/messages         → messages:* OR chat
     *   /api/v1/tts              → messages:* OR chat (read-aloud of an AI answer)
     *   /api/v1/config/models    → messages:* OR chat (read-only model info)
     *   /api/v1/user/{id}/plugins→ messages:* OR chat (plugin AI features, e.g.
     *                              Synamail contact profiling)
     *   /api/v1/chats            → chats:* OR chat
     *   /api/v1/rag              → rag:* OR rag
     *   /api/v1/user/memories    → memories (platform-link optional grant)
     *   /api/v1/groups           → iam:read
     *   /api/v1/iam              → iam:read
     *   /api/v1/me/shared        → iam:read
     *   /api/v1/shares           → iam:manage (implies iam:read)
     *   /api/v1/admin/groups     → iam:manage (implies iam:read)
     *   /api/v1/admin/audit      → iam:read
     *   /api/v1/admin/users/{id}/resources → iam:read
     *   /api/v1/agents           → agents:*
     *   /api/v1/webhooks/email   → webhooks:email OR webhooks:*
     *   /api/v1/webhooks/whatsapp→ webhooks:whatsapp OR webhooks:*
     *   /api/v1/webhooks         → webhooks:*
     *   /api/v1/apikeys          → no key (session only, except self-revoke)
     *   /api/v1/subscription/reload → no key (session only)
     *   POST /api/v1/summary/generate, POST /api/v1/media/generate,
     *   POST /v1/chat/completions → also chat (exact routes, PLATFORM_ROUTES)
     *   POST /api/v1/platform-links/identities/adopt → chat, files or rag
     *   POST /api/v1/cloud/status, GET /api/v1/cloud/files → files
     *   /api/v1/platform-links/deliveries, /pickups, PUT read-scope, POST sources/events,
     *   PUT oidc-cloud → files
     *   /api/v1/cloud/watches (not from-message), POST /api/v1/cloud/trials → cloud:watch
     *   POST /api/v1/cloud/watches/from-message → no key (session only)
     *   GET /api/v1/config/memory-service/check → chat OR memories
     *   /api/v1/auth/me          → any key except one naming `freeapi`, and `models` or
     *                              `office:assistant` alone (self-service identity, see SELF_SERVICE_PATHS)
     *   /api/health              → any key except one naming `freeapi` (public
     *                              health probe; a restricted key must not 403 it)
     *   everything else          → denied for a restricted key (a scoped key
     *                              must never administer the instance)
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function allows(array $scopes, string $path, string $method = ''): bool
    {
        $normalized = self::normalize($scopes);

        if (self::isSessionOnly($method, $path)) {
            return false;
        }

        // A Demo key belongs to the shared Demo account; "who am I" would hand
        // that account's identity to every install holding a key. A coding
        // client and the editor were allowed the models, not the person's profile.
        $hidesOwner = \in_array($normalized, [[self::MODELS], [self::OFFICE_ASSISTANT]], true) && self::HEALTH_PATH !== $path;
        if (\in_array($path, self::SELF_SERVICE_PATHS, true) && !$hidesOwner && !\in_array(self::FREEAPI, $normalized, true)) {
            return true;
        }

        if (\in_array(self::WILDCARD, $normalized, true)) {
            return true;
        }

        foreach (self::requiredScopesForPath($path, $method) as $required) {
            if (self::grants($normalized, $required)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the request is a key revoking *itself* (the Synamail sign-out
     * flow). Always allowed for any valid key regardless of scopes: it is
     * security-positive — a leaked key can only destroy itself, never touch
     * the owner's other keys.
     */
    public static function isSelfRevoke(string $method, string $path, int $keyId): bool
    {
        return 'DELETE' === strtoupper($method) && sprintf('/api/v1/apikeys/%d', $keyId) === $path;
    }

    /**
     * The scopes that satisfy a path, in the enforcement prefix order. An empty
     * list means "no restricted key may reach this path" (deny).
     *
     * @return list<string>
     */
    public static function requiredScopesForPath(string $path, string $method = ''): array
    {
        $scopes = self::prefixScopes($path, $method);
        $route = [...self::PLATFORM_ROUTES[strtoupper($method).' '.$path] ?? [], ...ModelsOnlyKey::scopesThatReach($path)];

        return [] === $route ? $scopes : array_values(array_unique([...$scopes, ...$route]));
    }

    /**
     * @return list<string>
     */
    private static function prefixScopes(string $path, string $method): array
    {
        $gateway = self::gatewayScopes($path);
        if (null !== $gateway) {
            return $gateway;
        }

        if ('/mcp' === $path || str_starts_with($path, '/mcp')) {
            return [self::DESKTOP_MCP, self::HUB_READ, self::HUB_WRITE];
        }

        if (self::matchesPrefix($path, '/api/v1/hub') && !self::isSessionOnly($method, $path)) {
            return [self::HUB_READ, self::HUB_WRITE];
        }

        if (self::matchesPrefix($path, '/api/v1/desktop')) {
            return [self::DESKTOP_JOBS];
        }

        if (self::matchesPrefix($path, '/api/v1/files')) {
            return [self::DESKTOP_FILES, self::ADDIN_FILES, self::PLATFORM_FILES];
        }

        $path = self::decodedPath($path);

        if (self::isSessionOnly($method, $path)) {
            return [];
        }

        if (self::matchesPrefix($path, '/api/v1/cloud/watches')) {
            return [self::PLATFORM_WATCH];
        }

        if (self::isPlatformFiles(strtoupper($method), $path)) {
            return [self::PLATFORM_FILES];
        }

        if (self::matchesPrefix($path, '/api/v1/messages')
            || self::matchesPrefix($path, '/api/v1/tts')
            || self::matchesPrefix($path, '/api/v1/config/models')
            || 1 === preg_match('#^/api/v1/user/\d+/plugins(/|$)#', $path)
        ) {
            return [self::ADDIN_MESSAGES, self::PLATFORM_CHAT];
        }

        $chat = self::chatReadScopes($method, $path);
        if (null !== $chat) {
            return $chat;
        }

        if (self::matchesPrefix($path, '/api/v1/rag')) {
            return [self::ADDIN_RAG, self::PLATFORM_RAG];
        }

        if (self::matchesPrefix($path, '/api/v1/user/memories')) {
            return [self::PLATFORM_MEMORIES];
        }

        if (self::matchesPrefix($path, '/api/v1/groups')
            || self::matchesPrefix($path, '/api/v1/iam')
            || self::matchesPrefix($path, '/api/v1/me/shared')
            || self::matchesPrefix($path, '/api/v1/admin/audit')
            || 1 === preg_match('#^/api/v1/admin/users/\d+/resources$#', $path)
        ) {
            return [self::IAM_READ];
        }

        if (self::matchesPrefix($path, '/api/v1/shares')
            || self::matchesPrefix($path, '/api/v1/admin/groups')
            || self::matchesPrefix($path, '/api/v1/admin/config/locks')
        ) {
            return [self::IAM_MANAGE];
        }

        if (self::matchesPrefix($path, '/api/v1/agents')) {
            return [self::AGENTS_ALL];
        }

        $webhook = self::webhookScopes($path);
        if (null !== $webhook) {
            return $webhook;
        }

        // The sidecar key may save a transcript. Listing notes and the
        // operator snippet stay on a signed-in session, not this key.
        if ('POST' === strtoupper($method) && '/api/v1/opendesk/meeting-notes' === $path) {
            return [self::AUDIO_TRANSCRIBE];
        }

        return [];
    }

    /**
     * Chat keys read their chats and poll a video job they started.
     * The service still checks the job owner.
     *
     * @return list<string>|null
     */
    private static function chatReadScopes(string $method, string $path): ?array
    {
        if (self::matchesPrefix($path, '/api/v1/chats')) {
            return [self::ADDIN_CHATS, self::PLATFORM_CHAT];
        }

        if ('GET' === strtoupper($method) && 1 === preg_match('#^/api/v1/media/video/jobs/[a-f0-9]{32}$#', $path)) {
            return [self::PLATFORM_CHAT];
        }

        return null;
    }

    /**
     * The `/v1` gateway: OpenAI and Anthropic compatible routes, the Demo
     * gateway and the desktop routes. Null for any other path.
     *
     * @return list<string>|null
     */
    private static function gatewayScopes(string $path): ?array
    {
        if (self::matchesPrefix($path, '/v1/audio/transcriptions')) {
            return [self::AUDIO_TRANSCRIBE, self::DESKTOP_MESSAGES];
        }

        if (self::matchesPrefix($path, '/v1/free')) {
            return [self::FREEAPI];
        }

        // Both scopes: a list of only `freeapi` would lock desktop keys out.
        if (\in_array($path, self::FREEAPI_GATEWAY_PATHS, true)) {
            return [self::API, self::FREEAPI, self::DESKTOP_MESSAGES];
        }

        if (\in_array($path, self::API_GATEWAY_PATHS, true)) {
            return [self::API, self::DESKTOP_MESSAGES];
        }

        if ('/v1' === $path || str_starts_with($path, '/v1/')) {
            return [self::DESKTOP_MESSAGES];
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private static function webhookScopes(string $path): ?array
    {
        if (self::matchesPrefix($path, '/api/v1/webhooks/email')) {
            return [self::WEBHOOKS_EMAIL];
        }

        if (self::matchesPrefix($path, '/api/v1/webhooks/whatsapp')) {
            return [self::WEBHOOKS_WHATSAPP];
        }

        return self::matchesPrefix($path, '/api/v1/webhooks') ? [self::WEBHOOKS_ALL] : null;
    }

    /** `$prefix` itself, or anything below `$prefix/` — never `$prefix<other-chars>`. */
    private static function isPlatformFiles(string $method, string $path): bool
    {
        return ('POST' === $method && '/api/v1/cloud/status' === $path)
            || ('GET' === $method && self::matchesPrefix($path, '/api/v1/cloud/files'))
            || self::matchesPrefix($path, '/api/v1/platform-links/deliveries')
            || self::matchesPrefix($path, '/api/v1/platform-links/pickups')
            || ('PUT' === $method && '/api/v1/platform-links/read-scope' === $path)
            || ('PUT' === $method && '/api/v1/platform-links/oidc-cloud' === $path)
            || ('POST' === $method && '/api/v1/platform-links/sources/events' === $path);
    }

    private static function matchesPrefix(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /**
     * Whether $scopes grant a tool (not a path): the scope itself or `*`.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function grantsTool(array $scopes, string $required): bool
    {
        $normalized = self::normalize($scopes);
        if (\in_array(self::WILDCARD, $normalized, true)) {
            return true;
        }

        return \in_array($required, $normalized, true);
    }

    /**
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function grantsComputeRun(array $scopes): bool
    {
        return self::grantsTool($scopes, self::COMPUTE_RUN);
    }

    /**
     * The hub grant of $scopes: `write`, `read` or null. Explicit only, like
     * {@see grantsTool()}; `hub:write` implies read.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function hubGrant(array $scopes): ?string
    {
        if (self::grantsTool($scopes, self::HUB_WRITE)) {
            return 'write';
        }

        return self::grantsTool($scopes, self::HUB_READ) ? 'read' : null;
    }

    /**
     * Whether a key may use Synaplan's own tools on `/mcp` (chat, knowledge,
     * memories): full access, `desktop:mcp` or `desktop:*`. Any other scope
     * a key holds besides its hub scope does not open them.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function grantsMcpServer(array $scopes): bool
    {
        $normalized = self::normalize($scopes);

        return !self::isRestricted($normalized) || self::grants($normalized, self::DESKTOP_MCP);
    }

    /**
     * A key that reaches `/mcp` through its hub scope alone: it sees the hub
     * and none of Synaplan's own tools.
     *
     * @param list<string>|array<int|string, mixed> $scopes
     */
    public static function isHubOnly(array $scopes): bool
    {
        return null !== self::hubGrant($scopes) && !self::grantsMcpServer($scopes);
    }

    /**
     * Does $scopes grant $required, honouring the `desktop:*` umbrella?
     *
     * @param list<string> $scopes
     */
    private static function grants(array $scopes, string $required): bool
    {
        if (\in_array($required, $scopes, true)) {
            return true;
        }

        if (str_starts_with($required, 'desktop:') && \in_array(self::DESKTOP_ALL, $scopes, true)) {
            return true;
        }

        if (self::IAM_READ === $required && \in_array(self::IAM_MANAGE, $scopes, true)) {
            return true;
        }

        if (self::HUB_READ === $required && \in_array(self::HUB_WRITE, $scopes, true)) {
            return true;
        }

        if (str_starts_with($required, 'webhooks:') && \in_array(self::WEBHOOKS_ALL, $scopes, true)) {
            return true;
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $scopes
     *
     * @return list<string>
     */
    private static function normalize(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            if (!\is_string($scope)) {
                continue;
            }
            $trimmed = trim($scope);
            if ('' !== $trimmed) {
                $out[] = $trimmed;
            }
        }

        return array_values(array_unique($out));
    }
}
