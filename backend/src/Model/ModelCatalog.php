<?php

declare(strict_types=1);

namespace App\Model;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;

/**
 * Built-in catalog of AI models.
 *
 * Each model has a lookup key in the format "service:providerId" (lowercased).
 * When multiple models share the same key (e.g. chat + vision variants),
 * they are grouped and enabled/disabled together.
 *
 * To target a specific variant, append the tag: "service:providerId:tag"
 *
 * Usage:
 *   ModelCatalog::find('groq:openai/gpt-oss-20b')        → [model]
 *   ModelCatalog::find('openai:gpt-4o')                  → [chat, pic2text]
 *   ModelCatalog::find('openai:gpt-4o:chat')             → [chat only]
 */
class ModelCatalog
{
    /**
     * Image models tried when the bound TEXT2PIC or PIC2PIC model cannot run (#2407).
     * Shipped defaults are the first key. PIC2PIC still skips a row that lacks the pic2pic feature.
     *
     * @var list<string>
     */
    public const IMAGE_FALLBACK_KEYS = [
        'openai:gpt-image-2.5-flare:text2pic',
        'openai:gpt-image-2.5-sunburst:text2pic',
        'google:gemini-3.1-flash-image:text2pic',
        'google:gemini-3-pro-image:text2pic',
    ];

    /** Maps DEFAULTMODEL capabilities to the model tag they require. */
    public const CAPABILITY_TAGS = [
        'CHAT' => 'chat',
        'TOOLS' => 'chat',
        'SORT' => 'chat',
        // PLAN: multi-task router model (gpt-oss-120b on Groq). Tuned
        // independently of SORT; resolves to a chat-tagged model.
        'PLAN' => 'chat',
        // GUARD: prompt-injection check for senders without an account. A
        // hidden slot like PLAN; PromptInjectionGuard falls back to SORT.
        'GUARD' => 'chat',
        'SUMMARIZE' => 'chat',
        'ANALYZE' => 'chat',
        'TEXT2PIC' => 'text2pic',
        'PIC2PIC' => 'text2pic',
        'TEXT2VID' => 'text2vid',
        // IMG2VID (image-to-video) is a DEFAULTMODEL capability slot that shares
        // the `text2vid` BTAG, mirroring how PIC2PIC shares `text2pic`. The
        // image-to-video models (DoP, Kling) are `text2vid` rows flagged
        // `features: ['image2video']`; the IMG2VID slot lets users pick a default
        // specifically for animating an attached image.
        'IMG2VID' => 'text2vid',
        'TEXT2SOUND' => 'text2sound',
        'PIC2TEXT' => 'pic2text',
        'SOUND2TEXT' => 'sound2text',
        // Live speech-to-speech. Not a dictation or TTS model: the row is only
        // offered in the VOICE_LIVE picker, never in SOUND2TEXT / TEXT2SOUND.
        'VOICE_LIVE' => 'voice2voice',
        'VECTORIZE' => 'vectorize',
        'RERANK' => 'rerank',
    ];

    /**
     * BJSON key that stores the catalog fingerprint of the last successful seed
     * write. ModelSeeder uses it to detect manual UI edits and skip them on
     * future runs (see fingerprint() and ModelSeeder::seed()).
     */
    public const FINGERPRINT_KEY = '__catalog_fingerprint';

    /**
     * BJSON key that the releases up to 6.4 wrote on a catalog row they put
     * under another id than the catalog names: the id the catalog gives the
     * entry. ModelSeeder reads it to give such a row its key
     * ({@see \App\Seed\ModelSeeder}), and ModelRetirementSeeder to find the
     * row of an entry the catalog dropped. Nothing writes it any more: the
     * key names the row. Not part of the fingerprint.
     */
    public const ORIGIN_KEY = '__catalog_id';

    /**
     * Every model this catalog has ever retired, keyed by the id the catalog
     * gives the entry. On an install the row may sit under another id; the
     * retirement seeder finds it by its key.
     *
     * A provider shutdown used to mean writing a migration by hand, and three of
     * the five such migrations existed only to clean up rows that an earlier
     * release had dropped from the catalog without deactivating them — left
     * active, selectable and billable in every existing install (#1515). This
     * registry replaces that: adding an entry here is the whole retirement, and
     * ModelRetirementSeeder applies it on the next deploy, repeatedly and
     * safely.
     *
     * Entries are permanent. They are what lets the codebase answer "is this
     * stored BID dead, and what replaced it?" long after the row itself stopped
     * being interesting, and what lets ModelCatalogRetirementTest fail a release
     * that drops a model without recording one.
     *
     * An entry here is the entire retirement. A row kept in the catalog does not
     * repeat the fact: {@see rows()} derives its `active`/`selectable` from this
     * registry, and RetiredModelReferenceTest fails the build if any class still
     * falls back to the retired id.
     *
     * Fields:
     *   providerId — the upstream API model id the BID stood for. Required, and
     *                always known: it comes from the catalog entry being
     *                removed. Used as a guard so a BID an operator repurposed
     *                for a different model is never marked dead.
     *   retiredOn  — the date the retirement shipped (YYYY-MM-DD).
     *   successor  — catalog key ("service:providerId:tag") of the replacement,
     *                or null when the provider offers none. Null is a
     *                deliberate statement, not a missing value: it means an
     *                implicit binding must report unavailability rather than be
     *                repointed.
     *   reason     — why it went away, for the operator reading the log.
     *   key        — the catalog key of the entry, written when the entry
     *                leaves {@see MODELS}. An install may hold the row under
     *                another id, and the key is then the only way to it.
     *
     * @var array<int, array{providerId: string, retiredOn: string, successor: string|null, reason: string, key?: string}>
     */
    private const RETIREMENTS = [
        // --- 2026-04-29 (Version20260429120000) ---
        193 => [
            'providerId' => 'gpt-5.3',
            'retiredOn' => '2026-04-29',
            'successor' => 'openai:gpt-6.2-sol:chat',
            'reason' => 'Superseded by GPT-5.4, itself retired on 2026-11-27; migrate to GPT-6.2 Sol.',
        ],
        194 => [
            'providerId' => 'gpt-5.3',
            'retiredOn' => '2026-04-29',
            'successor' => 'openai:gpt-6.2-sol:pic2text',
            'reason' => 'Superseded by GPT-5.4, itself retired on 2026-11-27; migrate to GPT-6.2 Sol.',
        ],

        // --- 2026-05-08 (Version20260508120000) ---
        92 => [
            'providerId' => 'claude-3-haiku-20240307',
            'retiredOn' => '2026-05-08',
            // Haiku 4.5 was itself retired on 2026-11-27, so the binding goes
            // straight to Haiku 5.5 instead of through a retired row.
            'successor' => 'anthropic:claude-haiku-5-5:chat',
            'reason' => 'Superseded by Claude Haiku 4.5, then Claude Haiku 5.5.',
        ],

        // --- 2026-07-27 (Version20260727120000) ---
        112 => [
            'providerId' => 'claude-sonnet-4-5-20250929',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-sonnet-5:chat',
            'reason' => 'Superseded by Claude Sonnet 5.',
        ],
        109 => [
            'providerId' => 'claude-sonnet-4-5-20250929',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-sonnet-5:pic2text',
            'reason' => 'Superseded by Claude Sonnet 5.',
        ],
        161 => [
            'providerId' => 'claude-sonnet-4-6',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-sonnet-5:chat',
            'reason' => 'Superseded by Claude Sonnet 5.',
        ],
        163 => [
            'providerId' => 'claude-sonnet-4-6',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-sonnet-5:pic2text',
            'reason' => 'Superseded by Claude Sonnet 5.',
        ],
        160 => [
            'providerId' => 'claude-opus-4-6',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:chat',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        164 => [
            'providerId' => 'claude-opus-4-6',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:pic2text',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        165 => [
            'providerId' => 'claude-opus-4-7',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:chat',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        166 => [
            'providerId' => 'claude-opus-4-7',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:pic2text',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        // Left the catalog in earlier releases but stayed active in existing
        // installs until this migration — the failure mode this registry exists
        // to make impossible.
        69 => [
            'providerId' => 'claude-opus-4-1-20250805',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:chat',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        93 => [
            'providerId' => 'claude-opus-4-1-20250805',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:pic2text',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],
        121 => [
            'providerId' => 'claude-opus-4-5',
            'retiredOn' => '2026-07-27',
            'successor' => 'anthropic:claude-opus-4-8:chat',
            'reason' => 'Superseded by Claude Opus 4.8.',
        ],

        // --- 2026-07-27 (Version20260727180000) ---
        30 => [
            'providerId' => 'gpt-4.1',
            'retiredOn' => '2026-07-27',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-5.6 Terra, itself retired on 2026-11-27; migrate to GPT-6.1 Terra.',
        ],
        49 => [
            'providerId' => 'meta-llama/llama-4-maverick-17b-128e-instruct',
            'retiredOn' => '2026-07-27',
            'successor' => 'groq:openai/gpt-oss-120b:chat',
            'reason' => 'Removed from the Groq production catalog.',
        ],

        // --- 2026-07-28 (Version20260728120000) ---
        70 => [
            'providerId' => 'gpt-5',
            'retiredOn' => '2026-07-28',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-5.6 Terra, itself retired on 2026-11-27; migrate to GPT-6.1 Terra.',
        ],
        106 => [
            'providerId' => 'gpt-5.2-2025-12-11',
            'retiredOn' => '2026-07-28',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-5.6 Terra, itself retired on 2026-11-27; migrate to GPT-6.1 Terra.',
        ],
        150 => [
            'providerId' => 'gpt-5-mini',
            'retiredOn' => '2026-07-28',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-5.4 mini, itself retired on 2026-11-27; migrate to GPT-6.1 Terra.',
        ],
        125 => [
            'providerId' => 'deepseek-ai/DeepSeek-R1',
            'retiredOn' => '2026-07-28',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat',
            'reason' => 'Dropped from the HuggingFace inference catalog.',
        ],
        128 => [
            'providerId' => 'Qwen/Qwen2.5-Coder-32B-Instruct',
            'retiredOn' => '2026-07-28',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat',
            'reason' => 'Dropped from the HuggingFace inference catalog. Its first successor Kimi K2.7 Code was itself retired on 2026-12-10; migrate to Kimi K2.6.',
        ],
        126 => [
            'providerId' => 'stabilityai/stable-diffusion-xl-base-1.0',
            'retiredOn' => '2026-07-28',
            'successor' => 'thehive:sdxl:text2pic',
            'reason' => 'Dropped from the HuggingFace inference catalog.',
        ],
        129 => [
            'providerId' => 'intfloat/multilingual-e5-large',
            'retiredOn' => '2026-07-28',
            // An embedding model has no drop-in successor: a different model
            // means a different vector space, so re-embedding is a decision for
            // the operator, never an automatic substitution.
            'successor' => null,
            'reason' => 'Dropped from the HuggingFace inference catalog; a replacement embedding model requires re-indexing.',
        ],

        // --- 2026-08-19 (Version20260819080000) ---
        // The chat rows point at gpt-oss-120b rather than qwen3.6-27b even
        // though the retiring migration repointed live bindings at the latter:
        // qwen3.6-27b is Preview on Groq ("may be discontinued at short
        // notice"), and a successor is exactly the pointer that must outlive
        // the model it replaces.
        9 => [
            'providerId' => 'llama-3.3-70b-versatile',
            'retiredOn' => '2026-08-19',
            'successor' => 'groq:openai/gpt-oss-120b:chat',
            'reason' => 'Removed from the Groq production catalog.',
        ],
        17 => [
            'providerId' => 'meta-llama/llama-4-scout-17b-16e-instruct',
            'retiredOn' => '2026-08-19',
            // Stays on a Preview row: Groq has no other model that takes
            // images, so there is nothing more durable to point at. Qwen 3.6
            // 27B, the first successor, was itself retired (BID 325).
            'successor' => 'groq:qwen/qwen3.8-27b:pic2text',
            'reason' => 'Removed from the Groq production catalog.',
        ],
        53 => [
            'providerId' => 'qwen/qwen3-32b',
            'retiredOn' => '2026-08-19',
            'successor' => 'groq:openai/gpt-oss-120b:chat',
            'reason' => 'Superseded by Qwen 3.6 27B.',
        ],
        236 => [
            'providerId' => 'llama-3.1-8b-instant',
            'retiredOn' => '2026-08-19',
            'successor' => 'groq:openai/gpt-oss-20b:chat',
            'reason' => 'Removed from the Groq production catalog.',
        ],

        // --- 2026-08-17 (Google Imagen 4 hard shutdown) ---
        // Google deprecated all Imagen 4 IDs on 2026-06-15 and hard-shut them
        // down on 2026-08-17; direct GET now answers 404, so the availability
        // check confirms them Gone. Nano Banana is the vendor-named successor;
        // The stable Nano Banana 2 id is BID 371 (gemini-3.1-flash-image).
        // The preview id (BID 190) was itself shut down on 2026-06-25.
        115 => [
            'providerId' => 'imagen-4.0-generate-001',
            'retiredOn' => '2026-08-17',
            'successor' => 'google:gemini-3.1-flash-image:text2pic',
            'reason' => 'Shut down by Google on 2026-08-17; migrate to Nano Banana 2 (gemini-3.1-flash-image).',
        ],
        230 => [
            'providerId' => 'imagen-4.0-fast-generate-001',
            'retiredOn' => '2026-08-17',
            'successor' => 'google:gemini-3.1-flash-image:text2pic',
            'reason' => 'Shut down by Google on 2026-08-17; migrate to Nano Banana 2 (gemini-3.1-flash-image).',
        ],
        231 => [
            'providerId' => 'imagen-4.0-ultra-generate-001',
            'retiredOn' => '2026-08-17',
            'successor' => 'google:gemini-3.1-flash-image:text2pic',
            'reason' => 'Shut down by Google on 2026-08-17; migrate to Nano Banana 2 (gemini-3.1-flash-image).',
        ],
        190 => [
            'providerId' => 'gemini-3.1-flash-image-preview',
            'retiredOn' => '2026-06-25',
            'successor' => 'google:gemini-3.1-flash-image:text2pic',
            'reason' => 'Preview shut down by Google on 2026-06-25; the stable id is gemini-3.1-flash-image.',
        ],
        228 => [
            'providerId' => 'nano-banana-pro-preview',
            'retiredOn' => '2026-06-25',
            'successor' => 'google:gemini-3-pro-image:text2pic',
            'reason' => 'Preview id replaced by the stable Gemini 3 Pro Image model (gemini-3-pro-image).',
        ],

        // --- 2026-09-08 (TrustedTokens dropped the undated V4 Flash id) ---
        // Confirmed gone against https://trustedtokens.eu/api/billing/models
        // on 2026-09-08. The dated Flash-0731 snapshot (BID 336) was the
        // same-family successor at the time; TrustedTokens dropped that id
        // too on 2026-09-17, so this now points at GLM-5.3-Flash (same
        // price, same provider) rather than at another dead model.
        335 => [
            'providerId' => 'deepseek-ai/DeepSeek-V4-Flash',
            'retiredOn' => '2026-09-08',
            'successor' => 'trustedtokens:zai-org/GLM-5.3-Flash:chat',
            'reason' => 'TrustedTokens no longer serves deepseek-ai/DeepSeek-V4-Flash; the dated Flash-0731 successor was itself dropped on 2026-09-17. Migrate to GLM-5.3-Flash.',
        ],

        // --- 2026-09-17 (TrustedTokens dropped remaining DeepSeek V4 ids) ---
        // Hourly health check confirmed Gone (provider catalog 404/400) at
        // 2026-09-17 12:16 UTC for Flash-0731 and V4 Pro. No same-family
        // DeepSeek V4 replacement remains; GLM-5.3-Flash matched the Flash
        // list price of that day (0.15 / 0.30), GLM-5.3 is the remaining
        // TrustedTokens flagship.
        336 => [
            'providerId' => 'deepseek-ai/DeepSeek-V4-Flash-0731',
            'retiredOn' => '2026-09-17',
            'successor' => 'trustedtokens:zai-org/GLM-5.3-Flash:chat',
            'reason' => 'TrustedTokens no longer serves deepseek-ai/DeepSeek-V4-Flash-0731; migrate to GLM-5.3-Flash.',
        ],
        337 => [
            'providerId' => 'deepseek-ai/DeepSeek-V4-Pro-0813',
            'retiredOn' => '2026-09-17',
            'successor' => 'trustedtokens:zai-org/GLM-5.3:chat',
            'reason' => 'TrustedTokens no longer serves deepseek-ai/DeepSeek-V4-Pro-0813; migrate to GLM-5.3.',
        ],

        // --- 2026-10-02 (OpenAI deprecation notice, shutdown 2027-04-01) ---
        // Retired ahead of the shutdown: the model is still served, so the
        // availability check cannot see it until 2027-04-01, when it would
        // already fail for users. GPT-5.6 Luna is the same price tier
        // ($0.20 vs $0.20 in, $1.20 vs $1.25 out) on the same Responses API.
        234 => [
            'providerId' => 'gpt-5.4-nano',
            'retiredOn' => '2026-10-02',
            'successor' => 'openai:gpt-6-luna:chat',
            'reason' => 'Deprecated by OpenAI; access ends on 2027-04-01. Migrate to GPT-6 Luna.',
        ],

        // --- 2026-10-08 (OpenAI image model shutdowns, 2026-10-23 and 2026-12-01) ---
        // Retired ahead of the shutdown, like BID 234: OpenAI still serves both
        // ids, so the availability check would only see them once every binding
        // already fails. GPT Image 2.5 Flare is the same provider and key on the
        // same Responses API edit path, ranks above both on the public image-edit
        // boards and costs less per image (high 1024²: $0.05268 vs $0.133/$0.167).
        29 => [
            'providerId' => 'gpt-image-1',
            'retiredOn' => '2026-10-08',
            'successor' => 'openai:gpt-image-2.5-flare:text2pic',
            'reason' => 'Deprecated by OpenAI; access ends on 2026-10-23. Migrate to GPT Image 2.5 Flare.',
        ],
        151 => [
            'providerId' => 'gpt-image-1.5',
            'retiredOn' => '2026-10-08',
            'successor' => 'openai:gpt-image-2.5-flare:text2pic',
            'reason' => 'Deprecated by OpenAI; access ends on 2026-12-01. Migrate to GPT Image 2.5 Flare.',
        ],

        // --- 2026-11-03 (Gemini API deprecations page) ---
        // Retired on the notice, before the 2026-12-01 auto-redirect. The
        // availability check still sees both ids until Google stops serving
        // them. Flash-Lite, the image models and the TTS preview are not
        // this notice.
        61 => [
            'providerId' => 'gemini-2.5-pro',
            'retiredOn' => '2026-11-03',
            'successor' => 'google:gemini-3.8-flash:chat',
            'reason' => 'Deprecated by Google; requests route to gemini-3.8-flash on 2026-12-01.',
        ],
        65 => [
            'providerId' => 'gemini-2.5-pro',
            'retiredOn' => '2026-11-03',
            'successor' => 'google:gemini-3.8-flash:pic2text',
            'reason' => 'Deprecated by Google; requests route to gemini-3.8-flash on 2026-12-01.',
        ],
        170 => [
            'providerId' => 'gemini-2.5-flash',
            'retiredOn' => '2026-11-03',
            'successor' => 'google:gemini-3.5-flash-lite:chat',
            'reason' => 'Deprecated by Google; requests route to gemini-3.5-flash-lite on 2026-12-01.',
        ],
        171 => [
            'providerId' => 'gemini-2.5-flash',
            'retiredOn' => '2026-11-03',
            'successor' => 'google:gemini-3.5-flash-lite:pic2text',
            'reason' => 'Deprecated by Google; requests route to gemini-3.5-flash-lite on 2026-12-01.',
        ],

        // --- 2026-10-22 (Gemini API: Veo 3.1 preview shutdown) ---
        // Google stopped serving these three ids on 2026-10-22. A request that
        // still names one gets a 404. Gemini Omni Flash is the Gemini API
        // replacement and is already in this catalog.
        45 => [
            'providerId' => 'veo-3.1-generate-preview',
            'retiredOn' => '2026-10-22',
            'successor' => 'google:gemini-omni-1.2-flash:text2vid',
            'reason' => 'Shut down by Google on 2026-10-22. Migrate to Gemini Omni Flash.',
        ],
        195 => [
            'providerId' => 'veo-3.1-fast-generate-preview',
            'retiredOn' => '2026-10-22',
            'successor' => 'google:gemini-omni-1.2-flash:text2vid',
            'reason' => 'Shut down by Google on 2026-10-22. Migrate to Gemini Omni Flash.',
        ],
        196 => [
            'providerId' => 'veo-3.1-lite-generate-preview',
            'retiredOn' => '2026-10-22',
            'successor' => 'google:gemini-omni-1.2-flash:text2vid',
            'reason' => 'Shut down by Google on 2026-10-22. Migrate to Gemini Omni Flash.',
        ],

        // --- 2026-11-26 (TrustedTokens dropped GLM-5.2) ---
        // TrustedTokens no longer serves zai-org/GLM-5.2. GLM-5.3 (BID 331) is
        // the same family on the same provider and key, at the same price
        // (€1.50 / €4.50, cache €0.30), with reasoning and tools and the same
        // 230K context window.
        309 => [
            'providerId' => 'zai-org/GLM-5.2',
            'retiredOn' => '2026-11-26',
            'successor' => 'trustedtokens:zai-org/GLM-5.3:chat',
            'reason' => 'TrustedTokens no longer serves zai-org/GLM-5.2; migrate to GLM-5.3.',
        ],

        // --- 2026-11-27 (OpenAI deprecations page) ---
        // Retired ahead of each shutdown, like BID 234: OpenAI still serves
        // these ids, so the availability check would only notice once every
        // binding already fails.
        //
        // gpt-4o-mini shuts down on 2027-01-14; OpenAI names GPT-6 Luna as the
        // replacement (same provider and key, Responses API, tools and vision).
        73 => [
            'providerId' => 'gpt-4o-mini',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6-luna:chat',
            'reason' => 'Deprecated by OpenAI; access ends on 2027-01-14. Migrate to GPT-6 Luna.',
        ],
        // whisper-1 shuts down on 2027-02-26; GPT Transcribe is OpenAI's file
        // transcription replacement on the same /v1/audio/transcriptions path.
        82 => [
            'providerId' => 'whisper-1',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-transcribe:sound2text',
            'reason' => 'Deprecated by OpenAI; access ends on 2027-02-26. Migrate to GPT Transcribe.',
        ],
        // tts-1 and tts-1-hd shut down on 2027-01-06. OpenAI's suggested
        // replacement (gpt-realtime-2.1-mini) only speaks over the Realtime API,
        // not /v1/audio/speech, so OpenAI has no drop-in text-to-speech model
        // left. Bindings follow the shipped TEXT2SOUND default instead.
        41 => [
            'providerId' => 'tts-1',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash-tts:text2sound',
            'reason' => 'Deprecated by OpenAI; access ends on 2027-01-06. OpenAI has no /v1/audio/speech successor; migrate to Gemini TTS.',
        ],
        83 => [
            'providerId' => 'tts-1-hd',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash-tts:text2sound',
            'reason' => 'Deprecated by OpenAI; access ends on 2027-01-06. OpenAI has no /v1/audio/speech successor; migrate to Gemini TTS.',
        ],

        // --- 2026-11-27 (OpenAI chat models below GPT-6) ---
        // The GPT-6 family covers every tier these served, at a lower price,
        // on the same provider, key and Responses API: Sol for the flagship
        // tier, Astra for the pro tier, Terra for the mid tier and the mini,
        // Luna for the small tier. OpenAI still serves them, so the
        // availability check would not move a binding on its own.
        180 => [
            'providerId' => 'gpt-5.4',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:chat',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        181 => [
            'providerId' => 'gpt-5.4',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:pic2text',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        204 => [
            'providerId' => 'gpt-5.5',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:chat',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        205 => [
            'providerId' => 'gpt-5.5',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:pic2text',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        206 => [
            'providerId' => 'gpt-5.5-pro',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-astra:chat',
            'reason' => 'Superseded by GPT-6.2 Astra.',
        ],
        207 => [
            'providerId' => 'gpt-5.5-pro',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-astra:pic2text',
            'reason' => 'Superseded by GPT-6.2 Astra.',
        ],
        232 => [
            'providerId' => 'gpt-5.4-mini',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-6.1 Terra.',
        ],
        233 => [
            'providerId' => 'gpt-5.4-mini',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.1-terra:pic2text',
            'reason' => 'Superseded by GPT-6.1 Terra.',
        ],
        251 => [
            'providerId' => 'gpt-5.6-sol',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:chat',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        252 => [
            'providerId' => 'gpt-5.6-sol',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.2-sol:pic2text',
            'reason' => 'Superseded by GPT-6.2 Sol.',
        ],
        253 => [
            'providerId' => 'gpt-5.6-terra',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.1-terra:chat',
            'reason' => 'Superseded by GPT-6.1 Terra.',
        ],
        254 => [
            'providerId' => 'gpt-5.6-terra',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6.1-terra:pic2text',
            'reason' => 'Superseded by GPT-6.1 Terra.',
        ],
        255 => [
            'providerId' => 'gpt-5.6-luna',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6-luna:chat',
            'reason' => 'Superseded by GPT-6 Luna.',
        ],
        256 => [
            'providerId' => 'gpt-5.6-luna',
            'retiredOn' => '2026-11-27',
            'successor' => 'openai:gpt-6-luna:pic2text',
            'reason' => 'Superseded by GPT-6 Luna.',
        ],

        // --- 2026-11-27 (Google catalog refresh) ---
        // Every chat row follows the replacement Google names on its models
        // and deprecations pages. 3.5 Flash and 3.7 Flash are off the models
        // page and already auto-route to 3.6 and 3.8 Flash. 3.1 Flash-Lite is
        // deprecated in favour of 3.5 Flash-Lite, and Google points new
        // projects from 2.5 Flash-Lite (closed to new keys) to it as well, so
        // the cheap tier stays cheap. 3 Flash Preview goes to the 3.6 Flash
        // Google names. 3.1 Pro Preview has no named successor; Gemini 4
        // Carbon is the reasoning model of the current generation.
        226 => [
            'providerId' => 'gemini-2.5-flash-lite',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.5-flash-lite:chat',
            'reason' => 'Closed to new Google API keys; Google points new projects to gemini-3.5-flash-lite.',
        ],
        227 => [
            'providerId' => 'gemini-2.5-flash-lite',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.5-flash-lite:pic2text',
            'reason' => 'Closed to new Google API keys; Google points new projects to gemini-3.5-flash-lite.',
        ],
        224 => [
            'providerId' => 'gemini-3-flash-preview',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.6-flash:chat',
            'reason' => 'Legacy preview; Google names gemini-3.6-flash as its replacement.',
        ],
        225 => [
            'providerId' => 'gemini-3-flash-preview',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.6-flash:pic2text',
            'reason' => 'Legacy preview; Google names gemini-3.6-flash as its replacement.',
        ],
        185 => [
            'providerId' => 'gemini-3.1-pro-preview',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-4-carbon:chat',
            'reason' => 'Superseded by the Gemini 4 generation; Google names no successor. Migrate to Gemini 4 Carbon, its reasoning model.',
        ],
        186 => [
            'providerId' => 'gemini-3.1-pro-preview',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-4-carbon:pic2text',
            'reason' => 'Superseded by the Gemini 4 generation; Google names no successor. Migrate to Gemini 4 Carbon, its reasoning model.',
        ],
        191 => [
            'providerId' => 'gemini-3.1-flash-lite',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.5-flash-lite:chat',
            'reason' => 'Deprecated by Google (earliest shutdown 2027-05-07); Google names gemini-3.5-flash-lite as its replacement.',
        ],
        192 => [
            'providerId' => 'gemini-3.1-flash-lite',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.5-flash-lite:pic2text',
            'reason' => 'Deprecated by Google (earliest shutdown 2027-05-07); Google names gemini-3.5-flash-lite as its replacement.',
        ],
        237 => [
            'providerId' => 'gemini-3.5-flash',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.6-flash:chat',
            'reason' => 'No longer listed by Google; requests already route to gemini-3.6-flash.',
        ],
        223 => [
            'providerId' => 'gemini-3.5-flash',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.6-flash:pic2text',
            'reason' => 'No longer listed by Google; requests already route to gemini-3.6-flash.',
        ],
        352 => [
            'providerId' => 'gemini-3.7-flash',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash:chat',
            'reason' => 'No longer listed by Google; requests already route to gemini-3.8-flash.',
        ],
        353 => [
            'providerId' => 'gemini-3.7-flash',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash:pic2text',
            'reason' => 'No longer listed by Google; requests already route to gemini-3.8-flash.',
        ],

        // Nano Banana (gemini-2.5-flash-image) is scheduled for shutdown on
        // 2027-03-15; Google names Nano Banana 2 Lite as its replacement.
        118 => [
            'providerId' => 'gemini-2.5-flash-image',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.1-flash-lite-image:text2pic',
            'reason' => 'Google shuts it down from 2027-03-15; migrate to Nano Banana 2 Lite (gemini-3.1-flash-lite-image).',
        ],

        // Both TTS previews shut down on 2026-12-18; the 3.8 Flash TTS models
        // replace them on the same generateContent speech path.
        37 => [
            'providerId' => 'gemini-2.5-flash-preview-tts',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash-tts:text2sound',
            'reason' => 'Google shuts it down on 2026-12-18; migrate to Gemini 3.8 Flash TTS.',
        ],
        229 => [
            'providerId' => 'gemini-3.1-flash-tts-preview',
            'retiredOn' => '2026-11-27',
            'successor' => 'google:gemini-3.8-flash-tts:text2sound',
            'reason' => 'Google shuts it down on 2026-12-18; migrate to Gemini 3.8 Flash TTS.',
        ],

        // --- 2026-11-27 (Claude Haiku 5.5 replaces Claude Haiku 4.5) ---
        // Anthropic still serves Haiku 4.5 (retirement not before 2026-10-15),
        // so this is our retirement, not a shutdown. Haiku 5.5 (BIDs 448/449)
        // is the same tier on the same key at a tenth of the price: $0.10 /
        // $0.50 up to 100K prompt tokens (vs $1 / $5), 1M context, 128K
        // output, vision, tools and adaptive thinking. Stored bindings move to
        // it so nobody keeps paying ten times as much for the older model.
        162 => [
            'providerId' => 'claude-haiku-4-5-20251001',
            'retiredOn' => '2026-11-27',
            'successor' => 'anthropic:claude-haiku-5-5:chat',
            'reason' => 'Superseded by Claude Haiku 5.5.',
        ],
        235 => [
            'providerId' => 'claude-haiku-4-5-20251001',
            'retiredOn' => '2026-11-27',
            'successor' => 'anthropic:claude-haiku-5-5:pic2text',
            'reason' => 'Superseded by Claude Haiku 5.5.',
        ],

        // --- 2026-12-03 (Gemini 4 Argon routes to Gemini 4 Carbon) ---
        // Google deprecated gemini-4-argon (mail and deprecations page,
        // 2026-12-02): from 2026-12-15 it leaves AI Studio and every API
        // request to it is served and billed as gemini-4-carbon. Both share
        // the request schema, 1M context, 65,536 output tokens, thinking
        // levels low/medium/high, tools and the $4 / $20 price, so stored
        // bindings move to Carbon now instead of silently answering with a
        // different model under the Argon name. Carbon may spend more
        // thinking tokens per turn; Gemini 4 Neon stays the faster choice.
        400 => [
            'providerId' => 'gemini-4-argon',
            'retiredOn' => '2026-12-03',
            'successor' => 'google:gemini-4-carbon:chat',
            'reason' => 'Deprecated by Google; from 2026-12-15 requests route to gemini-4-carbon. Migrate to Gemini 4 Carbon.',
        ],
        401 => [
            'providerId' => 'gemini-4-argon',
            'retiredOn' => '2026-12-03',
            'successor' => 'google:gemini-4-carbon:pic2text',
            'reason' => 'Deprecated by Google; from 2026-12-15 requests route to gemini-4-carbon. Migrate to Gemini 4 Carbon.',
        ],

        // --- 2026-12-10 (LLMTR shut down Trendyol Asure 12B on 2026-11-30) ---
        // LLMTR's model page states the retirement date, that requests answer
        // 410 model_retired and are not routed to another model, and that
        // there is no direct successor; it points to the active catalog:
        // https://llmtr.com/docs/en/gateway/llmtr-trendyol/
        // The id is gone from GET https://llmtr.com/v1/models, and
        // GET /v1/models/llmtr/trendyol-asure-12b answers 404. All read on
        // 2026-12-10. The 410 is LLMTR's statement; it was not measured.
        // Gemma 4 (BID 441) is the closest catalog row on the same key: hosted
        // in Turkey, reads images, and at $2 / $5 the lowest LLMTR chat price
        // in the catalog (Asure was $0.10 / $0.50). Muse Glimmer 30B costs the
        // same, but its reasoning stays on. Without a successor a stored
        // binding falls to the capability default, which can cost more still
        // or run outside Turkey.
        444 => [
            'providerId' => 'llmtr/trendyol-asure-12b',
            'retiredOn' => '2026-11-30',
            'successor' => 'llmtr:llmtr/gemma-4:chat',
            'reason' => 'Shut down by LLMTR on 2026-11-30 (https://llmtr.com/docs/en/gateway/llmtr-trendyol/, read 2026-12-10; the id left GET /v1/models). LLMTR names no direct successor; migrate to Gemma 4, the closest LLMTR model hosted in Turkey.',
        ],

        // --- 2026-12-10 (Kimi K2.5 and K2.7 Code left the DeepInfra route) ---
        // Both models are pinned to DeepInfra on the HuggingFace router, which
        // rejects every request to them; each `reason` names the provider
        // sources and the day they were read. Kimi K2.6 (BIDs 202/203) takes
        // over both: same router, key and pin, vision, reasoning, tools and
        // the 262K context. It is not an equal swap: K2.6 costs $0.75 / $3.50
        // against $0.45 / $2.25 for K2.5 ($0.74 / $3.50 for K2.7 Code), and
        // its output limit is 16,384 tokens against 32,768 for K2.7 Code. It
        // is still the cheapest live Kimi row. Kimi K3 costs $2.85 / $14.25,
        // so stored bindings do not move there on their own.
        200 => [
            'providerId' => 'moonshotai/Kimi-K2.5:deepinfra',
            'retiredOn' => '2026-12-10',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat',
            'reason' => 'A request to the DeepInfra pin with a valid key answers HTTP 400 model_not_supported, and the HuggingFace router no longer lists DeepInfra as a partner for the model (https://router.huggingface.co/v1/models, read 2026-12-10). DeepInfra marks Kimi-K2.5 deprecated since 2026-09-07 and names Kimi-K2.6 as the replacement (https://api.deepinfra.com/models/moonshotai/Kimi-K2.5, read 2026-12-10). Migrate to Kimi K2.6, which costs $0.75 / $3.50 per 1M tokens against $0.45 / $2.25.',
        ],
        201 => [
            'providerId' => 'moonshotai/Kimi-K2.5:deepinfra',
            'retiredOn' => '2026-12-10',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:pic2text',
            'reason' => 'A request to the DeepInfra pin with a valid key answers HTTP 400 model_not_supported, and the HuggingFace router no longer lists DeepInfra as a partner for the model (https://router.huggingface.co/v1/models, read 2026-12-10). DeepInfra marks Kimi-K2.5 deprecated since 2026-09-07 and names Kimi-K2.6 as the replacement (https://api.deepinfra.com/models/moonshotai/Kimi-K2.5, read 2026-12-10). Migrate to Kimi K2.6, which costs $0.75 / $3.50 per 1M tokens against $0.45 / $2.25.',
        ],
        242 => [
            'providerId' => 'moonshotai/Kimi-K2.7-Code:deepinfra',
            'retiredOn' => '2026-12-10',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat',
            'reason' => 'A request to the DeepInfra pin with a valid key answers HTTP 400 model_not_supported, and the HuggingFace router no longer lists DeepInfra as a partner for the model (https://router.huggingface.co/v1/models, read 2026-12-10). DeepInfra marks Kimi-K2.7-Code deprecated since 2026-09-29 and names Kimi-K3 as the replacement (https://api.deepinfra.com/models/moonshotai/Kimi-K2.7-Code, read 2026-12-10). Migrate to Kimi K2.6, priced like K2.7 Code with half its output limit (16,384 tokens); Kimi K3 costs about four times as much.',
        ],
        243 => [
            'providerId' => 'moonshotai/Kimi-K2.7-Code:deepinfra',
            'retiredOn' => '2026-12-10',
            'successor' => 'huggingface:moonshotai/kimi-k2.6-deepinfra:pic2text',
            'reason' => 'A request to the DeepInfra pin with a valid key answers HTTP 400 model_not_supported, and the HuggingFace router no longer lists DeepInfra as a partner for the model (https://router.huggingface.co/v1/models, read 2026-12-10). DeepInfra marks Kimi-K2.7-Code deprecated since 2026-09-29 and names Kimi-K3 as the replacement (https://api.deepinfra.com/models/moonshotai/Kimi-K2.7-Code, read 2026-12-10). Migrate to Kimi K2.6, priced like K2.7 Code; Kimi K3 costs about four times as much.',
        ],

        // --- 2026-12-24 (provider deprecation notices, #4030) ---
        // Each provider lists these models as deprecated and still serves
        // them, so no detector moves a binding. Every `reason` names the
        // provider's dates, its page and the day the page was read.
        //
        // Groq: the date is Groq's shutdown date for the free and developer
        // tier. Qwen 3.8 27B (BIDs 483/484) is the replacement Groq names:
        // same 131K context, output limit, image input and tool use, at
        // $0.80 / $4.00 per 1M tokens against $0.60 / $3.00.
        324 => [
            'providerId' => 'qwen/qwen3.6-27b',
            'retiredOn' => '2026-09-14',
            'successor' => 'groq:qwen/qwen3.8-27b:chat',
            'reason' => 'Deprecated by Groq in favor of qwen/qwen3.8-27b; shutdown date 2026-09-14 for the free and developer tier (https://console.groq.com/docs/deprecations, read 2026-12-24). Migrate to Qwen 3.8 27B, which costs $0.80 / $4.00 per 1M tokens against $0.60 / $3.00.',
        ],
        325 => [
            'providerId' => 'qwen/qwen3.6-27b',
            'retiredOn' => '2026-09-14',
            'successor' => 'groq:qwen/qwen3.8-27b:pic2text',
            'reason' => 'Deprecated by Groq in favor of qwen/qwen3.8-27b; shutdown date 2026-09-14 for the free and developer tier (https://console.groq.com/docs/deprecations, read 2026-12-24). Migrate to Qwen 3.8 27B, which costs $0.80 / $4.00 per 1M tokens against $0.60 / $3.00.',
        ],
        // Mistral: "Deprecated & retired models" lists all four models with
        // deprecation 2026-10-31 and retirement 2027-04-30. After the
        // retirement a request fails or is answered by the alternative and
        // billed at its price (https://docs.mistral.ai/inference/model-lifecycle).
        // Mistral Large 4 (BIDs 387/388) is the alternative Mistral names for
        // Medium 3.5 and Large 3. It is not an equal swap: Large 4 always
        // reasons, and at $0.70 / $2.10 per 1M tokens it costs less than
        // Medium 3.5 ($1.50 / $7.50) and more than Large 3 ($0.50 / $1.50).
        // The Voxtral rows follow to the Voxtral 3 models (BIDs 485/486).
        244 => [
            'providerId' => 'mistral-medium-latest',
            'retiredOn' => '2026-12-24',
            'successor' => 'mistral:mistral-large-4:chat',
            'reason' => 'Deprecated by Mistral on 2026-10-31; retirement on 2027-04-30 (https://docs.mistral.ai/models, read 2026-12-24). Migrate to Mistral Large 4, the alternative Mistral names.',
        ],
        248 => [
            'providerId' => 'mistral-medium-latest',
            'retiredOn' => '2026-12-24',
            'successor' => 'mistral:mistral-large-4:pic2text',
            'reason' => 'Deprecated by Mistral on 2026-10-31; retirement on 2027-04-30 (https://docs.mistral.ai/models, read 2026-12-24). Migrate to Mistral Large 4, the alternative Mistral names.',
        ],
        245 => [
            'providerId' => 'mistral-large-2512',
            'retiredOn' => '2026-12-24',
            'successor' => 'mistral:mistral-large-4:chat',
            'reason' => 'Deprecated by Mistral on 2026-10-31; retirement on 2027-04-30 (https://docs.mistral.ai/models, read 2026-12-24). Migrate to Mistral Large 4, the alternative Mistral names; it costs $0.70 / $2.10 per 1M tokens against $0.50 / $1.50.',
        ],
        246 => [
            'providerId' => 'voxtral-mini-latest',
            'retiredOn' => '2026-12-24',
            'successor' => 'mistral:voxtral-mini-transcribe-3-0:sound2text',
            'reason' => 'Voxtral Mini Transcribe 2 is deprecated by Mistral since 2026-10-31; retirement on 2027-04-30 (https://docs.mistral.ai/models, read 2026-12-24). Migrate to Voxtral Mini Transcribe 3, which costs $0.0035 per minute against $0.003.',
        ],
        247 => [
            'providerId' => 'voxtral-mini-tts-2603',
            'retiredOn' => '2026-12-24',
            'successor' => 'mistral:voxtral-mini-tts-3-0:text2sound',
            'reason' => 'Deprecated by Mistral on 2026-10-31; retirement on 2027-04-30 (https://docs.mistral.ai/models, read 2026-12-24). Migrate to Voxtral Mini TTS 3, which costs $13 per 1M characters against $16.',
        ],
        // OpenAI: GPT-Live 1.1 (BID 459) runs on the same Live sessions
        // endpoint at the same per-minute price.
        389 => [
            'providerId' => 'gpt-live-1',
            'retiredOn' => '2026-12-24',
            'successor' => 'openai:gpt-live-1.1:voice2voice',
            'reason' => 'Deprecated by OpenAI on 2026-12-01; access ends on 2027-06-01 (https://developers.openai.com/api/docs/deprecations, read 2026-12-24). Migrate to GPT-Live 1.1.',
        ],
        // Perplexity: the date is the day support for Sonar Chat Completions
        // ended. Requests are still answered, reformulated as Agent API
        // requests, and the pricing page names no price for them any more, so
        // the rows cannot be billed from a published rate. No successor: the
        // catalog has no other Perplexity chat row, so a stored binding falls
        // to the capability default. The provider stays; its key also serves
        // the web search.
        342 => [
            'providerId' => 'sonar',
            'retiredOn' => '2026-09-27',
            'successor' => null,
            'reason' => 'Perplexity ended support for Sonar Chat Completions on 2026-09-27 (https://docs.perplexity.ai/docs/agent-api/migrate-from-sonar/overview, read 2026-12-24) and publishes no price for it any more. The catalog has no Agent API row to move to.',
        ],
        343 => [
            'providerId' => 'sonar-pro',
            'retiredOn' => '2026-09-27',
            'successor' => null,
            'reason' => 'Perplexity ended support for Sonar Chat Completions on 2026-09-27 (https://docs.perplexity.ai/docs/agent-api/migrate-from-sonar/overview, read 2026-12-24) and publishes no price for it any more. The catalog has no Agent API row to move to.',
        ],

        // --- 2026-12-28 (TrustedTokens dropped Qwen3.6 35B) ---
        // The id is gone from TrustedTokens' model list and a request to it is
        // answered like one to a made-up id. GLM-5.3-Flash (BIDs 332/333) is
        // the live row with the same abilities (image input, reasoning, tools)
        // on the same key. The Qwen models TrustedTokens lists have no row:
        // Qwen4-35B-A3B-FP8 is marked experimental there, Qwen3.8-27B is
        // stable and costs more than the retired model.
        310 => [
            'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
            'retiredOn' => '2026-12-28',
            'successor' => 'trustedtokens:zai-org/GLM-5.3-Flash:chat',
            'reason' => 'TrustedTokens no longer serves Qwen/Qwen3.6-35B-A3B-FP8 (GET /v1/models and a chat request, 2026-12-28). Migrate to GLM-5.3-Flash.',
        ],
        311 => [
            'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
            'retiredOn' => '2026-12-28',
            'successor' => 'trustedtokens:zai-org/GLM-5.3-Flash:pic2text',
            'reason' => 'TrustedTokens no longer serves Qwen/Qwen3.6-35B-A3B-FP8 (GET /v1/models and a chat request, 2026-12-28). Migrate to GLM-5.3-Flash.',
        ],
    ];

    /**
     * Memoised {@see rows()} results — MODELS with RETIREMENTS and the price
     * steps in force applied, keyed by {@see ScheduledPriceSteps::signature()}.
     *
     * @var array<string, array[]>
     */
    private static array $rows = [];

    /**
     * Number of decimals used to normalise float fields before fingerprinting.
     * Catalog prices are authored with at most 4 decimals (e.g. 0.092); 6 leaves
     * comfortable headroom and shields the hash from float-string round-trips
     * via Doctrine DBAL.
     */
    /**
     * Decimal places kept in the catalog fingerprint. Shared with
     * {@see CatalogPriceOwnership} so a synced price and a seeded price
     * compare the same rounded value.
     */
    public const FINGERPRINT_FLOAT_PRECISION = 6;

    /**
     * Long-context pricing tiers, keyed by providerId.
     *
     * Several providers charge a higher per-token rate for the ENTIRE request
     * once the prompt crosses a token threshold: Gemini 3.1 Pro above 200k,
     * GPT-5.x / GPT-6 above 272k. Prices are per 1M tokens — the
     * same unit as the catalog base `priceIn`/`priceOut`. Kept here keyed by
     * providerId (not duplicated into each model's chat + vision rows) because
     * the tier is a property of the underlying model, not of the individual
     * BTAG row. CostCalculationService applies it when the prompt exceeds the
     * threshold, billing the whole request (input + output) at the above rate,
     * mirroring how the providers meter it (#1319).
     *
     * `cache_price_in_above` is the cached-input rate above the threshold, which
     * every provider raises alongside input and output (OpenAI: "2x input and
     * cache rates"; Gemini and xAI list an explicit long-context cache row).
     * Every tiered model carries one: a model without a cached-input discount
     * states its plain input rate rather than omitting the key, because omitting
     * it hands billing back to the 50% fallback discount.
     *
     * @var array<string, array{threshold_tokens: int, price_in_above: float, price_out_above: float, cache_price_in_above?: float}>
     */
    private const CONTEXT_PRICING = [
        // Official OpenAI pricing 2026-09-04: base $10/$50, >272k is 2x input
        // and 1.5x output for the full request (https://developers.openai.com/api/docs/models/gpt-6-astra).
        'gpt-6-astra' => ['threshold_tokens' => 272000, 'price_in_above' => 20.0, 'price_out_above' => 75.0, 'cache_price_in_above' => 2.00],
        // Official OpenAI pricing 2026-09-24: base $2/$10, >272k is 2x input
        // and 1.5x output (https://developers.openai.com/api/docs/models/gpt-6-sol).
        'gpt-6-sol' => ['threshold_tokens' => 272000, 'price_in_above' => 4.0, 'price_out_above' => 15.0, 'cache_price_in_above' => 0.40],
        // Official OpenAI pricing 2026-09-30: base $2/$10, cache $0.10; >272k is
        // 2x input and cache, 1.5x output (https://developers.openai.com/api/docs/models/gpt-6.1-sol).
        'gpt-6.1-sol' => ['threshold_tokens' => 272000, 'price_in_above' => 4.0, 'price_out_above' => 15.0, 'cache_price_in_above' => 0.20],
        // Official OpenAI pricing 2026-11-27: base $1/$5, cache $0.05; >272k is
        // 2x input and cache, 1.5x output (https://developers.openai.com/api/docs/models/gpt-6.1-terra).
        'gpt-6.1-terra' => ['threshold_tokens' => 272000, 'price_in_above' => 2.0, 'price_out_above' => 7.5, 'cache_price_in_above' => 0.10],
        // Official OpenAI pricing 2026-12-14: base $8/$40, cache $0.40; >272k is
        // 2x input and cache, 1.5x output (https://developers.openai.com/api/docs/models/gpt-6.3-astra).
        'gpt-6.3-astra' => ['threshold_tokens' => 272000, 'price_in_above' => 16.0, 'price_out_above' => 60.0, 'cache_price_in_above' => 0.80],
        // Official OpenAI pricing 2026-11-18: base $8/$40, cache $0.40; >272k is
        // 2x input and cache, 1.5x output (https://developers.openai.com/api/docs/models/gpt-6.2-astra).
        'gpt-6.2-astra' => ['threshold_tokens' => 272000, 'price_in_above' => 16.0, 'price_out_above' => 60.0, 'cache_price_in_above' => 0.80],
        // Official OpenAI pricing 2026-11-18: base $2/$10, cache $0.10; >272k is
        // 2x input and cache, 1.5x output (https://developers.openai.com/api/docs/models/gpt-6.2-sol).
        'gpt-6.2-sol' => ['threshold_tokens' => 272000, 'price_in_above' => 4.0, 'price_out_above' => 15.0, 'cache_price_in_above' => 0.20],
        // Official OpenAI pricing 2026-09-24: base $0.10/$0.50, >272k is 2x input
        // and 1.5x output (https://developers.openai.com/api/docs/models/gpt-6-luna).
        'gpt-6-luna' => ['threshold_tokens' => 272000, 'price_in_above' => 0.20, 'price_out_above' => 0.75, 'cache_price_in_above' => 0.02],
        'grok-4.5' => ['threshold_tokens' => 200000, 'price_in_above' => 4.0, 'price_out_above' => 12.0, 'cache_price_in_above' => 0.60],
        'grok-4.6' => ['threshold_tokens' => 200000, 'price_in_above' => 4.0, 'price_out_above' => 12.0, 'cache_price_in_above' => 1.00],
        // Official xAI Text API pricing 2026-09-24: >=200k is 2x input/output
        // and cached input ($4/$12, cache $1.00) — https://docs.x.ai/docs/models.
        'grok-4.7' => ['threshold_tokens' => 200000, 'price_in_above' => 4.0, 'price_out_above' => 12.0, 'cache_price_in_above' => 1.00],
        // Official Anthropic pricing 2026-11-27: base $0.10/$0.50, cache $0.01;
        // a prompt over 100,000 tokens pays $0.50/$2.50, cache $0.05
        // (https://platform.claude.com/docs/en/about-claude/pricing#long-context-pricing).
        'claude-haiku-5-5' => ['threshold_tokens' => 100000, 'price_in_above' => 0.50, 'price_out_above' => 2.50, 'cache_price_in_above' => 0.05],
    ];

    /**
     * Long-context pricing tier for a providerId, or null when the model has no
     * context-size tier. Prices are per 1M tokens. See CONTEXT_PRICING (#1319).
     *
     * @return array{threshold_tokens: int, price_in_above: float, price_out_above: float, cache_price_in_above?: float}|null
     */
    public static function contextPricing(string $providerId): ?array
    {
        return self::CONTEXT_PRICING[$providerId] ?? null;
    }

    /**
     * Prices where LiteLLM is wrong and the catalog deliberately keeps the
     * official rate — keyed by {@see litellmDeviationKey()}.
     *
     * `app:sync-model-prices` diffs every matched row against LiteLLM and the
     * daily CI check fails on any difference. That is right when a provider
     * moved its price, and permanently wrong when LiteLLM itself is off: the
     * check would stay red forever, and a red monitor that is "always that one
     * row" stops being read (#1772). An entry here records the verified error
     * instead, and the sync files the row as a known deviation rather than
     * drift.
     *
     * The entry pins the LiteLLM VALUE we disagree with — not the row. It
     * therefore silences exactly the pair (or single cache/tier dimension) a
     * human verified and nothing else: when LiteLLM moves to the catalog rate
     * the sync reports the entry as obsolete (delete it), when LiteLLM moves
     * to a third value the row drifts again like any other. No date-based
     * expiry — that would only re-create the noise the entry removes; LiteLLM's
     * own movement is the expiry.
     *
     * Prices are in the unit the sync compares in: USD per 1M tokens for
     * per_token rows, USD per billable unit (second / image / character) for
     * media rows. In/out pins cover both sides when present; optional cache and
     * long-context keys (`litellm_cache_read`, …) silence one dimension each.
     * A row with resolution tiers is not covered (tiers are compared
     * individually and cannot be pinned here).
     *
     * Adding an entry is the LAST step of a verification, never a shortcut past
     * one: the official page must show the catalog value, the source must be a
     * URL the next person can open, and the reason must say what LiteLLM got
     * wrong. Also file the correction upstream (BerriAI/litellm) so the entry
     * can retire — every entry here is a fork of the source of truth we chose.
     *
     * Fields:
     *   litellm_in / litellm_out — LiteLLM's current (wrong) in/out values (optional
     *                             when only a cache/tier dimension is pinned).
     *   litellm_cache_read / litellm_cache_write / litellm_cache_write_1h /
     *   litellm_in_above / litellm_out_above / litellm_cache_read_above
     *                             — optional pins for a single cache or long-context
     *                             dimension; silence exactly that LiteLLM value.
     *   source                    — official page or API the catalog value was read from.
     *   verifiedOn                — date of that verification (YYYY-MM-DD).
     *   reason                    — what LiteLLM got wrong, plus the upstream fix if filed.
     *
     * @var array<string, array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }>
     */
    private const LITELLM_DEVIATIONS = [
        // #2957: LiteLLM copies Scaleway's euro list for DeepSeek V4 Flash 0731
        // (in 0.40 / cached 0.08 / out 0.80) into its USD fields. The official
        // page bills euros; the catalog holds the USD conversion at the ECB
        // rate of 2026-11-06 (1 EUR = 1.1165 USD), read 2026-11-15.
        'scaleway:deepseek-v4-flash-0731' => [
            'litellm_in' => 0.40,
            'litellm_out' => 0.80,
            'litellm_cache_read' => 0.08,
            'source' => 'https://www.scaleway.com/en/pricing/model-as-a-service/',
            'verifiedOn' => '2026-11-15',
            'reason' => "LiteLLM stores Scaleway's euro list (€0.40 in / €0.80 out, cached €0.08 per 1M) as US dollars. The catalog keeps the USD conversion at the ECB rate of 2026-11-06 (1 EUR = 1.1165). Upstream correction to BerriAI/litellm not filed yet.",
        ],
        // #3332: Groq lists gpt-oss-120b cached input at $0.17 per 1M (5.9M
        // tokens per $1), read 2026-12-09. LiteLLM stores 0.165, half the
        // input rate. In and out agree with Groq (0.33 / 0.71).
        'groq:openai/gpt-oss-120b' => [
            'litellm_cache_read' => 0.165,
            'source' => 'https://console.groq.com/docs/model/openai/gpt-oss-120b',
            'verifiedOn' => '2026-12-09',
            'reason' => 'Groq prints cached input at $0.17 per 1M (5.9M tokens per $1). LiteLLM stores 0.165, half the $0.33 input rate. The page shows two decimals, so 0.165 may be the unrounded rate; the catalog bills the published figure. Upstream correction to BerriAI/litellm not filed yet.',
        ],
    ];

    /**
     * Registry key of a LiteLLM deviation: canonical provider + upstream model
     * id, so the same providerId at two services (an open-weights model hosted
     * by Groq and Ollama) can never share an entry.
     */
    public static function litellmDeviationKey(string $service, string $providerId): string
    {
        return self::normalizeProvider($service).':'.$providerId;
    }

    /**
     * Every recorded LiteLLM deviation, keyed by {@see litellmDeviationKey()}.
     *
     * @return array<string, array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }>
     */
    public static function litellmDeviations(): array
    {
        return self::LITELLM_DEVIATIONS;
    }

    /**
     * Provider (service) name aliases → the canonical lowercase key. Only names
     * that appear in more than one spelling need an entry; everything else is
     * normalized by lowercasing + trimming.
     */
    private const PROVIDER_ALIASES = [
        'hugging face' => 'huggingface',
    ];

    /**
     * Normalize a provider/service name to a single canonical, comparable key
     * (lowercase, trimmed, aliases collapsed).
     *
     * The catalog authors provider names in CamelCase ('Anthropic', 'OpenAI',
     * 'Google'); comparison code must never match those against a raw lowercase
     * literal (the #1313 class of silent bug). Route provider-name comparisons
     * through this normalizer (services) or {@see \App\Entity\Model::isProvider()}
     * (entities) so casing can never diverge.
     */
    public static function normalizeProvider(string $service): string
    {
        $key = strtolower(trim($service));

        return self::PROVIDER_ALIASES[$key] ?? $key;
    }

    /**
     * Collapse DB service-name buckets onto canonical provider keys so
     * aliases ("Hugging Face" / "HuggingFace") count as one provider.
     *
     * @param array<string, array{active: int, total: int}> $countsByService
     *
     * @return array<string, array{active: int, total: int}>
     */
    public static function collapseCountsByProvider(array $countsByService): array
    {
        $merged = [];
        foreach ($countsByService as $service => $counts) {
            $key = self::normalizeProvider((string) $service);
            if (!isset($merged[$key])) {
                $merged[$key] = ['active' => 0, 'total' => 0];
            }
            $merged[$key]['active'] += (int) $counts['active'];
            $merged[$key]['total'] += (int) $counts['total'];
        }

        return $merged;
    }

    /**
     * Insert or update a model row via `INSERT … ON DUPLICATE KEY UPDATE`.
     *
     * Field ownership rules:
     *   - **Catalog-owned** (always overwritten on UPDATE):
     *     BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT,
     *     BQUALITY, BRATING, BJSON. Truth lives in this class; deploy = update.
     *   - **Operator-owned** (only set on INSERT, NEVER overwritten):
     *     BSELECTABLE, BACTIVE, BISDEFAULT, BSHOWWHENFREE. These can be toggled
     *     by admins via the AdminModelsService UI; container restarts must not
     *     wipe those choices. They are seeded from the catalog on INSERT only
     *     (so a FRESH install reflects the catalog default) and are absent from
     *     the ON DUPLICATE KEY UPDATE clause (so an admin override on an EXISTING
     *     row survives every restart). For BSHOWWHENFREE the catalog default is 0;
     *     a catalog row may opt in with `showWhenFree => 1` (e.g. the free,
     *     self-hosted Ollama bge-m3 embedding model that must stay visible despite
     *     having no per-token price). Bringing existing installs to a new
     *     visibility default is a migration's job, not the seeder's.
     *
     * Every write embeds the catalog fingerprint into BJSON under
     * self::FINGERPRINT_KEY. ModelSeeder reads this back to detect manual UI edits
     * and only re-applies catalog values to rows whose values still match the
     * previously-seeded fingerprint.
     *
     * Returns the MySQL/MariaDB affected-rows value so callers can distinguish
     * inserts from updates:
     *   - 1 → row was inserted
     *   - 2 → existing row was updated (values differed)
     *   - 0 → existing row was unchanged (values identical)
     *
     * A row with `'id' => null` is inserted under the next free id. The
     * catalog key is not written here: migrations call this method on
     * databases older than BMODELS.BCATALOGKEY. A new catalog model is
     * written through {@see insert()}, which adds it.
     */
    public static function upsert(Connection $connection, array $model, bool $system = false): int
    {
        $json = is_array($model['json'] ?? null) ? $model['json'] : [];
        $json[self::FINGERPRINT_KEY] = self::fingerprint($model);

        return (int) $connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                BSERVICE = VALUES(BSERVICE), BNAME = VALUES(BNAME), BTAG = VALUES(BTAG),
                BPROVID = VALUES(BPROVID), BPRICEIN = VALUES(BPRICEIN),
                BINUNIT = VALUES(BINUNIT), BPRICEOUT = VALUES(BPRICEOUT),
                BOUTUNIT = VALUES(BOUTUNIT), BQUALITY = VALUES(BQUALITY),
                BRATING = VALUES(BRATING),
                BJSON = VALUES(BJSON)',
            [
                $model['id'], $model['service'], $model['name'], $model['tag'],
                $model['selectable'], $model['active'], $model['providerId'],
                $model['priceIn'], $model['inUnit'], $model['priceOut'],
                $model['outUnit'], $model['quality'], $model['rating'],
                $system ? 1 : 0,
                (int) ($model['showWhenFree'] ?? 0),
                json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    /**
     * Compute a stable fingerprint of a model's catalog-owned fields.
     *
     * The hash deliberately ignores operator-owned columns (BSELECTABLE, BACTIVE,
     * BISDEFAULT, BSHOWWHENFREE) and the fingerprint key itself, so that:
     *   - admins toggling enabled/active flags do NOT shift the fingerprint, and
     *   - the value we write into BJSON.__catalog_fingerprint can be regenerated
     *     deterministically from the row we read back later.
     *
     * Floats are rounded to FINGERPRINT_FLOAT_PRECISION decimals to neutralise the
     * float→string→float round trip performed by the DBAL float type.
     *
     * @param array<string, mixed> $row catalog or DB-shaped row (see ModelSeeder::loadExistingRowsById)
     */
    public static function fingerprint(array $row): string
    {
        $json = is_array($row['json'] ?? null) ? $row['json'] : [];
        unset($json[self::FINGERPRINT_KEY], $json[self::ORIGIN_KEY]);

        $payload = [
            'service' => (string) ($row['service'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'tag' => (string) ($row['tag'] ?? ''),
            'providerId' => (string) ($row['providerId'] ?? ''),
            'priceIn' => round((float) ($row['priceIn'] ?? 0.0), self::FINGERPRINT_FLOAT_PRECISION),
            'inUnit' => (string) ($row['inUnit'] ?? ''),
            'priceOut' => round((float) ($row['priceOut'] ?? 0.0), self::FINGERPRINT_FLOAT_PRECISION),
            'outUnit' => (string) ($row['outUnit'] ?? ''),
            'quality' => round((float) ($row['quality'] ?? 0.0), self::FINGERPRINT_FLOAT_PRECISION),
            'rating' => round((float) ($row['rating'] ?? 0.0), self::FINGERPRINT_FLOAT_PRECISION),
            'json' => $json,
        ];

        return hash(
            'sha256',
            (string) json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Resolve a catalog key like `service:providerId:tag` (or `service:providerId`
     * for unambiguous keys) to the id the catalog names for it. Returns null if
     * no unique match exists.
     *
     * That id is only where the row is written while it is free. Another
     * model may hold it on a given database, so code that reads or writes
     * BMODELS resolves the key through
     * {@see \App\Repository\ModelRepository::findIdByCatalogKey()} (services)
     * or {@see localIdByKey()} (seeders). This method is for code that only
     * asks whether the catalog knows a key.
     */
    public static function findBidByKey(string $key): ?int
    {
        $matches = self::find($key);

        return 1 === count($matches) ? (int) $matches[0]['id'] : null;
    }

    /**
     * The catalog key of a row: `service:providerId:tag` in lower case, a
     * colon in the provider id written as `-`, the form {@see find()}
     * matches. BMODELS.BCATALOGKEY holds it on every row the catalog wrote,
     * and it is how that row is found: the BID differs between installs.
     *
     * @param array<string, mixed> $row catalog or DB-shaped row
     */
    public static function key(array $row): string
    {
        return self::keyOf((string) $row['service'], (string) $row['providerId'], (string) $row['tag']);
    }

    /**
     * {@see key()} from its parts. Also spells the key of a model an
     * administrator added, which an allow list may name.
     */
    public static function keyOf(string $service, string $providerId, string $tag): string
    {
        return self::shortKeyOf($service, $providerId).':'.strtolower($tag);
    }

    /**
     * The key without its tag, `service:providerId`: it names every task of
     * a model at once.
     */
    public static function shortKeyOf(string $service, string $providerId): string
    {
        return strtolower($service).':'.strtolower(str_replace(':', '-', $providerId));
    }

    /**
     * What makes two rows the same model: provider, provider model id and
     * task. The numeric id is not part of it.
     *
     * @param array<string, mixed> $row catalog or DB-shaped row
     */
    public static function identity(array $row): string
    {
        return self::normalizeProvider((string) ($row['service'] ?? ''))
            .'|'.strtolower((string) ($row['providerId'] ?? ''))
            .'|'.strtolower((string) ($row['tag'] ?? ''));
    }

    /**
     * The id of this database's row for a catalog model, or null while it
     * holds none.
     *
     * @param array<string, mixed> $model a catalog row
     */
    public static function localId(Connection $connection, array $model): ?int
    {
        $id = $connection->fetchOne('SELECT BID FROM BMODELS WHERE BCATALOGKEY = ?', [self::key($model)]);

        return false === $id || null === $id ? null : (int) $id;
    }

    /**
     * {@see localId()} for a catalog key. Null when the key does not name
     * exactly one catalog model, or when this database holds no row for it.
     */
    public static function localIdByKey(Connection $connection, string $key): ?int
    {
        $matches = self::find($key);

        return 1 === count($matches) ? self::localId($connection, $matches[0]) : null;
    }

    /**
     * The catalog row with this id, or null when the catalog lists none (a
     * retired model it dropped).
     *
     * @return array<string, mixed>|null
     */
    public static function entry(int $catalogId): ?array
    {
        foreach (self::rows() as $row) {
            if ($catalogId === (int) $row['id']) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Write a catalog model this database does not hold yet and return its
     * id: the id the catalog names while it is free, else the next free one.
     *
     * @param array<string, mixed> $model a catalog row
     */
    public static function add(Connection $connection, array $model, bool $system = false): int
    {
        $taken = false !== $connection->fetchOne('SELECT BID FROM BMODELS WHERE BID = ?', [$model['id']]);

        return self::insert($connection, $taken ? array_merge($model, ['id' => null]) : $model, $system);
    }

    /**
     * Insert a catalog row under the id it carries (null: the next free id),
     * give it its key and return its id. One transaction holds both
     * statements: when a concurrent writer took the key first, the unique
     * index refuses ours and the row goes with it, so no keyless copy stays.
     *
     * @param array<string, mixed> $model a catalog row
     */
    public static function insert(Connection $connection, array $model, bool $system = false): int
    {
        $connection->beginTransaction();
        try {
            self::upsert($connection, $model, $system);
            $id = null === $model['id'] ? (int) $connection->lastInsertId() : (int) $model['id'];
            $connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = ? WHERE BID = ?', [self::key($model), $id]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $id;
    }

    /**
     * Enable a catalog model: insert it when absent, otherwise restore the
     * operator-owned visibility flags to the catalog values. Catalog-owned
     * columns of an existing row are left untouched — an admin's price or
     * name edits must survive an enable exactly like they survive a re-seed.
     */
    public static function enable(Connection $connection, array $model, bool $system = false): void
    {
        $id = self::localId($connection, $model);
        if (null === $id) {
            self::add($connection, $model, $system);

            return;
        }

        $connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = ?, BSELECTABLE = ? WHERE BID = ?',
            [$model['active'], $model['selectable'], $id]
        );
    }

    /**
     * Disable a catalog model WITHOUT deleting it. Rows are never removed:
     * BMESSAGES references the BID, and ModelSeeder re-inserts any absent
     * catalog row on the next container start, which silently reverted the
     * old DELETE-based disable. The flags are operator-owned (never written
     * on the upsert UPDATE path), so the deactivation survives every re-seed.
     * A model missing from the database is inserted first so the deactivation
     * sticks for future seeds too.
     */
    public static function disable(Connection $connection, array $model): void
    {
        $id = self::localId($connection, $model) ?? self::add($connection, $model);

        $connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = 0, BSELECTABLE = 0 WHERE BID = ?',
            [$id]
        );
    }

    /**
     * Find models matching the given key.
     *
     * @param string $key Format: "service:providerId" or "service:providerId:tag"
     *
     * @return array[] Matching model definitions
     */
    public static function find(string $key): array
    {
        $key = strtolower($key);
        $results = [];

        foreach (self::rows() as $model) {
            $modelKey = self::shortKeyOf((string) $model['service'], (string) $model['providerId']);
            $modelKeyWithTag = $modelKey.':'.strtolower($model['tag']);

            if ($key === $modelKey || $key === $modelKeyWithTag) {
                $results[] = $model;
            }
        }

        return $results;
    }

    /**
     * Get all unique model keys (service:providerId).
     *
     * @return string[]
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (self::rows() as $model) {
            $key = self::shortKeyOf((string) $model['service'], (string) $model['providerId']);
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * Get all model definitions.
     *
     * @return array[]
     */
    public static function all(): array
    {
        return self::rows();
    }

    /**
     * The catalog rows with {@see RETIREMENTS} and the dated price steps of
     * {@see ScheduledPriceSteps} applied.
     *
     * A retired model cannot serve a request, so `active` and `selectable` are
     * derived from the registry instead of being repeated on the row. Recording
     * the retirement is therefore the whole edit: forgetting the flags used to
     * ship a fresh install a row it would offer, select and bill for a model the
     * provider had switched off.
     *
     * A price a provider announced for a fixed date is derived the same way:
     * the row authors the earlier price and the step supplies the later one
     * from its date on, so the seeder writes the price in force.
     *
     * The values are memoised per set of steps in force. The other inputs are
     * compile-time constants, so a long-running process still picks up a step
     * when its date arrives and never serves a stale derivation.
     *
     * @return array[]
     */
    private static function rows(): array
    {
        $now = Clock::get()->now();

        return self::$rows[ScheduledPriceSteps::signature($now)] ??= ScheduledPriceSteps::applyToCatalogRows(
            self::withRetirementsApplied(self::MODELS),
            $now,
        );
    }

    /**
     * Force every retired row off, whatever the catalog row itself says.
     *
     * Kept separate from {@see rows()} so the derivation is testable against a
     * row that still claims to be active — the case the registry exists to make
     * impossible.
     *
     * @param array[] $rows
     *
     * @return array[]
     *
     * @internal
     */
    public static function withRetirementsApplied(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (!isset(self::RETIREMENTS[(int) ($row['id'] ?? 0)])) {
                continue;
            }

            $rows[$index]['active'] = 0;
            $rows[$index]['selectable'] = 0;
        }

        return $rows;
    }

    /**
     * Every recorded retirement, keyed by the retired BID.
     *
     * @return array<int, array{providerId: string, retiredOn: string, successor: string|null, reason: string, key?: string}>
     */
    public static function retirements(): array
    {
        return self::RETIREMENTS;
    }

    /**
     * The retirement record for a BID, or null when the model is not retired.
     *
     * @return array{providerId: string, retiredOn: string, successor: string|null, reason: string, key?: string}|null
     */
    public static function retirement(int $bid): ?array
    {
        return self::RETIREMENTS[$bid] ?? null;
    }

    public static function isRetired(int $bid): bool
    {
        return isset(self::RETIREMENTS[$bid]);
    }

    /**
     * True when this provider id is still in the catalog and every row is inactive.
     *
     * A fully retired id no longer sells a long-context tier: the tier leaves
     * {@see CONTEXT_PRICING} with the last live row. LiteLLM may still publish
     * one, and that is not a price we bill.
     */
    public static function isFullyRetired(string $providerId): bool
    {
        $seen = false;
        foreach (self::all() as $row) {
            if ((string) ($row['providerId'] ?? '') !== $providerId) {
                continue;
            }
            $seen = true;
            if (1 === (int) ($row['active'] ?? 0)) {
                return false;
            }
        }

        return $seen;
    }

    /**
     * The BID that replaces a retired model.
     *
     * Null covers three different situations that all mean "do not substitute":
     * the model is not retired, the retirement deliberately records no successor
     * (an embedding model, or a provider that shipped no replacement), or the
     * recorded successor key no longer resolves to exactly one catalog entry
     * because it was itself retired later.
     */
    public static function successorBid(int $bid): ?int
    {
        $successor = self::RETIREMENTS[$bid]['successor'] ?? null;

        return null === $successor ? null : self::findBidByKey($successor);
    }

    /**
     * The closest live sibling of a model, as a catalog key a RETIREMENTS entry
     * can carry — a starting point for a retirement, never a decision.
     *
     * "Closest" is the same service and the same capability tag at the nearest
     * output price, because that is what past retirements actually chose: the
     * shut-down TrustedTokens DeepSeek V4 Flash went to GLM-5.3-Flash at the
     * identical $0.15/$0.30, and V4 Pro to the remaining flagship. Price, not
     * name, is what an operator notices after the substitution.
     *
     * Null means the catalog offers no sibling — a real answer for an embedding
     * model or a provider that shipped no replacement, where `successor => null`
     * is the correct entry. The suggestion still has to be verified against the
     * provider: a same-price row can lack a capability the retired one had.
     */
    public static function suggestSuccessorKey(int $bid): ?string
    {
        $retired = self::entry($bid);
        if (null === $retired) {
            return null;
        }

        $service = self::normalizeProvider($retired['service']);
        $best = null;

        foreach (self::rows() as $row) {
            if ($bid === (int) $row['id'] || 1 !== (int) ($row['active'] ?? 0)) {
                continue;
            }
            if ($row['tag'] !== $retired['tag'] || self::normalizeProvider($row['service']) !== $service) {
                continue;
            }

            $distance = abs((float) ($row['priceOut'] ?? 0.0) - (float) ($retired['priceOut'] ?? 0.0));
            $quality = (float) ($row['quality'] ?? 0.0);

            if (null === $best || $distance < $best['distance'] || ($distance === $best['distance'] && $quality > $best['quality'])) {
                $best = ['row' => $row, 'distance' => $distance, 'quality' => $quality];
            }
        }

        if (null === $best) {
            return null;
        }

        $key = sprintf(
            '%s:%s:%s',
            strtolower((string) $best['row']['service']),
            (string) $best['row']['providerId'],
            (string) $best['row']['tag'],
        );

        // A key that does not resolve back to exactly one row would fail
        // ModelCatalogRetirementTest the moment someone pasted it.
        return null === self::findBidByKey($key) ? null : $key;
    }

    /**
     * All catalog models of a provider/service, matched via
     * {@see normalizeProvider()} (case-insensitive, aliases collapsed —
     * e.g. "groq", "Ollama", "Hugging Face").
     *
     * @return array[] matching model definitions
     */
    public static function findByService(string $service): array
    {
        $service = self::normalizeProvider($service);
        $results = [];

        foreach (self::rows() as $model) {
            if (self::normalizeProvider($model['service']) === $service) {
                $results[] = $model;
            }
        }

        return $results;
    }

    /**
     * Every service name in the catalog, keyed by its normalized form
     * (e.g. 'openai' => 'OpenAI'). Used to validate --provider input and to
     * print the accepted values.
     *
     * @return array<string, string>
     */
    public static function serviceNames(): array
    {
        $names = [];
        foreach (self::rows() as $model) {
            $names[self::normalizeProvider($model['service'])] ??= $model['service'];
        }

        ksort($names);

        return $names;
    }

    private const MODELS = [
        // ==================== OLLAMA MODELS ====================
        [
            'id' => 13,
            'service' => 'Ollama',
            'name' => 'bge-m3 (Ollama, self-hosted)',
            'tag' => 'vectorize',
            // Selectable in the admin "switch embedding model" dropdown so
            // operators running a private Ollama / GPU server can pin RAG
            // to their own bge-m3 deployment instead of paying
            // per-token to Cloudflare or OpenAI. Same 1024-dim vector space as
            // the Cloudflare bge-m3 (BID 187), so switching between the two
            // is a "free" change from the collection's point of view.
            'selectable' => 1,
            'active' => 1,
            // This is the default VECTORIZE model for self-hosted / local-dev
            // installs (see DefaultModelConfigSeeder). It has no per-token price,
            // so without this opt-in `isHiddenBecauseFree()` would strip it from
            // the user-facing model list at /config/ai-models even though RAG
            // actually depends on it. Keep it visible.
            'showWhenFree' => 1,
            'providerId' => 'bge-m3',
            'priceIn' => 0,
            'inUnit' => 'free',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'BAAI/bge-m3 multilingual embeddings (1024-dim) running on the operator\'s own Ollama server. Free at point of use - ideal when a local GPU is available. Same vector space as Cloudflare bge-m3 (BID 187).',
                'params' => [
                    'model' => 'bge-m3',
                    'input' => [],
                ],
                'features' => ['embedding', 'multilingual'],
                'meta' => ['dimensions' => 1024, 'context_window' => '8192', 'provider' => 'ollama'],
            ],
        ],
        [
            'id' => 79,
            'service' => 'Ollama',
            'name' => 'gpt-oss:120b',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-oss:120b',
            'priceIn' => 0.05,
            'inUnit' => 'per1M',
            'priceOut' => 0.25,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Local model on synaplans company server in Germany. OpenAI\'s open-weight GPT-OSS (120B). 128K context, Apache-2.0 license, MXFP4 quantization; supports tools/agentic use cases.',
                'max_tokens' => 16384,
                'params' => ['model' => 'gpt-oss:120b'],
                'meta' => ['family' => 'openai', 'jurisdiction' => 'local', 'context_window' => '128000', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'MXFP4'],
            ],
        ],
        [
            // The local chat model the compose stack actually pulls
            // (_docker/backend/docker-entrypoint.sh, ENABLE_LOCAL_GPT_OSS=true).
            // ProviderDefaultsService binds the Ollama defaults here: the 120b
            // sibling above needs ~65 GB of VRAM and is never downloaded by the
            // entrypoint, so pointing the defaults at it made the advertised
            // "runs fully local" path unreachable.
            'id' => 322,
            'service' => 'Ollama',
            'name' => 'gpt-oss:20b',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            // Free at point of use, but it is the local install's default chat
            // model — keep it in the user-facing list (see bge-m3 above).
            'showWhenFree' => 1,
            'providerId' => 'gpt-oss:20b',
            'priceIn' => 0,
            'inUnit' => 'free',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI\'s open-weight GPT-OSS (20B) on the operator\'s own Ollama server — the model the Synaplan compose stack downloads for local AI. 128K context, Apache-2.0, MXFP4 quantization; runs on a single GPU or a well-equipped CPU box (~14 GB).',
                'max_tokens' => 16384,
                'params' => ['model' => 'gpt-oss:20b'],
                'meta' => ['family' => 'openai', 'jurisdiction' => 'local', 'context_window' => '128000', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'MXFP4'],
            ],
        ],
        [
            'id' => 172,
            'service' => 'Ollama',
            'name' => 'Qwen 3.5 35B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.5:35b',
            'priceIn' => 0.15,
            'inUnit' => 'per1M',
            'priceOut' => 0.4,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Local model on GPU server. Alibaba Qwen 3.5 35B - strong reasoning and coding.',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen3.5:35b'],
                'meta' => ['family' => 'alibaba', 'jurisdiction' => 'local', 'context_window' => '32768', 'max_output' => '32768'],
            ],
        ],
        // ==================== WHISPER (local whisper.cpp) ====================
        // In-process STT for air-gapped / browser-limited installs. No API key.
        // Availability is WHISPER_ENABLED + the whisper.cpp binary (see WhisperProvider).
        [
            'id' => 330,
            'service' => 'Whisper',
            'name' => 'Whisper (local)',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'showWhenFree' => 1,
            'providerId' => 'whisper',
            'priceIn' => 0,
            'inUnit' => 'free',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 6,
            'rating' => 1,
            'json' => [
                'description' => 'On-server whisper.cpp transcription. Works without a cloud API key — use this for air-gapped speech-to-text. The model file is WHISPER_DEFAULT_MODEL (tiny/base/small/medium/large).',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'whisper'],
                'features' => ['local', 'multilingual'],
            ],
        ],
        // ==================== GROQ MODELS ====================
        // Retired 2026-08 (Groq shutdowns, https://console.groq.com/docs/deprecations):
        //   - BID 9   llama-3.3-70b-versatile                    (chat)     → 324
        //   - BID 17  meta-llama/llama-4-scout-17b-16e-instruct  (pic2text) → 325
        //   - BID 53  qwen/qwen3-32b                             (chat)     → 324
        //   - BID 236 llama-3.1-8b-instant                       (chat)     → 75
        // Deactivated in existing installs by Version20260819080000; the BIDs
        // must never be reused (BMESSAGES rows reference them).
        // Retired 2026-12 (same page): BIDs 324/325 qwen/qwen3.6-27b → 483/484.
        [
            // Snapshot 2026-08-19 (https://console.groq.com/docs/model/qwen/qwen3.6-27b).
            'id' => 324,
            'service' => 'Groq',
            'name' => 'Qwen 3.6 27B',
            'tag' => 'chat',
            // Retired: Groq replaced it with Qwen 3.8 27B. See ModelCatalog::RETIREMENTS[324].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'qwen/qwen3.6-27b',
            'priceIn' => 0.60,
            'inUnit' => 'per1M',
            'priceOut' => 3.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 5,
            'json' => [
                'description' => 'Groq Qwen 3.6 27B - flagship-level reasoning and agentic coding in a compact dense model (~500 t/s). Successor to Llama 3.3 70B and Qwen3 32B on Groq. Supports tool use and JSON mode; reasoning is hidden from the output.',
                'max_tokens' => 16384,
                'params' => [
                    'model' => 'qwen/qwen3.6-27b',
                    'reasoning_format' => 'hidden',
                ],
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'quantization' => 'TruePoint Numerics', 'groq_tier' => 'preview'],
                'features' => ['tool_use'],
            ],
        ],
        [
            // Vision variant of the row above (same upstream model id). Groq's
            // recommended replacement for the retired Llama 4 Scout.
            'id' => 325,
            'service' => 'Groq',
            'name' => 'Qwen 3.6 27B Vision',
            'tag' => 'pic2text',
            // Retired with BID 324. See ModelCatalog::RETIREMENTS[325].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'qwen/qwen3.6-27b',
            'priceIn' => 0.60,
            'inUnit' => 'per1M',
            'priceOut' => 3.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 0,
            'json' => [
                'description' => 'Groq Qwen 3.6 27B vision - 131K context, up to 3 images (20 MB each), supports tool use and JSON mode. Replaces Llama 4 Scout.',
                'params' => [
                    'model' => 'qwen/qwen3.6-27b',
                    'max_completion_tokens' => 1024,
                ],
                'features' => ['vision'],
                'meta' => ['groq_tier' => 'preview'],
            ],
        ],
        [
            // Snapshot 2026-12-24 (https://console.groq.com/docs/model/qwen/qwen3.8-27b):
            // $0.80 / $4.00 per 1M tokens, 131,072 context, 16,384 output
            // tokens, Preview. The replacement Groq names for Qwen 3.6 27B
            // (https://console.groq.com/docs/deprecations). The id is in
            // GET /openai/v1/models, and a chat request with
            // `reasoning_format: hidden` was answered on the same day.
            'id' => 483,
            'service' => 'Groq',
            'name' => 'Qwen 3.8 27B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen/qwen3.8-27b',
            'priceIn' => 0.80,
            'inUnit' => 'per1M',
            'priceOut' => 4.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 5,
            'json' => [
                'description' => 'Groq Qwen 3.8 27B - reasoning and agentic coding in a compact dense model (~450 t/s). Successor to Qwen 3.6 27B on Groq. Supports tool use and JSON mode; reasoning is hidden from the output.',
                'max_tokens' => 16384,
                'params' => [
                    'model' => 'qwen/qwen3.8-27b',
                    'reasoning_format' => 'hidden',
                ],
                // groq_tier: Groq's own lifecycle class. "preview" carries an
                // explicit "may be discontinued at short notice" warning, which
                // is why this row is selectable but is not a recommended text
                // default (see ProviderDefaultsService).
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'quantization' => 'TruePoint Numerics', 'groq_tier' => 'preview'],
                'features' => ['tool_use'],
            ],
        ],
        [
            // Vision variant of the row above (same upstream model id): text
            // and images in, up to 3 images of 20 MB per request. An image
            // request was answered on 2026-12-24.
            'id' => 484,
            'service' => 'Groq',
            'name' => 'Qwen 3.8 27B Vision',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen/qwen3.8-27b',
            'priceIn' => 0.80,
            'inUnit' => 'per1M',
            'priceOut' => 4.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 0,
            'json' => [
                'description' => 'Groq Qwen 3.8 27B vision - 131K context, up to 3 images (20 MB each), supports tool use and JSON mode. Replaces Qwen 3.6 27B Vision.',
                'params' => [
                    'model' => 'qwen/qwen3.8-27b',
                    'max_completion_tokens' => 1024,
                ],
                'features' => ['vision'],
                // Preview on Groq, and still the recommended PIC2TEXT default:
                // it is the only Groq model that accepts image input at all.
                'meta' => ['groq_tier' => 'preview'],
            ],
        ],
        [
            'id' => 21,
            'service' => 'Groq',
            'name' => 'whisper-large-v3',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'whisper-large-v3',
            'priceIn' => 0.111,
            'inUnit' => 'perhour',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Groq Whisper Large V3 - Best accuracy for multilingual transcription and translation. Supports 50+ languages.',
                // Billed on audio duration. RateLimitService passes the transcript
                // duration as media_usage.duration_seconds; CostCalculationService
                // normalises the perhour price to per-second (see #1314).
                'pricing_mode' => 'per_second',
                'params' => [
                    'file' => '*LOCALFILEPATH*',
                    'model' => 'whisper-large-v3',
                    'response_format' => 'verbose_json',
                ],
            ],
        ],
        [
            'id' => 50,
            'service' => 'Groq',
            'name' => 'whisper-large-v3-turbo',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'whisper-large-v3-turbo',
            'priceIn' => 0.04,
            'inUnit' => 'perhour',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Groq Whisper Large V3 Turbo - Fast and cost-effective transcription. 3x cheaper than V3. No translation support.',
                // Billed on audio duration (perhour → per-second at bill time, #1314).
                'pricing_mode' => 'per_second',
                'params' => [
                    'file' => '*LOCALFILEPATH*',
                    'model' => 'whisper-large-v3-turbo',
                    'response_format' => 'verbose_json',
                ],
            ],
        ],
        [
            'id' => 75,
            'service' => 'Groq',
            'name' => 'gpt-oss-20b',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'openai/gpt-oss-20b',
            // Groq 2026-12-09: $0.17 in / $0.09 cached / $0.36 out per 1M
            // (https://console.groq.com/docs/model/openai/gpt-oss-20b, #3332).
            'priceIn' => 0.17,
            'inUnit' => 'per1M',
            'priceOut' => 0.36,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 3,
            'json' => [
                'description' => 'Groq GPT-OSS 20B - 21B-Parameter MoE-Modell. Optimiert für niedrige Latenz und schnelle Inferenz. Sehr schnell durch Groq Hardware.',
                'max_tokens' => 16384,
                'params' => ['model' => 'openai/gpt-oss-20b'],
                'cache_read_price_per_1M' => 0.09,
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
                'features' => ['tool_use'],
            ],
        ],
        [
            'id' => 76,
            'service' => 'Groq',
            'name' => 'gpt-oss-120b',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'openai/gpt-oss-120b',
            // Groq 2026-12-09: $0.33 in / $0.17 cached / $0.71 out per 1M
            // (https://console.groq.com/docs/model/openai/gpt-oss-120b, #3332).
            'priceIn' => 0.33,
            'inUnit' => 'per1M',
            'priceOut' => 0.71,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 4,
            'json' => [
                'description' => 'Groq GPT-OSS 120B - 120B-Parameter MoE-Modell. Für anspruchsvolle agentische Anwendungen. Schnelle Inferenz dank Groq Hardware.',
                'max_tokens' => 16384,
                'params' => ['model' => 'openai/gpt-oss-120b'],
                'cache_read_price_per_1M' => 0.17,
                'meta' => ['family' => 'openai', 'jurisdiction' => 'US', 'context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
                'features' => ['tool_use'],
            ],
        ],
        // Phase 2d: dedicated MEM-tagged models for backgrounded memory
        // extraction. The MEM tag keeps these out of the user-facing chat
        // model picker so picking a heavy chat model (Gemini 3 Pro, Claude
        // Opus, etc.) never cascades into post-stream extraction latency.
        // MemoryExtractionService resolves via
        // ModelConfigService::getDefaultModel('MEM', $userId), which reads
        // BCONFIG.DEFAULTMODEL/MEM (seeded by DefaultModelConfigSeeder via
        // findBidByKey lookup, so the mapping is BID-agnostic at the call
        // site).
        //
        // Three options seeded by default — pick whichever the operator's
        // setup makes cheapest/fastest:
        //   - 220: Groq gpt-oss-120b      (~200 ms TTFT, $0.33/$0.71 per 1M tokens)
        //   - 221: Local Ollama gpt-oss:120b (free, latency depends on the GPU box)
        //   - 222: Anthropic Claude Sonnet 5 (highest quality, slowest)
        //   - 386: Cerebras GPT OSS 120B  (~3,000 t/s, $0.35/$0.75 per 1M tokens)
        [
            'id' => 220,
            'service' => 'Groq',
            'name' => 'gpt-oss-120b',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'openai/gpt-oss-120b',
            // Same Groq rate as BID 76 (#3332).
            'priceIn' => 0.33,
            'inUnit' => 'per1M',
            'priceOut' => 0.71,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 4,
            'json' => [
                'description' => 'Groq-hosted gpt-oss-120b for memory extraction. Sub-200 ms TTFT — recommended default for the post-stream memory pipeline.',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'openai/gpt-oss-120b'],
                'cache_read_price_per_1M' => 0.17,
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
            ],
        ],
        [
            'id' => 221,
            'service' => 'Ollama',
            'name' => 'gpt-oss:120b',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'gpt-oss:120b',
            'priceIn' => 0.05,
            'inUnit' => 'per1M',
            'priceOut' => 0.25,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Local Ollama gpt-oss:120b for memory extraction. Same weights as the Groq option; runs on the operator\'s GPU box (zero per-token cost, latency depends on hardware).',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'gpt-oss:120b'],
                'meta' => ['context_window' => '128000', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'MXFP4'],
            ],
        ],
        [
            // Memory-extraction twin of BID 322 — the local model the entrypoint
            // downloads, so a fully local install can run the memory pipeline
            // without the 120b weights.
            'id' => 323,
            'service' => 'Ollama',
            'name' => 'gpt-oss:20b',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'gpt-oss:20b',
            'priceIn' => 0,
            'inUnit' => 'free',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Local Ollama gpt-oss:20b for memory extraction. Same weights as the local chat default (BID 322); zero per-token cost, latency depends on hardware.',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'gpt-oss:20b'],
                'meta' => ['context_window' => '128000', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'MXFP4'],
            ],
        ],
        [
            // Moved from the retired Claude Opus 4.6 to Claude Sonnet 5 (same BID
            // so an operator who selected this MEM option keeps working).
            'id' => 222,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'claude-sonnet-5',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Anthropic Claude Sonnet 5 for memory extraction. Highest extraction quality; significantly more expensive than the Groq/Ollama gpt-oss options — pick this only when extraction accuracy matters more than latency.',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'claude-sonnet-5'],
                'meta' => ['context_window' => '1000000', 'max_output' => '64000'],
            ],
        ],
        // ==================== OPENAI MODELS ====================
        // GPT Transcribe — whisper-1's successor on /v1/audio/transcriptions.
        // $0.0045/min per https://developers.openai.com/api/docs/models/gpt-transcribe
        // (verified 2026-11-27). OpenAISpeech asks for `json` (no segments)
        // and sends a language hint as `languages[]` instead of `language`.
        [
            'id' => 454,
            'service' => 'OpenAI',
            'name' => 'GPT Transcribe',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-transcribe',
            'priceIn' => 0.0045,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT Transcribe - high-accuracy speech-to-text for uploaded audio. Detects the spoken language automatically.',
                // Billed on audio duration (permin → per-second at bill time, #1314).
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'gpt-transcribe', 'response_format' => 'json'],
                'features' => ['multilingual'],
            ],
        ],
        [
            'id' => 87,
            'service' => 'OpenAI',
            'name' => 'text-embedding-3-small',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'text-embedding-3-small',
            'priceIn' => 0.02,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI text embedding model (1536 dimensions) for RAG and semantic search.',
                'params' => ['model' => 'text-embedding-3-small'],
                'meta' => ['dimensions' => 1536],
            ],
        ],
        [
            'id' => 88,
            'service' => 'OpenAI',
            'name' => 'text-embedding-3-large',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'text-embedding-3-large',
            'priceIn' => 0.13,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI large text embedding model (3072 dimensions) for high-accuracy RAG.',
                'params' => ['model' => 'text-embedding-3-large'],
                'meta' => ['dimensions' => 3072],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6 Astra — GA rollout 2026-09-04 (Trusted Access first;
        // Plus/Pro/Business/Enterprise and API in the following days).
        // OpenAI's most capable model for end-to-end reasoning, coding,
        // research and documents. Responses API; image input; reasoning.effort
        // is low / medium / high / xhigh / max (no none/minimal skip tier).
        // Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6-astra
        // (verified 2026-09-04): $10 in / $50 out, cached input $1,
        // cache writes $12.50. Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 340,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Astra',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-astra',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Astra - OpenAI\'s most capable model for complex reasoning, coding, research, and documents. Fast, with a very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6-astra'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $1/1M (0.1x). Authored here
                // because LiteLLM will not know a just-launched SKU, and the
                // non-Anthropic CostCalculationService fallback is 50%.
                'cache_read_price_per_1M' => 1.00,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-30',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 341,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Astra (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-astra',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Astra for image analysis and vision tasks. OpenAI\'s most capable option for understanding images and extracting text.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6-astra'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 1.00,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-30',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6 Sol — released 2026-09-22. Sibling of GPT-6 Astra for complex
        // coding and agentic workflows. Responses API; image input;
        // reasoning.effort supports none / low / medium / high / xhigh / max
        // (Chat Completions function calling requires none; prefer Responses).
        // Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6-sol
        // (verified 2026-09-24): $2 in / $10 out, cached input $0.20,
        // cache writes $2.50. Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 375,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Sol',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Sol - built for complex coding and agentic workflows. Fast, with a very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6-sol'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.20/1M (0.1x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.20,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-20',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 376,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Sol (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Sol for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6-sol'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.20,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-20',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6.1 Sol — released 2026-09-29. Near-Astra quality for complex
        // coding, computer use and professional work. Responses API (Chat
        // Completions has no tool calling); image input; reasoning.effort
        // supports low / medium / high / xhigh / max — no `none`, unlike
        // GPT-6 Sol. Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6.1-sol
        // (verified 2026-09-30): $2 in / $10 out, cached input $0.10,
        // cache writes $2.50. Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 381,
            'service' => 'OpenAI',
            'name' => 'GPT-6.1 Sol',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.1-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.1 Sol - near-Astra quality for complex coding, computer use and professional work at a fraction of the cost. Very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6.1-sol'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.10/1M (0.05x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.10,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-30',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 382,
            'service' => 'OpenAI',
            'name' => 'GPT-6.1 Sol (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.1-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.1 Sol for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6.1-sol'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.10,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-04-30',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6.1 Terra — fast, efficient GPT-6.1 tier for visual reasoning,
        // computer use and writing. Responses API (tool calling needs it);
        // image input; reasoning.effort supports none / low / medium / high /
        // xhigh / max. Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6.1-terra
        // (verified 2026-11-27): $1 in / $5 out, cached input $0.05,
        // cache writes $1.25. Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 455,
            'service' => 'OpenAI',
            'name' => 'GPT-6.1 Terra',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.1-terra',
            'priceIn' => 1,
            'inUnit' => 'per1M',
            'priceOut' => 5,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.1 Terra - fast, efficient model for visual reasoning, precise computer use and clear, natural writing. Very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6.1-terra'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.05/1M (0.05x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.05,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-06-01',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 456,
            'service' => 'OpenAI',
            'name' => 'GPT-6.1 Terra (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.1-terra',
            'priceIn' => 1,
            'inUnit' => 'per1M',
            'priceOut' => 5,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.1 Terra for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6.1-terra'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.05,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-06-01',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6.3 Astra — OpenAI's flagship reasoning model for complex
        // coding, visual design and research. Responses API (Chat
        // Completions is also offered upstream); image input; reasoning.effort
        // low / medium / high / xhigh / max (no `none`). Pricing per 1M tokens
        // from https://developers.openai.com/api/docs/models/gpt-6.3-astra and
        // https://developers.openai.com/api/docs/pricing (verified 2026-12-14):
        // $8 in / $40 out, cached input $0.40, 30-minute cache writes $10
        // (1.25x). Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 467,
            'service' => 'OpenAI',
            'name' => 'GPT-6.3 Astra',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.3-astra',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.3 Astra - OpenAI\'s flagship model for your hardest projects: complex coding, visual design and research. Very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6.3-astra'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.40/1M (0.05x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.40,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 468,
            'service' => 'OpenAI',
            'name' => 'GPT-6.3 Astra (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.3-astra',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.3 Astra for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6.3-astra'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.40,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6.2 Astra — OpenAI's most capable model for long-running
        // software, computer-use and document work. Responses API (Chat
        // Completions is also offered upstream); image input; the API rejects
        // reasoning.effort `none`. Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6.2-astra
        // (verified 2026-11-18): $8 in / $40 out, cached input $0.40,
        // 30-minute cache writes $10 (1.25x). Long-context (>272k) in
        // CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 437,
            'service' => 'OpenAI',
            'name' => 'GPT-6.2 Astra',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.2-astra',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.2 Astra - OpenAI\'s most capable model for your hardest projects: building and revising software, using a computer and working with documents. Very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6.2-astra'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.40/1M (0.05x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.40,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 438,
            'service' => 'OpenAI',
            'name' => 'GPT-6.2 Astra (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.2-astra',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.2 Astra for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6.2-astra'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.40,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6.2 Sol — Responses API (also offered on Chat Completions);
        // image input; the API rejects reasoning.effort `none`. Pricing per
        // 1M tokens from https://developers.openai.com/api/docs/models/gpt-6.2-sol
        // (verified 2026-11-18): $2 in / $10 out, cached input $0.10,
        // 30-minute cache writes $2.50 (1.25x). Long-context (>272k) in
        // CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 439,
            'service' => 'OpenAI',
            'name' => 'GPT-6.2 Sol',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.2-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.2 Sol - fast, cost-efficient model for coding, computer use and professional work. Very large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6.2-sol'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.10/1M (0.05x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.10,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-06-01',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 440,
            'service' => 'OpenAI',
            'name' => 'GPT-6.2 Sol (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6.2-sol',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6.2 Sol for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6.2-sol'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.10,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-06-01',
                ],
            ],
        ],
        // ----------------------------------------------------------------
        // GPT-6 Luna — released 2026-09-22. Efficient GPT-6 sibling for
        // focused, high-volume tasks. Responses API; image input;
        // reasoning.effort supports none / low / medium / high / xhigh / max
        // (Chat Completions function calling requires none; prefer Responses).
        // Pricing per 1M tokens from
        // https://developers.openai.com/api/docs/models/gpt-6-luna
        // (verified 2026-09-24): $0.10 in / $0.50 out, cached input $0.01,
        // cache writes $0.125. Long-context (>272k) in CONTEXT_PRICING.
        // ----------------------------------------------------------------
        [
            'id' => 377,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Luna',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-luna',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Luna - OpenAI\'s most efficient GPT-6 model for focused, high-volume tasks. Large context window and configurable thinking depth.',
                'max_tokens' => 128000,
                'params' => ['model' => 'gpt-6-luna'],
                'features' => ['reasoning', 'vision', 'tool_use'],
                // Official cached-input rate is $0.01/1M (0.1x); without it the
                // non-Anthropic CostCalculationService fallback bills 50%.
                'cache_read_price_per_1M' => 0.01,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'family' => 'openai',
                    'jurisdiction' => 'US',
                    'api' => 'responses',
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                    'reasoning_effort_default' => 'medium',
                ],
            ],
        ],
        [
            'id' => 378,
            'service' => 'OpenAI',
            'name' => 'GPT-6 Luna (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-6-luna',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-6 Luna for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gpt-6-luna'],
                'features' => ['reasoning', 'vision'],
                'cache_read_price_per_1M' => 0.01,
                'cache_write_multiplier' => 1.25,
                'meta' => [
                    'api' => 'responses',
                    'supports_images' => true,
                    'context_window' => '1050000',
                    'max_output' => '128000',
                    'knowledge_cutoff' => '2026-05-18',
                ],
            ],
        ],
        // GPT Image 2.5 (snapshot 2026-09-08). OpenAI bills per token: $5/1M
        // text in ($1.25 cached), $8/1M image in ($2 cached), $30/1M image out.
        // Each request is billed from the tokens OpenAI reports in the answer
        // (ImageTokenUsage, at the `meta` rates below; the Responses API also
        // bills the mainline model that called the image tool). The
        // quality × size prices are the fallback for an answer without usage,
        // taken from OpenAI's GPT Image 2.5 output-token calculator
        // (https://developers.openai.com/api/docs/guides/image-generation).
        [
            'id' => 348,
            'service' => 'OpenAI',
            'name' => 'GPT Image 2.5 Flare',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-image-2.5-flare',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.01317,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT Image 2.5 Flare - fastest high-quality everyday image generation and editing. Supports pic2pic via the Images and Responses APIs.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.01317],
                'default_quality' => 'medium',
                'default_size' => '1024x1024',
                // OpenAI GPT Image 2.5 calculator (output tokens × $30/1M).
                // low 1024² = 196 tok / $0.00588; medium = 439 / $0.01317;
                // high = 1756 / $0.05268; xhigh = 3122 / $0.09366;
                // max = 7024 / $0.21072. Portrait and landscape share a
                // token budget at each quality (158 / 343 / 1372 / 2459 / 5488).
                'quality_prices' => [
                    'low' => ['1024x1024' => 0.00588, '1024x1536' => 0.00474, '1536x1024' => 0.00474],
                    'medium' => ['1024x1024' => 0.01317, '1024x1536' => 0.01029, '1536x1024' => 0.01029],
                    'high' => ['1024x1024' => 0.05268, '1024x1536' => 0.04116, '1536x1024' => 0.04116],
                    'xhigh' => ['1024x1024' => 0.09366, '1024x1536' => 0.07377, '1536x1024' => 0.07377],
                    'max' => ['1024x1024' => 0.21072, '1024x1536' => 0.16464, '1536x1024' => 0.16464],
                ],
                'params' => ['model' => 'gpt-image-2.5-flare'],
                'features' => ['image', 'pic2pic'],
                'meta' => [
                    'api' => 'responses',
                    'snapshot' => 'gpt-image-2.5-flare-2026-09-08',
                    'image_output_price_per_1M' => 30,
                    'image_input_price_per_1M' => 8,
                    'image_cached_input_price_per_1M' => 2,
                    'text_input_price_per_1M' => 5,
                    'text_cached_input_price_per_1M' => 1.25,
                ],
            ],
        ],
        [
            'id' => 349,
            'service' => 'OpenAI',
            'name' => 'GPT Image 2.5 Sunburst',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-image-2.5-sunburst',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.01317,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT Image 2.5 Sunburst - most capable image generation and editing. Same token rates as Flare; pick this when editing precision matters more than latency.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.01317],
                'default_quality' => 'medium',
                'default_size' => '1024x1024',
                'quality_prices' => [
                    'low' => ['1024x1024' => 0.00588, '1024x1536' => 0.00474, '1536x1024' => 0.00474],
                    'medium' => ['1024x1024' => 0.01317, '1024x1536' => 0.01029, '1536x1024' => 0.01029],
                    'high' => ['1024x1024' => 0.05268, '1024x1536' => 0.04116, '1536x1024' => 0.04116],
                    'xhigh' => ['1024x1024' => 0.09366, '1024x1536' => 0.07377, '1536x1024' => 0.07377],
                    'max' => ['1024x1024' => 0.21072, '1024x1536' => 0.16464, '1536x1024' => 0.16464],
                ],
                'params' => ['model' => 'gpt-image-2.5-sunburst'],
                'features' => ['image', 'pic2pic'],
                'meta' => [
                    'api' => 'responses',
                    'snapshot' => 'gpt-image-2.5-sunburst-2026-09-08',
                    'image_output_price_per_1M' => 30,
                    'image_input_price_per_1M' => 8,
                    'image_cached_input_price_per_1M' => 2,
                    'text_input_price_per_1M' => 5,
                    'text_cached_input_price_per_1M' => 1.25,
                ],
            ],
        ],
        // GPT Image 2.6 Flare / Sunburst. OpenAI bills them at the GPT Image 2.5
        // token rates ($5/1M text in, $1.25 cached; $8/1M image in, $2 cached;
        // $30/1M image out; no Batch), verified 2026-11-27 on the model pages
        // (https://developers.openai.com/api/docs/models/gpt-image-2.6-flare,
        // .../gpt-image-2.6-sunburst) and the pricing page. Requests are billed
        // from the tokens OpenAI reports, as for GPT Image 2.5. The per-image
        // prices are only the fallback for an answer without usage; no page
        // gives them for 2.6, so they reuse the GPT Image 2.5 token budgets.
        [
            'id' => 457,
            'service' => 'OpenAI',
            'name' => 'GPT Image 2.6 Flare',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-image-2.6-flare',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.01317,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT Image 2.6 Flare - image generation and editing for fast iteration. Supports pic2pic via the Images and Responses APIs.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.01317],
                'default_quality' => 'medium',
                'default_size' => '1024x1024',
                'quality_prices' => [
                    'low' => ['1024x1024' => 0.00588, '1024x1536' => 0.00474, '1536x1024' => 0.00474],
                    'medium' => ['1024x1024' => 0.01317, '1024x1536' => 0.01029, '1536x1024' => 0.01029],
                    'high' => ['1024x1024' => 0.05268, '1024x1536' => 0.04116, '1536x1024' => 0.04116],
                    'xhigh' => ['1024x1024' => 0.09366, '1024x1536' => 0.07377, '1536x1024' => 0.07377],
                    'max' => ['1024x1024' => 0.21072, '1024x1536' => 0.16464, '1536x1024' => 0.16464],
                ],
                'params' => ['model' => 'gpt-image-2.6-flare'],
                'features' => ['image', 'pic2pic'],
                'meta' => [
                    'api' => 'responses',
                    'image_output_price_per_1M' => 30,
                    'image_input_price_per_1M' => 8,
                    'image_cached_input_price_per_1M' => 2,
                    'text_input_price_per_1M' => 5,
                    'text_cached_input_price_per_1M' => 1.25,
                ],
            ],
        ],
        [
            'id' => 458,
            'service' => 'OpenAI',
            'name' => 'GPT Image 2.6 Sunburst',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-image-2.6-sunburst',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.01317,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT Image 2.6 Sunburst - image generation and editing for detailed visual work. Same token rates as Flare; pick this when detail matters more than latency.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.01317],
                'default_quality' => 'medium',
                'default_size' => '1024x1024',
                'quality_prices' => [
                    'low' => ['1024x1024' => 0.00588, '1024x1536' => 0.00474, '1536x1024' => 0.00474],
                    'medium' => ['1024x1024' => 0.01317, '1024x1536' => 0.01029, '1536x1024' => 0.01029],
                    'high' => ['1024x1024' => 0.05268, '1024x1536' => 0.04116, '1536x1024' => 0.04116],
                    'xhigh' => ['1024x1024' => 0.09366, '1024x1536' => 0.07377, '1536x1024' => 0.07377],
                    'max' => ['1024x1024' => 0.21072, '1024x1536' => 0.16464, '1536x1024' => 0.16464],
                ],
                'params' => ['model' => 'gpt-image-2.6-sunburst'],
                'features' => ['image', 'pic2pic'],
                'meta' => [
                    'api' => 'responses',
                    'image_output_price_per_1M' => 30,
                    'image_input_price_per_1M' => 8,
                    'image_cached_input_price_per_1M' => 2,
                    'text_input_price_per_1M' => 5,
                    'text_cached_input_price_per_1M' => 1.25,
                ],
            ],
        ],
        // ==================== ANTHROPIC MODELS ====================
        // Retired generations (BIDs kept out of the catalog, rows deactivated in
        // existing installs by Version20260727120000): Claude Sonnet 4.5
        // (109/112), Claude Opus 4.6 (160/164), Claude Sonnet 4.6 (161/163) and
        // Claude Opus 4.7 (165/166). Never reuse those BIDs — BMESSAGES still
        // references them.
        [
            'id' => 162,
            'service' => 'Anthropic',
            'name' => 'Claude Haiku 4.5',
            'tag' => 'chat',
            // Retired: replaced by Claude Haiku 5.5. See ModelCatalog::RETIREMENTS[162].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'claude-haiku-4-5-20251001',
            'priceIn' => 1,
            'inUnit' => 'per1M',
            'priceOut' => 5,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Haiku 4.5 - fastest model with near-frontier intelligence. 200K context, 64K output.',
                'max_tokens' => 64000,
                'params' => ['model' => 'claude-haiku-4-5-20251001'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '200000', 'max_output' => '64000'],
            ],
        ],
        [
            'id' => 238,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 4.8',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-4-8',
            'priceIn' => 5,
            'inUnit' => 'per1M',
            'priceOut' => 25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 4.8 - Anthropic\'s most capable model for complex reasoning, long-horizon agentic coding, and high-autonomy work. Adaptive thinking. 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-opus-4-8'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-01-31'],
            ],
        ],
        [
            'id' => 239,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 4.8 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-4-8',
            'priceIn' => 5,
            'inUnit' => 'per1M',
            'priceOut' => 25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 4.8 for image analysis and vision tasks. Most capable Anthropic vision model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-opus-4-8'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            // Snapshot 2026-06-09 (https://platform.claude.com/docs/en/about-claude/models/overview).
            // Claude Fable 5 — Anthropic's most capable widely released model.
            // Generally available on the Claude API since 2026-06-09.
            'id' => 240,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5 - Anthropic\'s most capable widely released model for the most demanding reasoning and long-horizon agentic work. Adaptive thinking (always on). 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-fable-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '1000000', 'max_output' => '128000'],
            ],
        ],
        [
            'id' => 241,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5 for image analysis and vision tasks. Anthropic\'s most capable widely released vision model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-fable-5'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            // Snapshot 2026-06-30 (https://www.anthropic.com/news/claude-sonnet-5).
            // Claude Sonnet 5 — Anthropic's most agentic Sonnet yet; performance
            // close to Opus 4.8 at a lower price. Uses adaptive thinking and
            // effort levels, and (like Opus 4.7+) no longer accepts `temperature`.
            // Pricing $2/$10 per 1M is now permanent (Anthropic cancelled the
            // 2026-09-01 increase to $3/$15 on 2026-08-12).
            'id' => 249,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5 - Anthropic\'s most agentic Sonnet model. Plans, uses tools (browsers, terminals) and runs autonomously with performance close to Opus 4.8 at a lower price. Adaptive thinking. 1M context, 64K max output.',
                'max_tokens' => 64000,
                'params' => ['model' => 'claude-sonnet-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '64000'],
            ],
        ],
        [
            'id' => 250,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5 for image analysis and vision tasks. Agentic Sonnet-tier vision with near-Opus capability.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-sonnet-5'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            // Snapshot 2026-07-27 (https://platform.claude.com/docs/en/about-claude/models/overview).
            // Claude Opus 5 — Anthropic's recommended starting point for complex
            // agentic coding and enterprise work. Adaptive thinking, `effort`
            // defaults to high on the API, and (like Opus 4.7+) no `temperature`.
            'id' => 257,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5',
            'priceIn' => 5,
            'inUnit' => 'per1M',
            'priceOut' => 25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5 - Anthropic\'s model for complex agentic coding and enterprise work. Adaptive thinking. 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-opus-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-05-31'],
            ],
        ],
        [
            'id' => 258,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5',
            'priceIn' => 5,
            'inUnit' => 'per1M',
            'priceOut' => 25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5 for image analysis and vision tasks. Most capable Anthropic vision model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-opus-5'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            // Snapshot 2026-09-24 (https://platform.claude.com/docs/en/models/opus-5-5/overview
            // and https://platform.claude.com/docs/en/about-claude/pricing).
            // Claude Opus 5.5 — released 2026-09-22. Successor-tier to Opus 5
            // for long-running agentic coding and knowledge work. Adaptive
            // thinking always on (cannot be disabled), `effort` defaults to
            // medium, no `temperature`. Cache reads are 0.05x base input
            // ($0.20/1M), NOT the Anthropic-wide 0.1x — overridden below via
            // `cache_read_price_per_1M`. Rejects forced tool_choice
            // ({"type": "any"} / {"type": "tool", ...}) like Fable 5.1 —
            // see AnthropicProvider / StructuredOutputCapability.
            'id' => 373,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5.5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5-5',
            'priceIn' => 4,
            'inUnit' => 'per1M',
            'priceOut' => 20,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5.5 - Anthropic\'s model for long-running agentic coding and knowledge work. Adaptive thinking (always on). 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-opus-5-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-06-30'],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            'id' => 374,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5.5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5-5',
            'priceIn' => 4,
            'inUnit' => 'per1M',
            'priceOut' => 20,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5.5 for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-opus-5-5'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            // Snapshot 2026-09-29 (https://platform.claude.com/docs/en/models/sonnet-5-5/overview
            // and https://platform.claude.com/docs/en/models/sonnet-5-5/migration-guide).
            // Claude Sonnet 5.5 — released 2026-09-28. Faster, lower-cost
            // complement to Opus 5.5 for everyday tasks. Same $2/$10 rate as
            // Sonnet 5. Cache reads are 0.05x base input ($0.10/1M), NOT the
            // Anthropic-wide 0.1x — overridden below via
            // `cache_read_price_per_1M` (pricing page, verified 2026-10-08:
            // https://platform.claude.com/docs/en/about-claude/pricing).
            // Adaptive thinking is on when the field is omitted; the lowest
            // setting is thinking.type between_tools (low/medium/high only).
            // Effort also accepts xhigh and max. No temperature. Rejects forced
            // tool_choice — see AnthropicProvider / StructuredOutputCapability.
            'id' => 379,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5.5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5-5',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5.5 - faster Sonnet for everyday tasks, bug fixes, and polished documents. Adaptive thinking. 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-sonnet-5-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-06-30', 'reasoning_effort_default' => 'high'],
                'cache_read_price_per_1M' => 0.10,
            ],
        ],
        [
            'id' => 380,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5.5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5-5',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5.5 for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-sonnet-5-5'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.10,
            ],
        ],
        [
            // Snapshot 2026-12-22 (https://platform.claude.com/docs/en/models/opus-5-6/overview).
            // Claude Opus 5.6 — released 2026-12-21, same $4/$20 rate as Opus
            // 5.5. Cache reads are 0.05x base input ($0.20/1M), NOT the
            // Anthropic-wide 0.1x — overridden below. Adaptive thinking cannot
            // be turned off, effort is low..max and defaults to medium. Rejects
            // sampling parameters and forced tool_choice, and needs 30-day data
            // retention (400 under zero retention).
            'id' => 479,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5.6',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5-6',
            'priceIn' => 4,
            'inUnit' => 'per1M',
            'priceOut' => 20,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5.6 - Anthropic\'s model for long-running agentic coding and knowledge work. Adaptive thinking (always on). 1M context, 128K max output. Anthropic keeps prompts for 30 days. A workspace that stores nothing cannot use this model.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-opus-5-6'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-10-31', 'reasoning_effort_default' => 'medium'],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            'id' => 480,
            'service' => 'Anthropic',
            'name' => 'Claude Opus 5.6 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-opus-5-6',
            'priceIn' => 4,
            'inUnit' => 'per1M',
            'priceOut' => 20,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Opus 5.6 for image analysis and vision tasks. Anthropic keeps prompts for 30 days. A workspace that stores nothing cannot use this model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-opus-5-6'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            // Snapshot 2026-12-22 (https://platform.claude.com/docs/en/models/sonnet-5-6/overview).
            // Claude Sonnet 5.6 — released 2026-12-21, same $2/$10 rate as
            // Sonnet 5.5. Cache reads are 0.05x base input ($0.10/1M), NOT the
            // Anthropic-wide 0.1x — overridden below. Adaptive thinking cannot
            // be turned off: unlike Sonnet 5.5, `between_tools` is a 400.
            // Effort is low..max and defaults to medium. Rejects sampling
            // parameters and forced tool_choice.
            'id' => 481,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5.6',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5-6',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5.6 - fast Sonnet for well-scoped coding, data analysis, and content. Adaptive thinking (always on). 1M context, 128K max output.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-sonnet-5-6'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-10-31', 'reasoning_effort_default' => 'medium'],
                'cache_read_price_per_1M' => 0.10,
            ],
        ],
        [
            'id' => 482,
            'service' => 'Anthropic',
            'name' => 'Claude Sonnet 5.6 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-sonnet-5-6',
            'priceIn' => 2,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Sonnet 5.6 for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-sonnet-5-6'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.10,
            ],
        ],
        [
            // Snapshot 2026-05-27 (https://platform.claude.com/docs/en/about-claude/models/overview).
            'id' => 235,
            'service' => 'Anthropic',
            'name' => 'Claude Haiku 4.5 (Vision)',
            'tag' => 'pic2text',
            // Retired: replaced by Claude Haiku 5.5. See ModelCatalog::RETIREMENTS[235].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'claude-haiku-4-5-20251001',
            'priceIn' => 1,
            'inUnit' => 'per1M',
            'priceOut' => 5,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Haiku 4.5 for image analysis and vision tasks. Fastest Anthropic vision tier with near-frontier intelligence.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-haiku-4-5-20251001'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true, 'context_window' => '200000'],
            ],
        ],
        // ==================== GOOGLE MODELS ====================
        [
            'id' => 37,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Flash TTS',
            'tag' => 'text2sound',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[37].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash-preview-tts',
            'priceIn' => 0.000022,
            'inUnit' => 'perChar',
            'priceOut' => 0,
            'outUnit' => 'perChar',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                // Google bills TTS by audio-output tokens ($10/1M audio tokens,
                // 32 tokens/sec). The TTS path meters INPUT characters, so we
                // convert to a per-character rate: ~32 audio tok/sec ÷ ~15
                // chars/sec of speech × $10/1M ≈ $0.000022/char (~$22/1M chars).
                // A per_token model bills $0 here (no audio token usage captured).
                'description' => 'Google Gemini 2.5 Flash Preview TTS (native speech generation)',
                'pricing_mode' => 'per_character',
                'mode_prices' => ['input_cost_per_character' => 0.000022],
                'params' => ['model' => 'gemini-2.5-flash-preview-tts', 'voice' => 'Kore'],
                'features' => ['tts', 'audio'],
            ],
        ],
        [
            'id' => 45,
            'service' => 'Google',
            'name' => 'Veo 3.1 Standard',
            'tag' => 'text2vid',
            // Shut down 2026-10-22. See ModelCatalog::RETIREMENTS[45].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'veo-3.1-generate-preview',
            'priceIn' => 0,
            'inUnit' => '-',
            // priceOut = headline / fallback per-second rate. Resolution-specific
            // prices in json.resolution_prices override priceOut at billing time
            // (see CostCalculationService::lookupResolutionPrice). The headline
            // matches the cheapest supported tier so list views show the
            // best-case price; actual cost depends on default_resolution.
            'priceOut' => 0.40,
            'outUnit' => 'persec',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Veo 3.1 Standard - highest-quality 4/6/8 second videos with audio. 720p/1080p: $0.40/sec, 4K: $0.60/sec.',
                'params' => ['model' => 'veo-3.1-generate-preview'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['720p', '1080p', '4K'],
                'default_resolution' => '1080p',
                'resolution_prices' => [
                    '720p' => 0.40,
                    '1080p' => 0.40,
                    '4K' => 0.60,
                ],
            ],
        ],
        [
            'id' => 195,
            'service' => 'Google',
            'name' => 'Veo 3.1 Fast',
            'tag' => 'text2vid',
            // Shut down 2026-10-22. See ModelCatalog::RETIREMENTS[195].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'veo-3.1-fast-generate-preview',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.10,
            'outUnit' => 'persec',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Veo 3.1 Fast - quicker generations with audio. 720p: $0.10/sec, 1080p: $0.12/sec, 4K: $0.30/sec.',
                'params' => ['model' => 'veo-3.1-fast-generate-preview'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['720p', '1080p', '4K'],
                'default_resolution' => '1080p',
                'resolution_prices' => [
                    '720p' => 0.10,
                    '1080p' => 0.12,
                    '4K' => 0.30,
                ],
            ],
        ],
        [
            'id' => 196,
            'service' => 'Google',
            'name' => 'Veo 3.1 Lite',
            'tag' => 'text2vid',
            // Shut down 2026-10-22. See ModelCatalog::RETIREMENTS[196].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'veo-3.1-lite-generate-preview',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.05,
            'outUnit' => 'persec',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Google Veo 3.1 Lite - cheapest tier with audio. 720p: $0.05/sec, 1080p: $0.08/sec. 4K not supported.',
                'params' => ['model' => 'veo-3.1-lite-generate-preview'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '1080p',
                'resolution_prices' => [
                    '720p' => 0.05,
                    '1080p' => 0.08,
                ],
            ],
        ],
        [
            'id' => 61,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Pro',
            'tag' => 'chat',
            // Retired: Google redirects this id to gemini-3.8-flash on 2026-12-01.
            // See ModelCatalog::RETIREMENTS[61].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-pro',
            'priceIn' => 1.25,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google\'s Answer to the other LLM models',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-2.5-pro'],
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
                'features' => ['tool_use'],
                'cache_read_price_per_1M' => 0.125,
            ],
        ],
        [
            'id' => 65,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Pro (Vision)',
            'tag' => 'pic2text',
            // Retired with BID 61. See ModelCatalog::RETIREMENTS[65].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-pro',
            'priceIn' => 1.25,
            'inUnit' => 'per1M',
            'priceOut' => 10,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google\'s Powerhouse can also process images, not just text',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-2.5-pro'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.125,
            ],
        ],
        [
            'id' => 115,
            'service' => 'Google',
            'name' => 'Imagen 4.0',
            'tag' => 'text2pic',
            // Retired: Google shut down the Imagen 4 endpoints on 2026-08-17.
            // See ModelCatalog::RETIREMENTS[115].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'imagen-4.0-generate-001',
            // Imagen 4.0 is a flat per-image-fee model in production
            // ($0.04/image standard quality). Mirrors live BMODELS BID 115:
            // priceIn=0 (no input cost), priceOut=0.04 in `perImage` units.
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.04,
            'outUnit' => 'perImage',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Imagen 4.0 image generation',
                'pricing_mode' => 'per_image',
                'mode_prices' => [
                    'output_cost_per_image' => 0.04,
                ],
                'params' => ['model' => 'imagen-4.0-generate-001'],
                'features' => ['image'],
            ],
        ],
        [
            'id' => 118,
            'service' => 'Google',
            'name' => 'Nano Banana (Flash Image)',
            'tag' => 'text2pic',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[118].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash-image',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.039,
            'outUnit' => 'perImage',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                // Google bills image output at $30/1M image tokens; a 1024px
                // image consumes 1290 tokens = $0.039/image (per
                // ai.google.dev/gemini-api/docs/pricing). We never capture the
                // image token usage from the provider, so bill per_image like
                // the other Google image models instead of falling through to
                // the per-token path with zero billed tokens ($0/image).
                'description' => 'Google Nano Banana gemini-2.5-flash-image',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.039],
                'params' => ['model' => 'gemini-2.5-flash-image'],
                'features' => ['image', 'pic2pic'],
            ],
        ],
        [
            'id' => 190,
            'service' => 'Google',
            'name' => 'Nano Banana 2 (3.1 Flash Image)',
            'tag' => 'text2pic',
            // Retired: Google shut the preview id down on 2026-06-25.
            // See ModelCatalog::RETIREMENTS[190]. Stable id is BID 371.
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.1-flash-image-preview',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.067,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana 2 - advanced image generation and editing. Up to 4K, 14 reference images, Google Search grounding.',
                // Google bills image output at $60/1M image tokens; a 1K
                // (1024px) image consumes 1120 tokens = $0.067/image (standard
                // tier, per ai.google.dev/gemini-api/docs/pricing). Billed
                // per_image like the other Google image models so the IMAGES
                // BUSELOG row carries the real cost.
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.067],
                'params' => ['model' => 'gemini-3.1-flash-image-preview'],
                'features' => ['image', 'pic2pic'],
                'meta' => ['max_reference_images' => 14],
            ],
        ],
        [
            'id' => 371,
            'service' => 'Google',
            'name' => 'Nano Banana 2',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.1-flash-image',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.067,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana 2 (gemini-3.1-flash-image) - image generation and editing. 1K image is $0.067. Successor to the shut-down preview id.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.067],
                'params' => ['model' => 'gemini-3.1-flash-image'],
                'features' => ['image', 'pic2pic'],
                'meta' => ['max_reference_images' => 14],
            ],
        ],
        [
            'id' => 372,
            'service' => 'Google',
            'name' => 'Nano Banana Pro',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3-pro-image',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.134,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana Pro (gemini-3-pro-image) - higher-fidelity image generation and editing. 1K and 2K images are $0.134; 4K is $0.24.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.134],
                'params' => ['model' => 'gemini-3-pro-image'],
                'features' => ['image', 'pic2pic', 'text_rendering'],
                'meta' => ['max_reference_images' => 14],
            ],
        ],
        [
            'id' => 450,
            'service' => 'Google',
            'name' => 'Nano Banana 2.1',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-nano-banana-2.1',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.0336,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana 2.1 (gemini-nano-banana-2.1) - newest Gemini image model for generation and editing, with enhanced text rendering. 1K image is $0.0336; 2K $0.0504; 4K $0.113.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.0336],
                'params' => ['model' => 'gemini-nano-banana-2.1'],
                'features' => ['image', 'pic2pic', 'text_rendering'],
                'meta' => ['max_reference_images' => 14],
            ],
        ],
        [
            'id' => 460,
            'service' => 'Google',
            'name' => 'Nano Banana 3',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-nano-banana-3',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.0336,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana 3 (gemini-nano-banana-3) - current Gemini image model for generation and editing, with enhanced text rendering and transparent PNG output. 1K image is $0.0336; 2K $0.0504; 4K $0.113; 8K $0.3402.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.0336],
                'params' => ['model' => 'gemini-nano-banana-3'],
                'features' => ['image', 'pic2pic', 'text_rendering'],
                'meta' => ['max_reference_images' => 14],
            ],
        ],
        [
            // Retired: Google redirects this id to gemini-3.5-flash-lite on
            // 2026-12-01. See ModelCatalog::RETIREMENTS[170]. A chat that
            // still points here follows that successor.
            'id' => 170,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Flash',
            'tag' => 'chat',
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash',
            'priceIn' => 0.30,
            'inUnit' => 'per1M',
            'priceOut' => 2.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 2.5 Flash - best price-performance model, 1M token context, reasoning, vision, audio.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-2.5-flash'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.03,
                'meta' => ['context_window' => '1000000', 'max_output' => '65536'],
            ],
        ],
        [
            // Retired with BID 170. See ModelCatalog::RETIREMENTS[171].
            'id' => 171,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash',
            'priceIn' => 0.30,
            'inUnit' => 'per1M',
            'priceOut' => 2.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 2.5 Flash for image analysis and vision tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-2.5-flash'],
                'features' => ['vision'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.03,
            ],
        ],
        [
            'id' => 185,
            'service' => 'Google',
            'name' => 'Gemini 3.1 Pro',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[185].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.1-pro-preview',
            'priceIn' => 2.0,
            'inUnit' => 'per1M',
            'priceOut' => 12,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.1 Pro - most advanced reasoning model, 1M token context, tops 13 of 16 industry benchmarks. Excels at agentic workflows and software engineering.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.1-pro-preview'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 186,
            'service' => 'Google',
            'name' => 'Gemini 3.1 Pro (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[186].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.1-pro-preview',
            'priceIn' => 2.0,
            'inUnit' => 'per1M',
            'priceOut' => 12,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.1 Pro for image analysis, video understanding, and multimodal tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.1-pro-preview'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 191,
            'service' => 'Google',
            'name' => 'Gemini 3.1 Flash-Lite',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[191].
            'selectable' => 0,
            'active' => 0,
            // Google retired the `-preview` alias once 3.1 Flash-Lite went GA;
            // calling it now returns HTTP 404 "no longer available". Use the
            // stable id so the chat dropdown actually round-trips.
            'providerId' => 'gemini-3.1-flash-lite',
            'priceIn' => 0.25,
            'inUnit' => 'per1M',
            'priceOut' => 1.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.1 Flash-Lite - most cost-efficient model, optimized for high-volume agentic tasks, translation, and data processing. 1M token context, multimodal input.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.1-flash-lite'],
                'features' => ['vision', 'audio', 'tool_use'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.025,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 192,
            'service' => 'Google',
            'name' => 'Gemini 3.1 Flash-Lite (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[192].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.1-flash-lite',
            'priceIn' => 0.25,
            'inUnit' => 'per1M',
            'priceOut' => 1.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.1 Flash-Lite for image analysis and vision tasks. Cost-efficient multimodal model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.1-flash-lite'],
                'features' => ['vision'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.025,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        // ----------------------------------------------------------------
        // Google Gemini 3 Flash family + new image / TTS / Imagen variants
        // surfaced on https://ai.google.dev/gemini-api/docs/models (snapshot
        // 2026-05-19). 3.5 Flash itself gets a dedicated pair at BID 237
        // (chat) + BID 223 (vision) so existing BID 170 / 171 references
        // keep resolving to 2.5 Flash. Prices are tier-baselined against
        // existing siblings; `SyncModelPricesCommand` will normalise them
        // against the live Google price endpoint at next run.
        // ----------------------------------------------------------------
        [
            // 3.5 Flash chat — opt-in upgrade over BID 170 (2.5 Flash). Higher
            // price tier ($1.50/$9.00 vs $0.30/$2.50) but beats 3.1 Pro on
            // coding and agentic benchmarks. Chosen by user via model picker.
            'id' => 237,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Flash',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[237].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.5-flash',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 9.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Flash - flagship Flash chat tier with 1M token context, reasoning, vision, audio. Opt-in successor to Gemini 2.5 Flash (BID 170).',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.5-flash'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['context_window' => '1000000', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 223,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Flash (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[223].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.5-flash',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 9.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Flash for image analysis, video understanding, and multimodal tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.5-flash'],
                'features' => ['vision'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 224,
            'service' => 'Google',
            'name' => 'Gemini 3 Flash',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[224].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3-flash-preview',
            'priceIn' => 0.50,
            'inUnit' => 'per1M',
            'priceOut' => 3.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3 Flash (preview) - frontier-level performance at a fraction of the cost of larger models. 1M token context, reasoning, vision, audio.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3-flash-preview'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.05,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 225,
            'service' => 'Google',
            'name' => 'Gemini 3 Flash (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[225].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3-flash-preview',
            'priceIn' => 0.50,
            'inUnit' => 'per1M',
            'priceOut' => 3.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3 Flash for image analysis and vision tasks (preview).',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3-flash-preview'],
                'features' => ['vision'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.05,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 226,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Flash-Lite',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[226].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash-lite',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.40,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 2.5 Flash-Lite - fastest and cheapest multimodal model in the 2.5 family. Good for high-volume agentic / classification tasks.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-2.5-flash-lite'],
                'features' => ['vision', 'audio', 'tool_use'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.01,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 227,
            'service' => 'Google',
            'name' => 'Gemini 2.5 Flash-Lite (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[227].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-2.5-flash-lite',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.40,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 2.5 Flash-Lite for image analysis - cheapest multimodal option in the 2.5 family.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-2.5-flash-lite'],
                'features' => ['vision'],
                // Context caching (text/image/video), Standard paid tier —
                // https://ai.google.dev/gemini-api/docs/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.01,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 228,
            'service' => 'Google',
            'name' => 'Nano Banana Pro',
            'tag' => 'text2pic',
            // Retired: the preview nickname is not the stable API id.
            // See ModelCatalog::RETIREMENTS[228]. Stable id is BID 372.
            'selectable' => 0,
            'active' => 0,
            // Gemini-native image model — GoogleProvider routes anything
            // matching /^gemini-.*-image/ via generateImageWithGemini(); for
            // nano-banana-pro-preview the routing lookup uses the catalog's
            // json.api override below.
            'providerId' => 'nano-banana-pro-preview',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.08,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana Pro - professional design engine with a reasoning core for 4K studio-quality visuals, complex layouts, and precise text rendering.',
                'pricing_mode' => 'per_image',
                'mode_prices' => [
                    'output_cost_per_image' => 0.08,
                ],
                'api' => 'gemini_native',
                'params' => ['model' => 'nano-banana-pro-preview'],
                'features' => ['image', 'pic2pic', 'text_rendering'],
            ],
        ],
        [
            'id' => 229,
            'service' => 'Google',
            'name' => 'Gemini 3.1 Flash TTS',
            'tag' => 'text2sound',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[229].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.1-flash-tts-preview',
            'priceIn' => 0.0000336,
            'inUnit' => 'perChar',
            'priceOut' => 0,
            'outUnit' => 'perChar',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                // Google bills TTS by audio-output tokens ($20/1M audio tokens,
                // 25 tokens/sec). The TTS path meters INPUT characters, so we
                // convert to a per-character rate: ~25 audio tok/sec ÷ ~15
                // chars/sec of speech × $20/1M ≈ $0.0000336/char (~$33.6/1M chars).
                // A per_token model bills $0 here (no audio token usage captured).
                'description' => 'Google Gemini 3.1 Flash TTS (preview) - powerful low-latency speech generation with expressive audio tags and natural prosody.',
                'pricing_mode' => 'per_character',
                'mode_prices' => ['input_cost_per_character' => 0.0000336],
                'params' => ['model' => 'gemini-3.1-flash-tts-preview', 'voice' => 'Kore'],
                'features' => ['tts', 'audio'],
            ],
        ],
        [
            'id' => 451,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Flash TTS',
            'tag' => 'text2sound',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-flash-tts',
            'priceIn' => 0.50,
            'inUnit' => 'per1M',
            'priceOut' => 9.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                // Google bills TTS by token: $0.50/1M text input tokens and
                // $9/1M audio output tokens through 2026-12-31, $1.00 and $18
                // from 2027-01-01 (ScheduledPriceSteps). Audio counts 25 tokens
                // for each second of speech (https://aistudio.google.com/docs/pricing,
                // read 2026-12-24). Each call is billed from the tokens Google
                // reports in `usageMetadata` (SpeechTokenUsage). An answer
                // without usage is billed from the length of its audio at
                // `audio_tokens_per_second`, a call without an answer from an
                // estimate of its text: never at zero, never by the character.
                'description' => 'Google Gemini 3.8 Flash TTS - flagship speech generation in 130 languages with 30 prebuilt voices, expressive audio tags and natural prosody.',
                'params' => ['model' => 'gemini-3.8-flash-tts', 'voice' => 'Kore'],
                'features' => ['tts', 'audio'],
                'audio_tokens_per_second' => 25,
            ],
        ],
        [
            'id' => 452,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Flash-Lite TTS',
            'tag' => 'text2sound',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-flash-lite-tts',
            'priceIn' => 0.50,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                // Google bills TTS by token: $0.50/1M text input tokens and
                // $6/1M audio output tokens through 2026-12-31, $1.00 and $12
                // from 2027-01-01 (ScheduledPriceSteps), 25 audio tokens for
                // each second of speech (https://aistudio.google.com/docs/pricing,
                // read 2026-12-24). Billed like 3.8 Flash TTS above: from the
                // tokens of each answer (SpeechTokenUsage).
                'description' => 'Google Gemini 3.8 Flash-Lite TTS - cost-efficient speech generation in 101 languages with the same voices and API as 3.8 Flash TTS.',
                'params' => ['model' => 'gemini-3.8-flash-lite-tts', 'voice' => 'Kore'],
                'features' => ['tts', 'audio'],
                'audio_tokens_per_second' => 25,
            ],
        ],
        [
            'id' => 230,
            'service' => 'Google',
            'name' => 'Imagen 4.0 Fast',
            'tag' => 'text2pic',
            // Retired: Google shut down the Imagen 4 endpoints on 2026-08-17.
            // See ModelCatalog::RETIREMENTS[230].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'imagen-4.0-fast-generate-001',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.02,
            'outUnit' => 'perImage',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Imagen 4.0 Fast - quicker, cheaper Imagen 4 tier optimised for high-volume image generation.',
                'pricing_mode' => 'per_image',
                'mode_prices' => [
                    'output_cost_per_image' => 0.02,
                ],
                'params' => ['model' => 'imagen-4.0-fast-generate-001'],
                'features' => ['image'],
            ],
        ],
        [
            'id' => 231,
            'service' => 'Google',
            'name' => 'Imagen 4.0 Ultra',
            'tag' => 'text2pic',
            // Retired: Google shut down the Imagen 4 endpoints on 2026-08-17.
            // See ModelCatalog::RETIREMENTS[231].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'imagen-4.0-ultra-generate-001',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.06,
            'outUnit' => 'perImage',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Imagen 4.0 Ultra - top-quality Imagen 4 tier with exceptional clarity up to 2K resolution.',
                'pricing_mode' => 'per_image',
                'mode_prices' => [
                    'output_cost_per_image' => 0.06,
                ],
                'params' => ['model' => 'imagen-4.0-ultra-generate-001'],
                'features' => ['image'],
            ],
        ],
        // ----------------------------------------------------------------
        // Gemini 4 Argon. Developer guide 2026-10-13, model id gemini-4-argon.
        // Retired 2026-12-03: Google routes it to Gemini 4 Carbon from
        // 2026-12-15 (RETIREMENTS[400] / [401]).
        // Standard price since 2026-12-01: $4 input / $20 output per 1M, cached
        // input $0.20, one rate for the whole 1M window. The intro price step
        // left ScheduledPriceSteps with the retirement.
        // ----------------------------------------------------------------
        [
            'id' => 400,
            'service' => 'Google',
            'name' => 'Gemini 4 Argon',
            'tag' => 'chat',
            // Retired: Google routes it to Gemini 4 Carbon. See ModelCatalog::RETIREMENTS[400].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-4-argon',
            'priceIn' => 4.0,
            'inUnit' => 'per1M',
            'priceOut' => 20.0,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Argon - frontier model for long-horizon engineering, enterprise knowledge work, and security remediation. 1M token context, thinking levels low, medium (default), and high. $4 input / $20 output per 1M tokens, cached input $0.20. Retired: Google routes it to Gemini 4 Carbon from 2026-12-15.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-4-argon'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536', 'reasoning_effort_default' => 'medium'],
            ],
        ],
        [
            'id' => 401,
            'service' => 'Google',
            'name' => 'Gemini 4 Argon (Vision)',
            'tag' => 'pic2text',
            // Retired: Google routes it to Gemini 4 Carbon. See ModelCatalog::RETIREMENTS[401].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-4-argon',
            'priceIn' => 4.0,
            'inUnit' => 'per1M',
            'priceOut' => 20.0,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Argon for image analysis, video understanding, and multimodal tasks. $4 input / $20 output per 1M tokens (cached input $0.20). Retired: Google routes it to Gemini 4 Carbon from 2026-12-15.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-4-argon'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        // ----------------------------------------------------------------
        // Gemini 4 Carbon. Model card 2026-11-10, id gemini-4-carbon.
        // Standard price since 2026-12-01, read 2026-12-22
        // (https://ai.google.dev/gemini-api/docs/pricing): $4 input / $20
        // output per 1M, cached input $0.20, one rate for the whole 1M window.
        // The intro price through 2026-11-30 was half of it. Paid tier only.
        // The public id is the only one offered — permissive cyber variants
        // are not catalogued.
        // ----------------------------------------------------------------
        [
            'id' => 433,
            'service' => 'Google',
            'name' => 'Gemini 4 Carbon',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-carbon',
            'priceIn' => 4.0,
            'inUnit' => 'per1M',
            'priceOut' => 20.0,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Carbon - flagship reasoning model for complex multi-step coding, scientific analysis, and long agent workflows. 1M token context, thinking levels low, medium (default), and high. $4 input / $20 output per 1M tokens; cached input is 95% off ($0.20). Requires a paid Google AI API tier (no free tier); deeper reasoning uses more output tokens than Argon.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-4-carbon'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536', 'reasoning_effort_default' => 'medium'],
            ],
        ],
        [
            'id' => 434,
            'service' => 'Google',
            'name' => 'Gemini 4 Carbon (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-carbon',
            'priceIn' => 4.0,
            'inUnit' => 'per1M',
            'priceOut' => 20.0,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Carbon for image, video, audio, PDF, and Office document understanding. $4 input / $20 output per 1M tokens (cached input $0.20). Requires a paid Google AI API tier (no free tier).',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-4-carbon'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        // ----------------------------------------------------------------
        // Gemini 4 Hydrogen. What's new page read 2026-11-13, id
        // gemini-4-hydrogen.
        // https://aistudio.google.com/docs/whats-new-gemini-4-hydrogen
        // Flat paid price for the whole 1M window: $1.50 input / $7.50 output
        // per 1M. Implicit cache hits (from 4,096 tokens) are 95% off ($0.075).
        // There is no explicit cache API. Thinking levels are low, medium,
        // high (default), and xhigh. Free and paid tiers. The public id is the
        // only one offered — permissive cyber variants are not catalogued.
        // ----------------------------------------------------------------
        [
            'id' => 435,
            'service' => 'Google',
            'name' => 'Gemini 4 Hydrogen',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-hydrogen',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 7.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Hydrogen - fast model for everyday coding, agentic workflows, and multimodal work. 1M token context shared by input, thinking, and output. Thinking levels low, medium, high (default), and xhigh. $1.50 input / $7.50 output per 1M tokens. Implicit cached input is 95% off ($0.075). Available on the free and paid Gemini API tiers.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-4-hydrogen'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536', 'reasoning_effort_default' => 'high'],
            ],
        ],
        [
            'id' => 436,
            'service' => 'Google',
            'name' => 'Gemini 4 Hydrogen (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-hydrogen',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 7.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Hydrogen for image, video, audio, and PDF understanding. $1.50 input / $7.50 output per 1M tokens (cached input $0.075). Available on the free and paid Gemini API tiers.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-4-hydrogen'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        // ----------------------------------------------------------------
        // Gemini 4 Neon. Model card, pricing, and what's new pages read
        // 2026-11-23, stable id gemini-4-neon.
        // https://aistudio.google.com/docs/models/gemini-4-neon
        // https://aistudio.google.com/docs/whats-new-gemini-4-neon
        // Flat standard paid price for the whole 1M window: $3 input / $15
        // output per 1M (output includes thinking). Implicit cache hits (from
        // 4,096 tokens) are 95% off ($0.15). There is no explicit cache API.
        // Thinking levels are low, medium, high (default), and xhigh. Paid
        // tier only (no free tier). The public id is the only one offered.
        // ----------------------------------------------------------------
        [
            'id' => 446,
            'service' => 'Google',
            'name' => 'Gemini 4 Neon',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-neon',
            'priceIn' => 3.00,
            'inUnit' => 'per1M',
            'priceOut' => 15.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Neon - frontier model for complex reasoning, coding, agentic workflows, and multimodal work. 1M token context shared by input, thinking, and output. Thinking levels low, medium, high (default), and xhigh. $3 input / $15 output per 1M tokens. Implicit cached input is 95% off ($0.15). Requires a paid Google AI API tier (no free tier).',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-4-neon'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536', 'reasoning_effort_default' => 'high'],
            ],
        ],
        [
            'id' => 447,
            'service' => 'Google',
            'name' => 'Gemini 4 Neon (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-4-neon',
            'priceIn' => 3.00,
            'inUnit' => 'per1M',
            'priceOut' => 15.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 4 Neon for image, video, audio, and PDF understanding. $3 input / $15 output per 1M tokens (cached input $0.15). Requires a paid Google AI API tier (no free tier).',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-4-neon'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        // ----------------------------------------------------------------
        // Google Gemini 3.6 / 3.7 / 3.8 Flash + 3.5 Flash-Lite + Omni video
        // + Nano Banana 2 Lite + Gemini 3.5 Transcribe.
        // Live-probed against generativelanguage.googleapis.com/v1beta on
        // 2026-09-11: GET /models/{id} 200 and generateContent returned
        // matching modelVersion for every chat id below. Omni rejected
        // generateContent / predictLongRunning and only accepted
        // POST /v1beta/interactions. Prices from
        // https://ai.google.dev/gemini-api/docs/pricing (2026-09-11):
        // 3.6/3.7/3.8 Flash are promotional $0.75/$3.75 (cache $0.075)
        // through 2026-12-31, then $1.50/$7.50. The 3.6 and 3.8 rows author
        // the promotional price; ScheduledPriceSteps switches it on the date.
        // ----------------------------------------------------------------
        [
            'id' => 350,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.8 Flash - most intelligent Flash workhorse for long-horizon coding, autonomous agents, and complex enterprise workflows. 1M token context. Promotional $0.75/$3.75 through 2026-12-31.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.8-flash'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['family' => 'google', 'jurisdiction' => 'US', 'context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 351,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.8 Flash for image analysis, video understanding, and multimodal tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.8-flash'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 352,
            'service' => 'Google',
            'name' => 'Gemini 3.7 Flash',
            'tag' => 'chat',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[352].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.7-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.7 Flash - everyday driver for coding, agentic tool use, and reliable multi-step execution. 1M token context. Promotional $0.75/$3.75 through 2026-12-31.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.7-flash'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 353,
            'service' => 'Google',
            'name' => 'Gemini 3.7 Flash (Vision)',
            'tag' => 'pic2text',
            // Retired 2026-11-27. See ModelCatalog::RETIREMENTS[353].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gemini-3.7-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.7 Flash for image analysis, video understanding, and multimodal tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.7-flash'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 354,
            'service' => 'Google',
            'name' => 'Gemini 3.6 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.6-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.6 Flash - previous-generation Flash balancing speed and multimodal capabilities for general agentic and everyday tasks. 1M token context. Promotional $0.75/$3.75 through 2026-12-31.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.6-flash'],
                'features' => ['reasoning', 'vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 355,
            'service' => 'Google',
            'name' => 'Gemini 3.6 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.6-flash',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.75,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.6 Flash for image analysis, video understanding, and multimodal tasks.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.6-flash'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.075,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 356,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Flash-Lite',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.5-flash-lite',
            'priceIn' => 0.30,
            'inUnit' => 'per1M',
            'priceOut' => 2.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Flash-Lite - fastest, most cost-effective 3.5 model for high-throughput agentic tasks, translation, and data processing. 1M token context.',
                'max_tokens' => 65536,
                'params' => ['model' => 'gemini-3.5-flash-lite'],
                'features' => ['vision', 'audio', 'tool_use'],
                'cache_read_price_per_1M' => 0.03,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536'],
            ],
        ],
        [
            'id' => 357,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Flash-Lite (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.5-flash-lite',
            'priceIn' => 0.30,
            'inUnit' => 'per1M',
            'priceOut' => 2.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Flash-Lite for image analysis and vision tasks. Cost-efficient multimodal model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemini-3.5-flash-lite'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.03,
                'meta' => ['supports_images' => true, 'supports_video' => true],
            ],
        ],
        [
            'id' => 358,
            'service' => 'Google',
            'name' => 'Nano Banana 2 Lite',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.1-flash-lite-image',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.0336,
            'outUnit' => 'perImage',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Google Nano Banana 2 Lite - ultra-low latency, cost-effective image generation and editing. $30/1M image tokens; a 1K image is 1120 tokens = $0.0336/image.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.0336],
                'params' => ['model' => 'gemini-3.1-flash-lite-image'],
                'features' => ['image', 'pic2pic'],
            ],
        ],
        [
            'id' => 359,
            'service' => 'Google',
            'name' => 'Gemini Omni 1.2 Flash',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-omni-1.2-flash',
            'priceIn' => 0,
            'inUnit' => '-',
            // Google bills Omni 1.2 video at $12/1M output tokens, 5792 tokens
            // per second of 720p ≈ $0.07/sec. 720p is the default tier.
            'priceOut' => 0.07,
            'outUnit' => 'persec',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini Omni 1.2 Flash - video generation and conversational editing with native audio via the Interactions API. Replaces Veo 3.1 preview. 720p: $0.07/sec. 3-15 second clips.',
                'params' => ['model' => 'gemini-omni-1.2-flash'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['720p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '720p' => 0.07,
                ],
                'default_duration' => 8,
                'max_duration' => 10,
                'features' => ['audio'],
            ],
        ],
        [
            'id' => 360,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Transcribe',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.5-transcribe',
            // Google bills the audio and the transcript: $2.00 / 1M audio
            // tokens (25 tokens/s, $0.003/min) and $12.00 / 1M text tokens,
            // which it publishes as $0.002/min (175 tokens/min), ~$0.005/min
            // together. https://aistudio.google.com/docs/pricing (read
            // 2026-12-10). A `per_second` row bills priceIn and priceOut on
            // the audio duration, so both are authored per minute; a
            // per-token priceOut would count seconds as tokens.
            'priceIn' => 0.003,
            'inUnit' => 'permin',
            'priceOut' => 0.002,
            'outUnit' => 'permin',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Transcribe - speech-to-text. ~$0.005/min of audio.',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'gemini-3.5-transcribe'],
                'features' => [],
            ],
        ],
        [
            'id' => 200,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.5',
            'tag' => 'chat',
            // Retired: the HuggingFace router rejects the DeepInfra pin. See ModelCatalog::RETIREMENTS[200].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'moonshotai/Kimi-K2.5:deepinfra',
            'priceIn' => 0.45,
            'inUnit' => 'per1M',
            'priceOut' => 2.25,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                // Pinned to DeepInfra via HF router (:deepinfra suffix) so the
                // billed price is deterministic and matches this catalog rate.
                // Auto-routing (:fastest) would pick a variable provider and
                // break resale billing (raw cost + markup). DeepInfra runs
                // the model's native FP4 weights, so no quality loss.
                'description' => 'Kimi K2.5 via HuggingFace - multimodal MoE model with 256K context, native vision, and thinking/non-thinking modes. Pinned to DeepInfra.',
                'max_tokens' => 16384,
                'params' => ['model' => 'moonshotai/Kimi-K2.5:deepinfra'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '262144', 'max_output' => '16384', 'routed_via' => 'huggingface'],
            ],
        ],
        [
            'id' => 201,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.5 (Vision)',
            'tag' => 'pic2text',
            // Retired: the HuggingFace router rejects the DeepInfra pin. See ModelCatalog::RETIREMENTS[201].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'moonshotai/Kimi-K2.5:deepinfra',
            'priceIn' => 0.45,
            'inUnit' => 'per1M',
            'priceOut' => 2.25,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K2.5 via HuggingFace for image analysis and vision tasks. Native multimodal with strong OCR and chart reading. Pinned to DeepInfra.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K2.5:deepinfra'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface'],
            ],
        ],
        [
            'id' => 202,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.6',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K2.6:deepinfra',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K2.6 via HuggingFace - 1T parameter MoE (32B active) flagship for long-horizon coding, agentic workflows, and reasoning. 262K context. Pinned to DeepInfra.',
                'max_tokens' => 16384,
                'params' => ['model' => 'moonshotai/Kimi-K2.6:deepinfra'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                // DeepInfra, read 2026-12-22 at
                // https://api.deepinfra.com/models/moonshotai/Kimi-K2.6:
                // cached input is 0.2x the input rate.
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['context_window' => '262144', 'max_output' => '16384', 'routed_via' => 'huggingface'],
            ],
        ],
        [
            'id' => 203,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.6 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K2.6:deepinfra',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 3.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K2.6 via HuggingFace for image analysis and vision tasks. Flagship multimodal Kimi model. Pinned to DeepInfra.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K2.6:deepinfra'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface'],
            ],
        ],
        [
            // Snapshot 2026-06-12 (https://huggingface.co/moonshotai/Kimi-K2.7-Code).
            'id' => 242,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.7 Code',
            'tag' => 'chat',
            // Retired: the HuggingFace router rejects the DeepInfra pin. See ModelCatalog::RETIREMENTS[242].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'moonshotai/Kimi-K2.7-Code:deepinfra',
            'priceIn' => 0.74,
            'inUnit' => 'per1M',
            'priceOut' => 3.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K2.7 Code via HuggingFace - coding-focused 1T MoE (32B active) with 256K context. Always thinks; 30% fewer reasoning tokens than K2.6. Pinned to DeepInfra.',
                'max_tokens' => 32768,
                'params' => ['model' => 'moonshotai/Kimi-K2.7-Code:deepinfra'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        [
            'id' => 243,
            'service' => 'HuggingFace',
            'name' => 'Kimi K2.7 Code (Vision)',
            'tag' => 'pic2text',
            // Retired: the HuggingFace router rejects the DeepInfra pin. See ModelCatalog::RETIREMENTS[243].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'moonshotai/Kimi-K2.7-Code:deepinfra',
            'priceIn' => 0.74,
            'inUnit' => 'per1M',
            'priceOut' => 3.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K2.7 Code via HuggingFace for image analysis and vision tasks. Coding-optimised Kimi with MoonViT vision encoder. Pinned to DeepInfra.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K2.7-Code:deepinfra'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        [
            // Snapshot 2026-08-20 (https://huggingface.co/moonshotai/Kimi-K3).
            // Text/image in, text out only — no text2pic variant is possible.
            // BIDs 326/327 were taken by Grok 4.6 on the same day.
            'id' => 328,
            'service' => 'HuggingFace',
            'name' => 'Kimi K3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K3:deepinfra',
            'priceIn' => 2.85,
            'inUnit' => 'per1M',
            'priceOut' => 14.25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                // Pinned to DeepInfra via HF router (:deepinfra suffix) for a
                // deterministic billed price (see PRICING_MAINTENANCE.md).
                // DeepInfra 2026-08-20: $2.85/$14.25 per 1M, cache-read $0.285;
                // serves the native MXFP4 weights. Read again 2026-12-22 at
                // https://api.deepinfra.com/models/moonshotai/Kimi-K3: cached
                // input is 0.1x the input rate.
                'description' => 'Kimi K3 via HuggingFace - 2.8T parameter MoE (104B active) flagship with native vision, always-on thinking, and a 1M-token context window. Pinned to DeepInfra.',
                'max_tokens' => 32768,
                'params' => ['model' => 'moonshotai/Kimi-K3:deepinfra'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'cache_read_price_per_1M' => 0.285,
                'meta' => ['context_window' => '1048576', 'max_output' => '32768', 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        [
            'id' => 329,
            'service' => 'HuggingFace',
            'name' => 'Kimi K3 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K3:deepinfra',
            'priceIn' => 2.85,
            'inUnit' => 'per1M',
            'priceOut' => 14.25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K3 via HuggingFace for image analysis and vision tasks. Native multimodal (MoonViT-V2) with strong document and chart reading. Pinned to DeepInfra.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K3:deepinfra'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.285,
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        [
            // Snapshot 2026-11-05 (https://huggingface.co/moonshotai/Kimi-K3.1-Pro).
            // Text/image in, text out only — no text2pic variant is possible.
            // HF inferenceProviderMapping listed only Together as live; DeepInfra
            // serves the weights on its own API but was not on the HF router, so
            // a :deepinfra pin would not route. Together list price $2.00/$10.00
            // per 1M, cache-read $0.20 (Moonshot / Together).
            // Price 2027-01-02 (#4439): the router lists the Together pin at
            // $1.00 / $5.00 per 1M, cache-read $0.10
            // (https://router.huggingface.co/v1/models), and four requests of
            // that day were charged exactly that (`usage.cost_details`).
            // Together's own page still prints $2.00 / $10.00 for its direct
            // customers; a call through the router is not billed at it.
            'id' => 402,
            'service' => 'HuggingFace',
            'name' => 'Kimi K3.1 Pro',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K3.1-Pro:together',
            'priceIn' => 1.00,
            'inUnit' => 'per1M',
            'priceOut' => 5.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K3.1 Pro via HuggingFace - 2.8T parameter MoE (104B active) with native vision, always-on thinking, and a 1M-token context window. Pinned to Together, the only live HF inference partner on 2026-11-05.',
                'max_tokens' => 32768,
                'params' => ['model' => 'moonshotai/Kimi-K3.1-Pro:together'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'cache_read_price_per_1M' => 0.10,
                'meta' => ['context_window' => '1048576', 'max_output' => '32768', 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        [
            'id' => 403,
            'service' => 'HuggingFace',
            'name' => 'Kimi K3.1 Pro (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'moonshotai/Kimi-K3.1-Pro:together',
            'priceIn' => 1.00,
            'inUnit' => 'per1M',
            'priceOut' => 5.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Kimi K3.1 Pro via HuggingFace for image analysis and vision tasks. Native multimodal (MoonViT-V2). Pinned to Together.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K3.1-Pro:together'],
                'features' => ['vision'],
                'cache_read_price_per_1M' => 0.10,
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface', 'forced_thinking' => true],
            ],
        ],
        // ==================== THEHIVE MODELS ====================
        // The five prices are APPROXIMATE since 2026-12-24 (#4078). They are the
        // provider's published table of 2026-07-13 (thehive.ai/pricing). That
        // address now redirects to deploy.com/pricing, which lists no image
        // generation model, and the model pages answer "Model Not Found". The
        // endpoints still generate (called 2026-12-24) and name no cost, so
        // only the account's dashboard shows what an image is billed. The
        // steps for the account owner are in docs/PRICING_MAINTENANCE.md.
        [
            'id' => 130,
            'service' => 'TheHive',
            'name' => 'Flux Schnell',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'flux-schnell',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.003,
            'outUnit' => 'perpic',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                // TheHive bills $3.00 / 1000 images = $0.003/image at the default
                // 4 inference steps (thehive.ai/pricing). Cost scales linearly if
                // steps are raised; we send the default so the base rate applies.
                'description' => 'TheHive Flux Schnell - Fast image generation for prototyping. Generates images quickly with good quality.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.003],
                'params' => ['model' => 'flux-schnell', 'width' => 1024, 'height' => 1024],
            ],
        ],
        [
            'id' => 131,
            'service' => 'TheHive',
            'name' => 'Flux Schnell Enhanced',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'flux-schnell-enhanced',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.004,
            'outUnit' => 'perpic',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                // TheHive bills $4.00 / 1000 images = $0.004/image at default steps.
                'description' => 'TheHive Flux Schnell Enhanced - Photorealistic image generation with enhanced quality.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.004],
                'params' => ['model' => 'flux-schnell-enhanced', 'width' => 1024, 'height' => 1024],
            ],
        ],
        [
            'id' => 132,
            'service' => 'TheHive',
            'name' => 'SDXL',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'sdxl',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.003,
            'outUnit' => 'perpic',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                // TheHive bills $3.00 / 1000 images = $0.003/image at the default
                // 20 inference steps. Cost scales linearly if steps are raised.
                'description' => 'TheHive SDXL - Stable Diffusion XL for general purpose high-quality image generation.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.003],
                'params' => ['model' => 'sdxl', 'width' => 1024, 'height' => 1024],
            ],
        ],
        [
            'id' => 133,
            'service' => 'TheHive',
            'name' => 'SDXL Enhanced',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'sdxl-enhanced',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.004,
            'outUnit' => 'perpic',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                // TheHive bills $4.00 / 1000 images = $0.004/image at default steps.
                'description' => 'TheHive SDXL Enhanced - Premium quality image generation with enhanced details and photorealism.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.004],
                'params' => ['model' => 'sdxl-enhanced', 'width' => 1024, 'height' => 1024],
            ],
        ],
        [
            'id' => 134,
            'service' => 'TheHive',
            'name' => 'Custom Emoji',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'emoji',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.004,
            'outUnit' => 'perpic',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                // TheHive bills the Flux Schnell Emoji model at $4.00 / 1000
                // images = $0.004/image at default steps.
                'description' => 'TheHive Emoji Model - Generate custom emojis with transparent backgrounds.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.004],
                'params' => ['model' => 'emoji', 'width' => 512, 'height' => 512],
            ],
        ],
        // ==================== HIGGSFIELD MODELS ====================
        // Higgsfield exposes images + cinematic video via the platform.higgsfield.ai REST API.
        // Authentication is "Authorization: Key {api_key}:{api_secret}". Submission is async
        // (POST {endpoint} → poll GET /requests/{id}/status). The provider blocks during
        // polling so it plugs into the existing synchronous chat flow.
        // Pricing is approximate (credits → USD); refine when Higgsfield publishes a
        // stable price table for the key-auth tier.
        [
            'id' => 300,
            'service' => 'Higgsfield',
            'name' => 'Soul Standard',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'higgsfield-ai/soul/standard',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.05,
            'outUnit' => 'perpic',
            'quality' => 9,
            'rating' => 2,
            'json' => [
                'description' => 'Higgsfield Soul Standard - cinematic, brand-quality text-to-image. High photorealism, supports aspect ratio and resolution overrides.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.05],
                'params' => ['model' => 'higgsfield-ai/soul/standard'],
                'allowed_resolutions' => ['720p', '1080p', '2K'],
                'default_resolution' => '1080p',
                'features' => ['text2pic', 'cinematic', 'aspect_ratio'],
            ],
        ],
        [
            'id' => 305,
            'service' => 'Higgsfield',
            'name' => 'Reve',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'reve/text-to-image',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.05,
            'outUnit' => 'perpic',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Reve (via Higgsfield) - high-quality, prompt-accurate text-to-image. Supports aspect ratio and resolution overrides.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.05],
                'params' => ['model' => 'reve/text-to-image'],
                'allowed_resolutions' => ['720p', '1080p', '2K'],
                'default_resolution' => '1080p',
                'features' => ['text2pic', 'aspect_ratio'],
            ],
        ],
        // NOTE: Bytedance Seedream v4 (text2pic) and Seedance v1 Pro (text2vid)
        // are intentionally NOT seeded here: the official platform.higgsfield.ai
        // key-auth API returns 404 "Model not found" for both on the current tier
        // (only the Soul, DoP, Reve, and Kling families are reachable). Legacy DB
        // rows 301/304 are disabled rather than offered. Re-add here only once the
        // slugs respond with 2xx on the official API.
        [
            'id' => 302,
            'service' => 'Higgsfield',
            'name' => 'DoP Standard',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'higgsfield-ai/dop/standard',
            'priceIn' => 0,
            'inUnit' => '-',
            // Higgsfield bills a flat credit amount PER CLIP, not per second
            // (#1317). Flat USD estimate = the previous per-second rate × the
            // default 5s clip, so recorded cost matches a per-clip deduction.
            'priceOut' => 2.50,
            'outUnit' => 'per_generation',
            'quality' => 9,
            'rating' => 2,
            'json' => [
                'description' => 'Higgsfield DoP Standard - high-quality image-to-video animation with cinematic camera movements. Default 5s clips; provide image_url or attach a reference image.',
                'params' => ['model' => 'higgsfield-ai/dop/standard'],
                'pricing_mode' => 'per_generation',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '1080p',
                'default_duration' => 5,
                'allowed_durations' => [5],
                'features' => ['image2video', 'cinematic'],
                'requires_reference_image' => true,
            ],
        ],
        [
            'id' => 303,
            'service' => 'Higgsfield',
            'name' => 'Kling 2.1 Pro',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'kling-video/v2.1/pro/image-to-video',
            'priceIn' => 0,
            'inUnit' => '-',
            // Flat per-clip credit billing (#1317) — see DoP Standard above.
            'priceOut' => 3.00,
            'outUnit' => 'per_generation',
            'quality' => 9,
            'rating' => 3,
            'json' => [
                'description' => 'Kling Video 2.1 Pro (via Higgsfield) - professional cinematic animations from a reference image. Excels at smooth camera moves and motion realism.',
                'params' => ['model' => 'kling-video/v2.1/pro/image-to-video'],
                'pricing_mode' => 'per_generation',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '1080p',
                'default_duration' => 5,
                'allowed_durations' => [5, 10],
                'features' => ['image2video', 'cinematic'],
                'requires_reference_image' => true,
            ],
        ],
        [
            'id' => 306,
            'service' => 'Higgsfield',
            'name' => 'Kling 2.1 Master',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'kling-video/v2.1/master/image-to-video',
            'priceIn' => 0,
            'inUnit' => '-',
            // Flat per-clip credit billing (#1317) — see DoP Standard above.
            'priceOut' => 4.50,
            'outUnit' => 'per_generation',
            'quality' => 10,
            'rating' => 3,
            'json' => [
                'description' => 'Kling Video 2.1 Master (via Higgsfield) - top-tier image-to-video with the strongest motion realism and prompt adherence. Requires a reference image.',
                'params' => ['model' => 'kling-video/v2.1/master/image-to-video'],
                'pricing_mode' => 'per_generation',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '1080p',
                'default_duration' => 5,
                'allowed_durations' => [5, 10],
                'features' => ['image2video', 'cinematic'],
                'requires_reference_image' => true,
            ],
        ],
        [
            'id' => 307,
            'service' => 'Higgsfield',
            'name' => 'DoP Lite',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'higgsfield-ai/dop/lite',
            'priceIn' => 0,
            'inUnit' => '-',
            // Flat per-clip credit billing (#1317) — see DoP Standard above.
            'priceOut' => 1.25,
            'outUnit' => 'per_generation',
            'quality' => 7,
            'rating' => 2,
            'json' => [
                'description' => 'Higgsfield DoP Lite - fast, lower-cost image-to-video animation. Good for quick iterations. Requires a reference image.',
                'params' => ['model' => 'higgsfield-ai/dop/lite'],
                'pricing_mode' => 'per_generation',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '720p',
                'default_duration' => 5,
                'allowed_durations' => [5],
                'features' => ['image2video', 'cinematic'],
                'requires_reference_image' => true,
            ],
        ],
        [
            'id' => 308,
            'service' => 'Higgsfield',
            'name' => 'DoP Turbo',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'higgsfield-ai/dop/turbo',
            'priceIn' => 0,
            'inUnit' => '-',
            // Flat per-clip credit billing (#1317) — see DoP Standard above.
            'priceOut' => 1.75,
            'outUnit' => 'per_generation',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Higgsfield DoP Turbo - balanced speed/quality image-to-video animation with cinematic camera movements. Requires a reference image.',
                'params' => ['model' => 'higgsfield-ai/dop/turbo'],
                'pricing_mode' => 'per_generation',
                'allowed_resolutions' => ['720p', '1080p'],
                'default_resolution' => '1080p',
                'default_duration' => 5,
                'allowed_durations' => [5],
                'features' => ['image2video', 'cinematic'],
                'requires_reference_image' => true,
            ],
        ],
        // ==================== PIPER TTS ====================
        [
            'id' => 140,
            'service' => 'Piper',
            'name' => 'Piper Multi-Language',
            'tag' => 'text2sound',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'piper-multi',
            'priceIn' => 0,
            'inUnit' => 'free',
            'priceOut' => 0,
            'outUnit' => 'free',
            'quality' => 7,
            'rating' => 0.8,
            'json' => [
                'description' => 'Self-hosted Piper TTS via synaplan-tts. Multi-language (en, de, es, fr, tr, ru, fa). Free, no API key required.',
                'params' => [
                    'voices' => ['en_US-lessac-medium', 'de_DE-kerstin-low', 'es_ES-davefx-medium', 'fr_FR-siwis-medium', 'tr_TR-dfki-medium', 'ru_RU-irina-medium', 'fa_IR-reza_ibrahim-medium'],
                ],
                'features' => ['multilingual', 'self-hosted', 'free'],
            ],
        ],
        // ==================== TRITON MODELS ====================
        [
            'id' => 100,
            'service' => 'triton',
            'name' => 'mistral-7b-instruct-v0.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-7b-instruct-v0.3',
            'priceIn' => 0,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 0.5,
            'json' => [
                'description' => 'Triton Inference Server with vLLM backend',
                'max_tokens' => 32768,
                'features' => ['streaming', 'gpu'],
                'meta' => ['family' => 'mistral', 'jurisdiction' => 'local'],
                'supportsStreaming' => true,
            ],
        ],
        [
            'id' => 101,
            'service' => 'triton',
            'name' => 'gpt-oss-20b',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-oss-20b',
            'priceIn' => 0,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 0.7,
            'json' => [
                'description' => 'Triton Inference Server with vLLM backend',
                'max_tokens' => 16384,
                'features' => ['streaming', 'gpu'],
                'meta' => ['family' => 'openai', 'jurisdiction' => 'local'],
                'supportsStreaming' => true,
            ],
        ],
        [
            'id' => 102,
            'service' => 'triton',
            'name' => 'bge-m3',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'bge-m3',
            'priceIn' => 0,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 0.8,
            'json' => [
                'description' => 'BAAI/bge-m3 dense embeddings (1024-dim)',
                'features' => ['embedding', 'multilingual'],
            ],
        ],

        // ==================== CLOUDFLARE WORKERS AI ====================
        [
            'id' => 187,
            'service' => 'Cloudflare',
            'name' => 'bge-m3',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => '@cf/baai/bge-m3',
            'priceIn' => 0.012,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'BAAI/bge-m3 via Cloudflare Workers AI edge network. Fast, low-cost multilingual embeddings (1024-dim). 10k neurons/day free tier.',
                'params' => ['model' => '@cf/baai/bge-m3'],
                'features' => ['embedding', 'multilingual'],
                'meta' => ['dimensions' => 1024, 'context_window' => '60000', 'provider' => 'cloudflare'],
            ],
        ],
        [
            'id' => 188,
            'service' => 'Cloudflare',
            'name' => 'Qwen3-Embedding-0.6B',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => '@cf/qwen/qwen3-embedding-0.6b',
            'priceIn' => 0.012,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3 Embedding 0.6B via Cloudflare Workers AI. Instruction-aware multilingual embeddings (1024-dim). Superior cross-language retrieval for topic routing.',
                'params' => ['model' => '@cf/qwen/qwen3-embedding-0.6b'],
                'features' => ['embedding', 'multilingual', 'instruction-aware'],
                'meta' => ['dimensions' => 1024, 'context_window' => '8192', 'provider' => 'cloudflare'],
            ],
        ],
        // ==================== MISTRAL MODELS ====================
        [
            'id' => 244,
            'service' => 'Mistral',
            'name' => 'Mistral Medium 3.5',
            'tag' => 'chat',
            // Retired: deprecated by Mistral. See ModelCatalog::RETIREMENTS[244].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'mistral-medium-latest',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 7.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 3,
            'json' => [
                'description' => 'Mistral Medium 3.5 - frontier-class multimodal model optimised for agentic and coding use cases. OpenAI-compatible chat endpoint.',
                'max_tokens' => 8192,
                'params' => ['model' => 'mistral-medium-latest'],
                // Cached input, Standard tier —
                // https://docs.mistral.ai/inference/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.15,
                'meta' => ['context_window' => '262144', 'max_output' => '8192'],
                'features' => ['tool_use'],
            ],
        ],
        [
            // Pinned to the Large 3 id. `mistral-large-latest` is an API name
            // of Large 4 as of 2026-11-19 ($0.70 / $0.07 / $2.10), so sending
            // the alias from this row undercharged every call.
            // https://docs.mistral.ai/models/mistral-large-3-25-12
            // https://docs.mistral.ai/models/mistral-large-4-0
            // Large 3 stays $0.50 in / $0.05 cached / $1.50 out. Deprecated
            // 2026-10-31, retirement 2027-04-30. Large 4 is BID 387.
            'id' => 245,
            'service' => 'Mistral',
            'name' => 'Mistral Large 3',
            'tag' => 'chat',
            // Retired: deprecated by Mistral. See ModelCatalog::RETIREMENTS[245].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'mistral-large-2512',
            'priceIn' => 0.50,
            'inUnit' => 'per1M',
            'priceOut' => 1.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 3,
            'json' => [
                'description' => 'Mistral Large 3 - state-of-the-art, open-weight, general-purpose multimodal model. OpenAI-compatible chat endpoint.',
                'max_tokens' => 8192,
                'params' => ['model' => 'mistral-large-2512'],
                // Cached input, Standard tier — 10% of input. The Large 3 card
                // lists $0.50 / $1.50 (2026-11-19); LiteLLM's pinned id agrees
                // on cache at $0.05. https://docs.mistral.ai/models/mistral-large-3-25-12
                'cache_read_price_per_1M' => 0.05,
                'meta' => ['context_window' => '262144', 'max_output' => '8192'],
                'features' => ['tool_use'],
            ],
        ],
        [
            // Pinned id. `mistral-large-latest` and `mistral-large-4-0` are
            // aliases of this model (Large 4) as of 2026-11-19. Large 3 is
            // BID 245 on `mistral-large-2512`.
            // GA list rate, read 2026-11-15: $0.70 in / $0.07 cached / $2.10 out.
            // https://docs.mistral.ai/inference/pricing
            // https://docs.mistral.ai/models/mistral-large-4-0
            // The October launch discount is no longer what either page publishes.
            // Context is the live /v1/models max_context_length. The model card
            // says "1M"; the API enforces 524288.
            // Reasoning takes low|medium|high (MistralReasoning). Without a level
            // Mistral runs `high`, its recommended default, so the chat starts
            // there too instead of on the cheapest level:
            // https://docs.mistral.ai/inference/conversations/reasoning
            'id' => 387,
            'service' => 'Mistral',
            'name' => 'Mistral Large 4',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-large-4',
            'priceIn' => 0.70,
            'inUnit' => 'per1M',
            'priceOut' => 2.10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 3,
            'json' => [
                'description' => 'Mistral Large 4 - open-weight multimodal flagship with reasoning and tool use. 512K context. OpenAI-compatible chat endpoint.',
                'max_tokens' => 131072,
                'params' => ['model' => 'mistral-large-4'],
                'cache_read_price_per_1M' => 0.07,
                'meta' => ['family' => 'mistral', 'jurisdiction' => 'EU', 'context_window' => '524288', 'max_output' => '131072', 'reasoning_effort_default' => 'high'],
                'features' => ['vision', 'reasoning', 'tool_use'],
            ],
        ],
        [
            'id' => 388,
            'service' => 'Mistral',
            'name' => 'Mistral Large 4 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-large-4',
            'priceIn' => 0.70,
            'inUnit' => 'per1M',
            'priceOut' => 2.10,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 2,
            'json' => [
                'description' => 'Mistral Large 4 vision - describe images and extract text via the chat endpoint. Same model as the chat row.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'max_tokens' => 8192,
                'params' => ['model' => 'mistral-large-4'],
                'cache_read_price_per_1M' => 0.07,
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            'id' => 246,
            'service' => 'Mistral',
            'name' => 'Voxtral Mini Transcribe',
            'tag' => 'sound2text',
            // Retired: deprecated by Mistral. See ModelCatalog::RETIREMENTS[246].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'voxtral-mini-latest',
            // Voxtral Mini Transcribe V2 is billed per minute of input audio.
            'priceIn' => 0.003,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Voxtral Mini Transcribe - efficient speech-to-text via Mistral /v1/audio/transcriptions. ~4% WER on FLEURS, 13 languages, up to 3h audio per request.',
                // Billed on audio duration (permin → per-second at bill time, #1314).
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'voxtral-mini-latest'],
                'features' => ['multilingual', 'diarization', 'timestamps'],
            ],
        ],
        [
            'id' => 247,
            'service' => 'Mistral',
            'name' => 'Voxtral TTS',
            'tag' => 'text2sound',
            // Retired: deprecated by Mistral. See ModelCatalog::RETIREMENTS[247].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'voxtral-mini-tts-2603',
            // Voxtral TTS is billed at $16 / 1M input characters
            // ($0.016 / 1k chars) via Mistral /v1/audio/speech.
            'priceIn' => 0.000016,
            'inUnit' => 'perChar',
            'priceOut' => 0,
            'outUnit' => 'perChar',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Voxtral TTS - expressive text-to-speech with zero-shot voice cloning and 9-language support via Mistral /v1/audio/speech.',
                'pricing_mode' => 'per_character',
                'mode_prices' => ['input_cost_per_character' => 0.000016],
                'params' => ['model' => 'voxtral-mini-tts-2603'],
                'features' => ['voice-cloning', 'multilingual', 'streaming'],
            ],
        ],
        [
            // Vision variant of Mistral Medium 3.5 (same upstream model id as
            // BID 244). Routed through the OpenAI-compatible chat endpoint with
            // image_url content for image understanding / OCR-style extraction.
            'id' => 248,
            'service' => 'Mistral',
            'name' => 'Mistral Medium 3.5 (Vision)',
            'tag' => 'pic2text',
            // Retired with BID 244. See ModelCatalog::RETIREMENTS[248].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'mistral-medium-latest',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 7.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 2,
            'json' => [
                'description' => 'Mistral Medium 3.5 multimodal vision - describe images and extract text (OCR-style) via the chat endpoint.',
                'max_tokens' => 2048,
                'params' => ['model' => 'mistral-medium-latest'],
                'features' => ['vision', 'ocr', 'multilingual'],
                // Cached input, Standard tier —
                // https://docs.mistral.ai/inference/pricing (2026-09-24).
                'cache_read_price_per_1M' => 0.15,
            ],
        ],
        // Voxtral 3, Public Preview since 2026-10-20: the alternatives Mistral
        // names for Voxtral Mini Transcribe 2 (BID 246) and Voxtral TTS
        // (BID 247). Pinned ids; `voxtral-mini-transcribe-3` and
        // `voxtral-mini-tts-3` are aliases of the same models. Standard tier,
        // read 2026-12-24:
        // https://docs.mistral.ai/inference/pricing
        // https://docs.mistral.ai/models/voxtral-mini-transcribe-3-0
        // https://docs.mistral.ai/models/voxtral-mini-tts-3-0
        // Both ids are in GET /v1/models, and both answered a request in the
        // shape MistralProvider sends (multipart file, `voice_id` with
        // `response_format`) on the same day. Voxtral 3.1 has ids of its own
        // (`-3-1`) and no row here.
        [
            'id' => 485,
            'service' => 'Mistral',
            'name' => 'Voxtral Mini Transcribe 3',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'voxtral-mini-transcribe-3-0',
            // Billed per minute of input audio.
            'priceIn' => 0.0035,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Voxtral Mini Transcribe 3 - low-latency speech-to-text via Mistral /v1/audio/transcriptions. Multilingual transcription in over 50 languages.',
                // Billed on audio duration (permin → per-second at bill time, #1314).
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'voxtral-mini-transcribe-3-0'],
                'features' => ['multilingual', 'diarization', 'timestamps'],
            ],
        ],
        [
            'id' => 486,
            'service' => 'Mistral',
            'name' => 'Voxtral Mini TTS 3',
            'tag' => 'text2sound',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'voxtral-mini-tts-3-0',
            // $13 / 1M input characters ($0.013 / 1k chars) via Mistral
            // /v1/audio/speech.
            'priceIn' => 0.000013,
            'inUnit' => 'perChar',
            'priceOut' => 0,
            'outUnit' => 'perChar',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Voxtral Mini TTS 3 - expressive text-to-speech with voice cloning across 35+ languages via Mistral /v1/audio/speech.',
                'pricing_mode' => 'per_character',
                'mode_prices' => ['input_cost_per_character' => 0.000013],
                'params' => ['model' => 'voxtral-mini-tts-3-0'],
                'features' => ['voice-cloning', 'multilingual', 'streaming'],
            ],
        ],
        // Mistral 5 Flash and Nano, Public Preview since 2026-12-17. Pinned ids;
        // `mistral-5-0-flash` and `mistral-5-0-nano` are aliases of the same
        // models. Standard tier, read 2026-12-18:
        // https://docs.mistral.ai/inference/pricing
        // https://docs.mistral.ai/models/mistral-5-flash
        // https://docs.mistral.ai/models/mistral-5-nano
        // Context and capabilities are the live /v1/models entry
        // (max_context_length 1048576, vision, function calling, reasoning).
        // Both always think: `reasoning_effort` takes low|high|max only
        // (MistralReasoning), `none` and `medium` return HTTP 400.
        [
            'id' => 475,
            'service' => 'Mistral',
            'name' => 'Mistral 5 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-5-flash',
            'priceIn' => 0.21,
            'inUnit' => 'per1M',
            'priceOut' => 0.60,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 3,
            'json' => [
                'description' => 'Mistral 5 Flash (Public Preview) - open-weight 422B MoE (24B active) for agentic and coding work. Reasoning, tools and images. 1M context. OpenAI-compatible chat endpoint.',
                'max_tokens' => 262144,
                'params' => ['model' => 'mistral-5-flash'],
                'cache_read_price_per_1M' => 0.025,
                'meta' => ['family' => 'mistral', 'jurisdiction' => 'EU', 'context_window' => '1048576', 'max_output' => '262144'],
                'features' => ['vision', 'reasoning', 'tool_use'],
            ],
        ],
        [
            'id' => 476,
            'service' => 'Mistral',
            'name' => 'Mistral 5 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-5-flash',
            'priceIn' => 0.21,
            'inUnit' => 'per1M',
            'priceOut' => 0.60,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 2,
            'json' => [
                'description' => 'Mistral 5 Flash vision - describe images and extract text via the chat endpoint. Same model as the chat row.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                // The model always thinks, also at the lowest level the
                // vision call sends. MistralProvider gives an image call
                // without its own limit the same 8192-token budget.
                'max_tokens' => 8192,
                'params' => ['model' => 'mistral-5-flash'],
                'cache_read_price_per_1M' => 0.025,
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true],
            ],
        ],
        [
            'id' => 477,
            'service' => 'Mistral',
            'name' => 'Mistral 5 Nano',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-5-nano',
            'priceIn' => 0.105,
            'inUnit' => 'per1M',
            'priceOut' => 0.30,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 3,
            'json' => [
                'description' => 'Mistral 5 Nano (Public Preview) - open-weight 95B MoE (6.7B active) for fast, low-cost work. Reasoning, tools and images. 1M context. OpenAI-compatible chat endpoint.',
                'max_tokens' => 262144,
                'params' => ['model' => 'mistral-5-nano'],
                'cache_read_price_per_1M' => 0.0125,
                'meta' => ['family' => 'mistral', 'jurisdiction' => 'EU', 'context_window' => '1048576', 'max_output' => '262144'],
                'features' => ['vision', 'reasoning', 'tool_use'],
            ],
        ],
        [
            'id' => 478,
            'service' => 'Mistral',
            'name' => 'Mistral 5 Nano (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-5-nano',
            'priceIn' => 0.105,
            'inUnit' => 'per1M',
            'priceOut' => 0.30,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 2,
            'json' => [
                'description' => 'Mistral 5 Nano vision - describe images and extract text via the chat endpoint. Same model as the chat row.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                // The model always thinks, also at the lowest level the
                // vision call sends. MistralProvider gives an image call
                // without its own limit the same 8192-token budget.
                'max_tokens' => 8192,
                'params' => ['model' => 'mistral-5-nano'],
                'cache_read_price_per_1M' => 0.0125,
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true],
            ],
        ],
        // ==================== TRUSTEDTOKENS (TNG, Germany) ====================
        // Read 2026-12-09 from https://trustedtokens.eu/api/public/models and
        // https://trustedtokens.eu/models. TrustedTokens publishes EUR per 1M
        // tokens (the JSON carries EUR per token and no currency field). The
        // catalog holds the USD conversion at the ECB rate of 2026-11-06,
        // 1 EUR = 1.1165 USD, the rate the Scaleway rows use. Hosted on German
        // sovereign GPU infra; OpenAI-compatible API at
        // https://api.trustedtokens.eu/v1.
        // Not in LiteLLM: the daily drift check compares the rows with that
        // JSON (ModelPriceReferences, which holds the same euro rate).
        // `meta.context_window` is `providers[].max_total_tokens` of that JSON
        // (read 2026-12-10). It sizes what the app sends, so a value above the
        // provider's lets a request grow past what the provider accepts.
        // GLM-5.3 / GLM-5.3-Flash / DeepSeek V4 + Chimera added 2026-08-29
        // (BIDs 331–337).
        // BID 335 retired 2026-09-08; BIDs 336 and 337 retired 2026-09-17;
        // BID 309 retired 2026-11-26; BIDs 310 and 311 retired 2026-12-28.
        // See ModelCatalog::RETIREMENTS[309], [310], [311], [335], [336], [337].
        [
            'id' => 309,
            'service' => 'TrustedTokens',
            'name' => 'GLM 5.2',
            'tag' => 'chat',
            // Retired: TrustedTokens no longer serves GLM-5.2. See
            // ModelCatalog::RETIREMENTS[309].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'zai-org/GLM-5.2',
            'priceIn' => 1.50,
            'inUnit' => 'per1M',
            'priceOut' => 4.50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Z.ai GLM-5.2 via TrustedTokens (Germany) — frontier open-weights model for long-horizon agentic coding. Reasoning + tools. ~230K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'zai-org/GLM-5.2'],
                'features' => ['reasoning', 'tool_use', 'multilingual'],
                'cache_read_price_per_1M' => 0.30,
                'meta' => [
                    'context_window' => '230000',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 310,
            'service' => 'TrustedTokens',
            'name' => 'Qwen3.6 35B',
            'tag' => 'chat',
            // Retired: TrustedTokens no longer serves Qwen3.6 35B. See
            // ModelCatalog::RETIREMENTS[310].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
            // €0.25 in / €1.50 out / €0.05 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 1.6748,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3.6 35B-A3B FP8 via TrustedTokens (Germany) — lightweight multimodal agent with reasoning and tools. ~262K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'Qwen/Qwen3.6-35B-A3B-FP8'],
                'features' => ['reasoning', 'tool_use', 'vision', 'multilingual'],
                'cache_read_price_per_1M' => 0.0558,
                'meta' => [
                    'family' => 'alibaba',
                    'context_window' => '262144',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 311,
            'service' => 'TrustedTokens',
            'name' => 'Qwen3.6 35B (Vision)',
            'tag' => 'pic2text',
            // Retired: TrustedTokens no longer serves Qwen3.6 35B. See
            // ModelCatalog::RETIREMENTS[311].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
            // €0.25 in / €1.50 out / €0.05 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 1.6748,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3.6 35B vision via TrustedTokens (Germany) — image understanding and OCR-style extraction on sovereign EU infrastructure.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'Qwen/Qwen3.6-35B-A3B-FP8'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.0558,
                'meta' => [
                    'supports_images' => true,
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 312,
            'service' => 'TrustedTokens',
            'name' => 'GPT OSS 120B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'openai/gpt-oss-120b',
            // €0.15 in / €0.60 out / €0.05 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 0.1675,
            'inUnit' => 'per1M',
            'priceOut' => 0.6699,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT OSS 120B via TrustedTokens (Germany) — open-weight model for reasoning, agentic tasks, and developer use. ~131K context.',
                'max_tokens' => 16384,
                'params' => ['model' => 'openai/gpt-oss-120b'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.0558,
                'meta' => [
                    'family' => 'openai',
                    'context_window' => '131072',
                    'max_output' => '16384',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 331,
            'service' => 'TrustedTokens',
            'name' => 'GLM 5.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3',
            // €1.50 in / €4.50 out / €0.30 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 1.6748,
            'inUnit' => 'per1M',
            'priceOut' => 5.0243,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Z.ai GLM-5.3 via TrustedTokens (Germany) — flagship for coding. Reasoning + tools. ~230K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'zai-org/GLM-5.3'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.3350,
                'meta' => [
                    'family' => 'zhipu',
                    'context_window' => '230000',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 332,
            'service' => 'TrustedTokens',
            'name' => 'GLM 5.3 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3-Flash',
            // €0.30 in / €0.60 out / €0.06 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 0.3350,
            'inUnit' => 'per1M',
            'priceOut' => 0.6699,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Z.ai GLM-5.3-Flash via TrustedTokens (Germany) — fast multimodal model for agentic coding. Reasoning + tools + vision. ~1M context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                'features' => ['reasoning', 'tool_use', 'vision', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.0670,
                'meta' => [
                    'family' => 'zhipu',
                    'context_window' => '1048576',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 333,
            'service' => 'TrustedTokens',
            'name' => 'GLM 5.3 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3-Flash',
            // €0.30 in / €0.60 out / €0.06 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 0.3350,
            'inUnit' => 'per1M',
            'priceOut' => 0.6699,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Z.ai GLM-5.3-Flash vision via TrustedTokens (Germany) — image understanding and OCR-style extraction on sovereign EU infrastructure.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.0670,
                'meta' => [
                    'supports_images' => true,
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 334,
            'service' => 'TrustedTokens',
            'name' => 'DeepSeek R1T2 Chimera',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'tngtech/DeepSeek-TNG-R1T2-Chimera',
            // €1.00 in / €3.00 out / €0.20 cached per 1M, converted at the
            // rate in the section comment.
            'priceIn' => 1.1165,
            'inUnit' => 'per1M',
            'priceOut' => 3.3495,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'TNG DeepSeek R1T2 Chimera via TrustedTokens (Germany) — production-stable merge of DeepSeek-R1, R1-0528 and V3-0324 for complex coding. Reasoning + tools. ~65K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'tngtech/DeepSeek-TNG-R1T2-Chimera'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.2233,
                'meta' => [
                    'context_window' => '65536',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 335,
            'service' => 'TrustedTokens',
            'name' => 'DeepSeek V4 Flash',
            'tag' => 'chat',
            // Retired: TrustedTokens dropped the undated V4 Flash id on 2026-09-08
            // (absent from https://trustedtokens.eu/api/billing/models).
            // See ModelCatalog::RETIREMENTS[335].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'deepseek-ai/DeepSeek-V4-Flash',
            'priceIn' => 0.15,
            'inUnit' => 'per1M',
            'priceOut' => 0.30,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4-Flash via TrustedTokens (Germany) — experimental flash variant for testing and evaluation. Reasoning + tools. ~400K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-ai/DeepSeek-V4-Flash'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.03,
                'meta' => [
                    'context_window' => '400000',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 336,
            'service' => 'TrustedTokens',
            'name' => 'DeepSeek V4 Flash 0731',
            'tag' => 'chat',
            // Retired: TrustedTokens dropped the dated V4 Flash-0731 id on
            // 2026-09-17 (hourly health check confirmed Gone). See
            // ModelCatalog::RETIREMENTS[336].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'deepseek-ai/DeepSeek-V4-Flash-0731',
            'priceIn' => 0.15,
            'inUnit' => 'per1M',
            'priceOut' => 0.30,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4-Flash 0731 via TrustedTokens (Germany) — experimental dated flash snapshot. Reasoning + tools. ~400K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-ai/DeepSeek-V4-Flash-0731'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.03,
                'meta' => [
                    'context_window' => '400000',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        [
            'id' => 337,
            'service' => 'TrustedTokens',
            'name' => 'DeepSeek V4 Pro',
            'tag' => 'chat',
            // Retired: TrustedTokens dropped V4 Pro-0813 on 2026-09-17
            // (hourly health check confirmed Gone). See
            // ModelCatalog::RETIREMENTS[337].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'deepseek-ai/DeepSeek-V4-Pro-0813',
            'priceIn' => 2.25,
            'inUnit' => 'per1M',
            'priceOut' => 6.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4-Pro 0813 via TrustedTokens (Germany) — experimental flagship V4 variant. Reasoning + tools. ~200K context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-ai/DeepSeek-V4-Pro-0813'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.45,
                'meta' => [
                    'context_window' => '200000',
                    'max_output' => '32768',
                    'host' => 'trustedtokens.eu',
                    'jurisdiction' => 'DE',
                ],
            ],
        ],
        // ==================== A2AGENT (Omnimodel, Chinese frontier models) ====================
        // Snapshot 2026-12-24 from https://a2agent.me/models (USD per 1M, public
        // group rate; final billing follows the key's group — see PRICING_MAINTENANCE.md).
        // The page prints two figures per model: struck through the vendor's own
        // price, bold "what your key pays". The rows hold the bold figure, which
        // is 10 to 50 percent below the vendor's price. Until 2026-12-24 they held
        // the vendor's price, 11 to 100 percent above what the key pays (#4078).
        // OpenAI-compatible API at https://a2agent.me/v1; model ids are
        // case-sensitive (MiniMax is `MiniMax-M3`, not `minimax-m3`). Not covered
        // by LiteLLM sync — verify manually against
        // GET https://a2agent.me/v1/models. Upstream operators are mainland-China
        // model vendors; jurisdiction is recorded as CN so the badge tells users where
        // the prompt goes.
        [
            'id' => 361,
            'service' => 'A2Agent',
            'name' => 'Qwen3.8 MAX',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.8-max',
            'priceIn' => 1.80,
            'inUnit' => 'per1M',
            'priceOut' => 5.40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3.8 MAX via A2Agent — Alibaba flagship reasoning model with a 1M context window. Reasoning + tools. Routed through the A2Agent gateway to Alibaba Qwen (China).',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen3.8-max'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => [
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'a2agent.me',
                    'upstream' => 'Alibaba Qwen',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        [
            'id' => 362,
            'service' => 'A2Agent',
            'name' => 'DeepSeek V4 Pro',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek-v4-pro',
            'priceIn' => 0.261,
            'inUnit' => 'per1M',
            'priceOut' => 0.522,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4 Pro via A2Agent — flagship reasoning model with a 1M context window. Reasoning + tools. Routed through the A2Agent gateway to DeepSeek (China).',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-v4-pro'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => [
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'a2agent.me',
                    'upstream' => 'DeepSeek',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        [
            'id' => 363,
            'service' => 'A2Agent',
            'name' => 'DeepSeek V4 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek-v4-flash',
            'priceIn' => 0.07,
            'inUnit' => 'per1M',
            'priceOut' => 0.14,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4 Flash via A2Agent — cheapest 1M-context reasoning model on the gateway. Reasoning + tools. Routed through the A2Agent gateway to DeepSeek (China).',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-v4-flash'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => [
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'a2agent.me',
                    'upstream' => 'DeepSeek',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        [
            'id' => 364,
            'service' => 'A2Agent',
            'name' => 'MiniMax M3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'MiniMax-M3',
            'priceIn' => 0.15,
            'inUnit' => 'per1M',
            'priceOut' => 0.60,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'MiniMax M3 via A2Agent — agent-tagged 1M-context model. Tools + reasoning. Routed through the A2Agent gateway to MiniMax (China).',
                'max_tokens' => 32768,
                'params' => ['model' => 'MiniMax-M3'],
                'features' => ['tool_use', 'reasoning', 'code', 'multilingual'],
                'meta' => [
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'a2agent.me',
                    'upstream' => 'MiniMax',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        [
            'id' => 365,
            'service' => 'A2Agent',
            'name' => 'Qwen3.8 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.8-flash',
            'priceIn' => 0.135,
            'inUnit' => 'per1M',
            'priceOut' => 0.423,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3.8 Flash via A2Agent — fast vision-capable model with a 1M context window. Reasoning + tools. Routed through the A2Agent gateway to Alibaba Qwen (China).',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen3.8-flash'],
                'features' => ['reasoning', 'tool_use', 'vision', 'multilingual'],
                'meta' => [
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'a2agent.me',
                    'upstream' => 'Alibaba Qwen',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        [
            'id' => 366,
            'service' => 'A2Agent',
            'name' => 'Qwen3.8 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.8-flash',
            'priceIn' => 0.135,
            'inUnit' => 'per1M',
            'priceOut' => 0.423,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3.8 Flash via A2Agent — image understanding and OCR-style text extraction. Routed through the A2Agent gateway to Alibaba Qwen (China).',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'qwen3.8-flash'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => [
                    'host' => 'a2agent.me',
                    'upstream' => 'Alibaba Qwen',
                    'jurisdiction' => 'CN',
                ],
            ],
        ],
        // ==================== xAI (GROK) ====================
        // Snapshot 2026-07-29 from https://docs.x.ai/developers/pricing;
        // Grok 4.6 rows added from the 2026-08-20 snapshot.
        // Grok 4.7 rows added 2026-09-23; Text API pricing (incl. cached input
        // and >200k tier) verified 2026-09-24 from https://docs.x.ai/docs/models.
        // Chat rows are covered by the LiteLLM sync (keys `xai/<providerId>`);
        // the Grok Imagine rows are not and must be verified manually.
        // Above 200K prompt tokens xAI bills the whole request at 2x — encoded
        // in self::CONTEXT_PRICING, not here.
        [
            'id' => 367,
            'service' => 'xAI',
            'name' => 'Grok 4.7',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.7',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.7 - flagship model for coding, agents and professional work with a 500K context window. Text and image input. Reasoning depth is configurable (low, medium, high, xhigh).',
                'max_tokens' => 32768,
                'params' => ['model' => 'grok-4.7'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                // Official Text API pricing (<200k): cached input $0.50/1M —
                // https://docs.x.ai/docs/models (2026-09-24).
                'cache_read_price_per_1M' => 0.50,
                'reasoning_effort_default' => 'high',
                'meta' => [
                    'family' => 'xai',
                    'jurisdiction' => 'US',
                    'context_window' => '500000',
                    'max_output' => '32768',
                    'regions' => 'us-east-1, us-west-2',
                ],
            ],
        ],
        [
            'id' => 368,
            'service' => 'xAI',
            'name' => 'Grok 4.7 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.7',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.7 image understanding - describe images and extract text (OCR-style) via the chat endpoint. Max 20 MiB per image, JPEG/PNG only.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'grok-4.7'],
                'features' => ['vision', 'ocr', 'multilingual'],
                // Official Text API pricing (<200k): cached input $0.50/1M —
                // https://docs.x.ai/docs/models (2026-09-24).
                'cache_read_price_per_1M' => 0.50,
                'meta' => [
                    'supports_images' => true,
                    'max_image_bytes' => '20971520',
                ],
            ],
        ],
        [
            'id' => 326,
            'service' => 'xAI',
            'name' => 'Grok 4.6',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.6',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.6 - flagship model for code, agentic tasks and knowledge work with a 500K context window. Reasoning is always on and its depth is not configurable.',
                'max_tokens' => 32768,
                'params' => ['model' => 'grok-4.6'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                // Official docs price: $0.50/1M, and LiteLLM reports the same.
                'cache_read_price_per_1M' => 0.50,
                // No reasoning_effort_default: xAI accepts that parameter for
                // grok-4.3 only, so XaiProvider never sends it for this model.
                'meta' => [
                    'context_window' => '500000',
                    'max_output' => '32768',
                    'regions' => 'us-east-1, us-west-2',
                ],
            ],
        ],
        [
            'id' => 327,
            'service' => 'xAI',
            'name' => 'Grok 4.6 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.6',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.6 image understanding - describe images and extract text (OCR-style) via the chat endpoint. Max 20 MiB per image, JPEG/PNG only.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'grok-4.6'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.50,
                'meta' => [
                    'supports_images' => true,
                    'max_image_bytes' => '20971520',
                ],
            ],
        ],
        [
            'id' => 313,
            'service' => 'xAI',
            'name' => 'Grok 4.5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.5',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.5 - flagship model for code and agentic tool calling with a 500K context window. Reasoning is always on and its depth is not configurable.',
                'max_tokens' => 32768,
                'params' => ['model' => 'grok-4.5'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.30,
                // No reasoning_effort_default: xAI accepts that parameter for
                // grok-4.3 only, so XaiProvider never sends it for this model.
                'meta' => [
                    'context_window' => '500000',
                    'max_output' => '32768',
                    'regions' => 'us-east-1, us-west-2',
                ],
            ],
        ],
        [
            'id' => 315,
            'service' => 'xAI',
            'name' => 'Grok 4.5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-4.5',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 6.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok 4.5 image understanding - describe images and extract text (OCR-style) via the chat endpoint. Max 20 MiB per image, JPEG/PNG only.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'grok-4.5'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.30,
                'meta' => [
                    'supports_images' => true,
                    'max_image_bytes' => '20971520',
                ],
            ],
        ],
        [
            'id' => 316,
            'service' => 'xAI',
            'name' => 'Grok Imagine Image',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-imagine-image',
            'priceIn' => 0,
            'inUnit' => '-',
            // Flat per-image price: xAI charges $0.02 at both 1K and 2K for this
            // model, so no quality_prices tier table is needed and the billed
            // amount can never drift from the requested resolution.
            'priceOut' => 0.02,
            'outUnit' => 'perpic',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Imagine (Aurora) - fast text-to-image generation at $0.02 per image, 1K or 2K output.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.02],
                'params' => ['model' => 'grok-imagine-image'],
                'default_aspect_ratio' => '1:1',
                // Both tiers cost the same here, so 2k is a free quality win.
                // XaiProvider sends this value explicitly because xAI's own
                // default is undocumented.
                'allowed_resolutions' => ['1k', '2k'],
                'default_resolution' => '2k',
            ],
        ],
        [
            'id' => 317,
            'service' => 'xAI',
            'name' => 'Grok Imagine Video',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-imagine-video',
            'priceIn' => 0,
            'inUnit' => '-',
            // priceOut = fallback per-second rate; json.resolution_prices
            // overrides it at billing time (CostCalculationService::
            // lookupResolutionPrice). Set to the 720p default so the headline
            // matches what a default render actually costs.
            'priceOut' => 0.07,
            'outUnit' => 'persec',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Imagine Video - text-to-video and image-to-video, 1-15 seconds. 480p: $0.05/sec, 720p: $0.07/sec.',
                'params' => ['model' => 'grok-imagine-video'],
                'pricing_mode' => 'per_second',
                // 1080p belongs to grok-imagine-video-1.5, not this model.
                'allowed_resolutions' => ['480p', '720p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '480p' => 0.05,
                    '720p' => 0.07,
                ],
                'default_duration' => 8,
                'max_duration' => 15,
            ],
        ],
        [
            'id' => 318,
            'service' => 'xAI',
            'name' => 'Grok Imagine Image Pro',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-imagine-image-quality',
            'priceIn' => 0,
            'inUnit' => '-',
            // priceOut = the default_resolution's rate; json.resolution_prices
            // overrides it at billing time. Both the billed price and the
            // resolution XaiProvider requests come from `default_resolution`,
            // so they cannot drift apart.
            //
            // xAI retired this id on 2026-11-02 and serves it from
            // grok-imagine-image-2.0 at quality "low": $0.04 per 1K image and
            // $0.06 per 2K image (migration guide, read 2026-12-24:
            // https://docs.grok.com/developers/migration/imagine-image-quality-nov-2).
            // Existing installs: Version20261224100000 (#4029).
            'priceOut' => 0.04,
            'outUnit' => 'perpic',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Imagine Image Pro - higher-fidelity text-to-image. 1K: $0.04, 2K: $0.06 per image.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.04],
                'params' => ['model' => 'grok-imagine-image-quality'],
                'default_aspect_ratio' => '1:1',
                'allowed_resolutions' => ['1k', '2k'],
                'default_resolution' => '1k',
                'resolution_prices' => [
                    '1k' => 0.04,
                    '2k' => 0.06,
                ],
            ],
        ],
        [
            'id' => 319,
            'service' => 'xAI',
            'name' => 'Grok Imagine Video 1.5',
            // Image-to-video shares the `text2vid` BTAG and is surfaced through
            // the IMG2VID default-model slot — see CAPABILITY_TAGS.
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'grok-imagine-video-1.5',
            'priceIn' => 0,
            'inUnit' => '-',
            // 720p default keeps a default render at $1.12 for 8s; 1080p would
            // be $2.00. resolution_prices overrides this at billing time.
            'priceOut' => 0.14,
            'outUnit' => 'persec',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Imagine Video 1.5 - higher-fidelity image-to-video with 1080p support. Requires a reference image. 480p: $0.08/sec, 720p: $0.14/sec, 1080p: $0.25/sec.',
                'params' => ['model' => 'grok-imagine-video-1.5'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['480p', '720p', '1080p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '480p' => 0.08,
                    '720p' => 0.14,
                    '1080p' => 0.25,
                ],
                'default_duration' => 8,
                'max_duration' => 15,
                // This model has no text-to-video mode; MediaGenerationHandler
                // uses both flags to explain that a reference image is needed.
                'features' => ['image2video'],
                'requires_reference_image' => true,
            ],
        ],
        [
            'id' => 320,
            'service' => 'xAI',
            'name' => 'Grok TTS',
            'tag' => 'text2sound',
            'selectable' => 1,
            'active' => 1,
            // POST /v1/tts takes no `model` field — the endpoint selects the
            // model. This is xAI's documentation name, kept so the row has a
            // stable provider key. It is no id of `/v1/models`, so
            // GET /v1/models/grok-tts answers 404 while the endpoint serves:
            // the row was retired for that 404 from 2026-08-20 until
            // Version20261224110000 brought it back (#4078). The availability
            // check asks the voice roster instead (ProviderModelInventory).
            'providerId' => 'grok-tts',
            // $15.00 per 1M characters → $0.000015 per character, billed on the
            // input text (media_usage.characters). Mirrors the OpenAI tts-1 rows.
            'priceIn' => 0.000015,
            'inUnit' => 'perChar',
            'priceOut' => 0,
            'outUnit' => 'perChar',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok TTS - expressive speech synthesis with a built-in voice roster (default eve), custom voices, 20+ languages and inline speech tags. Max 15,000 characters per request.',
                // Mandatory: without it the cost path falls through to
                // per-token and every synthesis records $0.00 (issue #886b).
                'pricing_mode' => 'per_character',
                'params' => ['model' => 'grok-tts'],
                'default_voice' => 'eve',
                // Offline fallback only — XaiProvider::getVoices() reads the
                // full roster from /v1/tts/voices when a key is configured.
                'voices' => ['eve', 'ara', 'rex', 'sal', 'leo'],
                'max_characters' => 15000,
                // Synthesis streams over a WebSocket only, which the PHP client
                // cannot speak, so the provider delivers the audio unary.
                'supportsStreaming' => false,
                'features' => ['multilingual', 'speech_tags', 'custom_voices'],
            ],
        ],
        [
            'id' => 321,
            'service' => 'xAI',
            'name' => 'Grok STT',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            // xAI's documentation name of POST /v1/stt, like `grok-tts` above,
            // and no id the API knows: GET /v1/models/grok-stt answers 404
            // while the endpoint serves. Retired for that 404 from 2026-08-20
            // until Version20261224110000 (#4078). The endpoint takes an
            // optional `model` since 2026-09-17; XaiProvider sends none, which
            // is xAI's default `grok-voice-transcribe-2.0` at the same price.
            // No roster lists transcription, so the availability check asks
            // the endpoint's own path and never calls this row gone; requests
            // that fail do (ModelHealthRecorder).
            'providerId' => 'grok-stt',
            // REST transcription is $0.10 per hour of audio. (The streaming
            // WebSocket variant costs $0.20/hour and is not implemented, so no
            // request can be billed at that rate.)
            'priceIn' => 0.10,
            'inUnit' => 'perhour',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok STT - speech-to-text via POST /v1/stt with word-level timestamps, speaker diarization and key-term biasing. Up to 500 MB per file.',
                // Billed on the audio duration the provider reports (perhour →
                // per-second at bill time, #1314).
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'grok-stt'],
                'features' => ['timestamps', 'diarization', 'multilingual'],
            ],
        ],
        // ==================== META (Muse Spark and Muse Wonder) ====================
        // OpenAI-compatible Chat Completions at https://api.meta.ai/v1 (USD per 1M).
        // Standard tier only: prompts are not used to train Meta's models.
        // Spark snapshot 2026-09-23 from https://developer.meta.com/ai/models/muse-spark/.
        // The contributor id (muse-spark-1.3-contributor) is cheaper and is
        // excluded on purpose.
        // Wonder snapshot 2026-10-13 from https://dev.meta.ai/docs/models and
        // https://dev.meta.ai/docs/pricing-rate-limits. Pay-as-you-go is
        // muse-wonder-1.0 only: Contributor mode is not sold on Model API, and
        // Muse Wonder Full exists only inside Muse Code. Meta publishes a
        // 1,048,576-token context and no separate output cap, so the request
        // cap matches Muse Spark (32,768). Reasoning tokens count against it.
        [
            'id' => 369,
            'service' => 'Meta',
            'name' => 'Muse Spark 1.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-spark-1.3',
            'priceIn' => 1.25,
            'inUnit' => 'per1M',
            'priceOut' => 4.25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Spark 1.3 — long-horizon coding and agentic work with a 1M context window. Text, image and document input. Reasoning depth is configurable. Prompts are processed by Meta.',
                'max_tokens' => 32768,
                'params' => ['model' => 'muse-spark-1.3'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.15,
                'reasoning_effort_default' => 'high',
                'meta' => [
                    'family' => 'meta',
                    'context_window' => '1000000',
                    'max_output' => '32768',
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            'id' => 370,
            'service' => 'Meta',
            'name' => 'Muse Spark 1.3 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-spark-1.3',
            'priceIn' => 1.25,
            'inUnit' => 'per1M',
            'priceOut' => 4.25,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Spark 1.3 image understanding — describe images and extract text (OCR-style) via the chat endpoint. Prompts are processed by Meta.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'muse-spark-1.3'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.15,
                'meta' => [
                    'supports_images' => true,
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            'id' => 396,
            'service' => 'Meta',
            'name' => 'Muse Wonder',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-wonder-1.0',
            'priceIn' => 4.00,
            'inUnit' => 'per1M',
            'priceOut' => 20.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Wonder — Meta\'s most capable model for complex coding and long-running agents. 1,048,576-token context. Text and image input. Reasoning depth is configurable. Preview. Prompts are processed by Meta.',
                'max_tokens' => 32768,
                'params' => ['model' => 'muse-wonder-1.0'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.20,
                'reasoning_effort_default' => 'high',
                'meta' => [
                    'family' => 'meta',
                    'context_window' => '1048576',
                    'max_output' => '32768',
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            'id' => 397,
            'service' => 'Meta',
            'name' => 'Muse Wonder (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-wonder-1.0',
            'priceIn' => 4.00,
            'inUnit' => 'per1M',
            'priceOut' => 20.00,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Wonder image understanding — describe images and extract text (OCR-style) via the chat endpoint. Preview. Prompts are processed by Meta.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'muse-wonder-1.0'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.20,
                'meta' => [
                    'supports_images' => true,
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        // Muse Image snapshot 2026-10-13 from https://dev.meta.ai/docs/image-generation
        // and https://dev.meta.ai/docs/pricing-rate-limits. Flat $0.01 per image
        // the API returns, including built-in search. priceIn stays 0 so the
        // per_image path does not bill the prompt a second time.
        [
            'id' => 398,
            'service' => 'Meta',
            'name' => 'Muse Image',
            'tag' => 'text2pic',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-image-1.0',
            'priceIn' => 0,
            'inUnit' => 'perImage',
            'priceOut' => 0.01,
            'outUnit' => 'perImage',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Image — generate a picture from a description, or attach a picture and describe the change. $0.01 per image returned, including built-in web search. Preview. Prompts are processed by Meta.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.01],
                'params' => ['model' => 'muse-image-1.0'],
                'features' => ['image', 'pic2pic'],
                'meta' => [
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        // Muse Voice Transcribe snapshot 2026-10-13 from
        // https://dev.meta.ai/docs/speech-to-text and
        // https://dev.meta.ai/docs/pricing-rate-limits. $0.18 per hour, billed
        // on whole seconds. The file endpoint only; the live WebSocket is not
        // wired. Recordings are converted to 16 kHz mono WAV and capped at 10 minutes.
        [
            'id' => 399,
            'service' => 'Meta',
            'name' => 'Muse Voice Transcribe',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'muse-voice-transcribe-1.0',
            'priceIn' => 0.18,
            'inUnit' => 'perhour',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Meta Muse Voice Transcribe — turn a recording into text. Up to 10 minutes per file. $0.18 per hour of audio. Preview. Audio is processed by Meta.',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'muse-voice-transcribe-1.0'],
                'features' => ['multilingual'],
                'meta' => [
                    'max_audio_seconds' => 600,
                    'host' => 'api.meta.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        // ==================== CEREBRAS (Shared Inference) ====================
        // Snapshot 2026-10-03 from https://inference-docs.cerebras.ai/models/overview
        // (USD per 1M, pay-as-you-go). OpenAI-compatible API at
        // https://api.cerebras.ai/v1. Cached input is billed at the full input
        // rate (no cache discount), so `cache_read_price_per_1M` equals priceIn —
        // without it billing would assume the 0.5x default. Context and output
        // limits are the paid-tier values; the free trial halves the context
        // (65K) and caps output at 32K, which `max_tokens` stays under.
        [
            'id' => 383,
            'service' => 'Cerebras',
            'name' => 'Qwen 3.8 27B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen-3.8-27b',
            'priceIn' => 0.99,
            'inUnit' => 'per1M',
            'priceOut' => 1.49,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.8 27B on Cerebras — dense multimodal model for agentic coding, tool use and research at ~1,850 tokens per second. Text and image input, configurable reasoning (the Thinking toggle turns it off). Prompts are processed by Cerebras (US).',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen-3.8-27b'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.99,
                'reasoning_effort_default' => 'high',
                'meta' => [
                    'context_window' => '131072',
                    'max_output' => '40960',
                    'host' => 'api.cerebras.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            'id' => 384,
            'service' => 'Cerebras',
            'name' => 'Qwen 3.8 27B (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen-3.8-27b',
            'priceIn' => 0.99,
            'inUnit' => 'per1M',
            'priceOut' => 1.49,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.8 27B on Cerebras — image understanding and OCR-style text extraction (PNG and JPEG). Reasoning is switched off for image requests. Prompts are processed by Cerebras (US).',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'qwen-3.8-27b'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.99,
                'meta' => [
                    'supports_images' => true,
                    'host' => 'api.cerebras.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            'id' => 385,
            'service' => 'Cerebras',
            'name' => 'GPT OSS 120B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-oss-120b',
            'priceIn' => 0.35,
            'inUnit' => 'per1M',
            'priceOut' => 0.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT OSS 120B on Cerebras — reasoning model for coding, document Q&A and agentic research at ~3,000 tokens per second. Text only. Reasoning cannot be switched off; the Thinking toggle lowers it to low. Prompts are processed by Cerebras (US).',
                'max_tokens' => 32768,
                'params' => ['model' => 'gpt-oss-120b'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.35,
                'reasoning_effort_default' => 'high',
                'meta' => [
                    'family' => 'openai',
                    'context_window' => '131072',
                    'max_output' => '40960',
                    'license' => 'Apache-2.0',
                    'host' => 'api.cerebras.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            // MEM twin of BID 385, same contract as Groq's BID 220: hidden from
            // the chat picker, offered only in the memory-extraction dropdown.
            'id' => 386,
            'service' => 'Cerebras',
            'name' => 'GPT OSS 120B',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'gpt-oss-120b',
            'priceIn' => 0.35,
            'inUnit' => 'per1M',
            'priceOut' => 0.75,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 4,
            'json' => [
                'description' => 'Cerebras-hosted GPT OSS 120B for memory extraction. ~3,000 tokens per second keeps the post-stream memory pipeline short. Prompts are processed by Cerebras (US).',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'gpt-oss-120b'],
                'cache_read_price_per_1M' => 0.35,
                'meta' => [
                    'context_window' => '131072',
                    'max_output' => '40960',
                    'license' => 'Apache-2.0',
                    'host' => 'api.cerebras.ai',
                    'jurisdiction' => 'US',
                ],
            ],
        ],
        [
            // Snapshot 2026-09-02 (https://platform.claude.com/docs/en/about-claude/models/whats-new-fable-5-1).
            // Claude Fable 5.1 — successor to Claude Fable 5 at the same input/
            // output price. Cache reads are a quarter of Fable 5's rate
            // (0.025x base input vs the standard Anthropic 0.1x), overridden
            // below via `cache_read_price_per_1M`. Adaptive thinking (always
            // on). Does NOT support forced tool_choice ({"type": "any"} /
            // {"type": "tool", ...}) — Anthropic returns a 400
            // invalid_request_error; only "auto" (default) and "none" work.
            // See AnthropicProvider's class docblock for how that's handled.
            'id' => 338,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5.1',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5-1',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5.1 - Anthropic\'s successor to Claude Fable 5 for the most demanding reasoning and long-horizon agentic coding, knowledge work and research. Adaptive thinking (always on). 1M context, 128K max output. Anthropic keeps prompts for 30 days.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-fable-5-1'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '1000000', 'max_output' => '128000'],
                'cache_read_price_per_1M' => 0.25,
            ],
        ],
        [
            'id' => 339,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5.1 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5-1',
            'priceIn' => 10,
            'inUnit' => 'per1M',
            'priceOut' => 50,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5.1 for image analysis and vision tasks. Anthropic keeps prompts for 30 days.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-fable-5-1'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.25,
            ],
        ],
        [
            // Snapshot 2026-11-09 (https://platform.claude.com/docs/en/models/fable-5-2/overview
            // and https://platform.claude.com/docs/en/about-claude/pricing).
            // Claude Fable 5.2 — successor to Fable 5.1. Input $8 / output $40
            // per 1M (down from $10 / $50). Cache reads are 0.025x base input
            // ($0.20), not the Anthropic-wide 0.1x ($0.80), so the row authors
            // `cache_read_price_per_1M`. 5-minute cache writes are 1.25x ($10)
            // and 1-hour writes are 2x ($16); those match the Anthropic
            // defaults, so no write multiplier is authored. Adaptive thinking
            // is always on (thinking.type disabled is a 400). Default effort
            // is high, and xhigh and max are accepted. Forced tool_choice is a
            // 400. Temperature, top_p, and top_k are rejected. Anthropic
            // requires 30-day retention; a zero-retention workspace is a 400.
            'id' => 431,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5.2',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5-2',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5.2 - for demanding reasoning and long-horizon agentic work. Adaptive thinking stays on. 1M context, 128K max output. Anthropic keeps prompts for 30 days. A workspace that stores nothing cannot use this model.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-fable-5-2'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-06-30', 'reasoning_effort_default' => 'high'],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            'id' => 432,
            'service' => 'Anthropic',
            'name' => 'Claude Fable 5.2 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-fable-5-2',
            'priceIn' => 8,
            'inUnit' => 'per1M',
            'priceOut' => 40,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Fable 5.2 for image analysis and vision tasks. Anthropic keeps prompts for 30 days. A workspace that stores nothing cannot use this model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-fable-5-2'],
                'features' => ['vision'],
                'meta' => ['supports_images' => true],
                'cache_read_price_per_1M' => 0.20,
            ],
        ],
        [
            // Snapshot 2026-11-27 (https://platform.claude.com/docs/en/models/overview
            // and https://platform.claude.com/docs/en/about-claude/pricing).
            // Claude Haiku 5.5 — successor to Haiku 4.5 for high-volume,
            // latency-sensitive work (sorting, routing, extraction, summaries).
            // Input $0.10 / output $0.50 per 1M while the prompt is 100,000
            // tokens or fewer; a longer prompt bills the whole request at
            // $0.50 / $2.50 (CONTEXT_PRICING). Cache reads are the Anthropic-wide
            // 0.1x ($0.01), so no `cache_read_price_per_1M` is authored.
            // Adaptive thinking is on when the field is omitted; `disabled` is
            // accepted at effort high or below. Effort low..max, default medium.
            // Forced tool_choice is accepted. Non-default temperature / top_p /
            // top_k and assistant prefill are a 400.
            'id' => 448,
            'service' => 'Anthropic',
            'name' => 'Claude Haiku 5.5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-haiku-5-5',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Haiku 5.5 - Anthropic\'s fastest model, for high-volume tasks such as sorting, extraction and summaries. 1M context, 128K max output. Prompts over 100K tokens cost five times as much.',
                'max_tokens' => 128000,
                'params' => ['model' => 'claude-haiku-5-5'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                // Stated so the long-context tier scales from an authored rate.
                'cache_read_price_per_1M' => 0.01,
                'meta' => ['family' => 'anthropic', 'jurisdiction' => 'US', 'context_window' => '1000000', 'max_output' => '128000', 'knowledge_cutoff' => '2026-06-30', 'reasoning_effort_default' => 'medium'],
            ],
        ],
        [
            'id' => 449,
            'service' => 'Anthropic',
            'name' => 'Claude Haiku 5.5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'claude-haiku-5-5',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Claude Haiku 5.5 for image analysis and vision tasks. Fastest Anthropic vision tier.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'claude-haiku-5-5'],
                'features' => ['vision'],
                // Stated so the long-context tier scales from an authored rate.
                'cache_read_price_per_1M' => 0.01,
                'meta' => ['supports_images' => true, 'context_window' => '1000000'],
            ],
        ],
        [
            'id' => 342,
            'service' => 'Perplexity',
            'name' => 'Sonar',
            'tag' => 'chat',
            // Retired: Sonar Chat Completions support ended. See ModelCatalog::RETIREMENTS[342].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'sonar',
            'priceIn' => 1.00,
            'inUnit' => 'per1M',
            'priceOut' => 1.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Perplexity Sonar — lightweight web-grounded chat. Seeded unselectable; add a Perplexity key under AI infrastructure › Providers & keys, then enable it in the model catalog.',
                'max_tokens' => 8192,
                'params' => ['model' => 'sonar'],
                'features' => ['web_search'],
                'meta' => ['context_window' => '127000', 'max_output' => '8192'],
            ],
        ],
        [
            'id' => 343,
            'service' => 'Perplexity',
            'name' => 'Sonar Pro',
            'tag' => 'chat',
            // Retired with BID 342. See ModelCatalog::RETIREMENTS[343].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'sonar-pro',
            'priceIn' => 3.00,
            'inUnit' => 'per1M',
            'priceOut' => 15.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Perplexity Sonar Pro — deeper web-grounded chat. Seeded unselectable; add a Perplexity key under AI infrastructure › Providers & keys, then enable it in the model catalog.',
                'max_tokens' => 8192,
                'params' => ['model' => 'sonar-pro'],
                'features' => ['web_search'],
                'meta' => ['context_window' => '200000', 'max_output' => '8192'],
            ],
        ],
        [
            'id' => 344,
            'service' => 'OpenAICompatible',
            'name' => 'TEI BGE reranker v2-m3',
            'tag' => 'rerank',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'BAAI/bge-reranker-v2-m3',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Text Embeddings Inference /rerank for BAAI/bge-reranker-v2-m3. Bind an OpenAI-compatible endpoint that advertises the rerank capability. Seeded unselectable; enable after the endpoint is registered.',
                'params' => ['model' => 'BAAI/bge-reranker-v2-m3'],
                'features' => ['rerank'],
            ],
        ],
        [
            'id' => 345,
            'service' => 'jina',
            'name' => 'Jina Reranker v2 Multilingual',
            'tag' => 'rerank',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'jina-reranker-v2-base-multilingual',
            // $0.05 per 1M input tokens since Jina's May 2025 increase (was
            // $0.02) — read from https://api.jina.ai/v1/models on 2026-09-10.
            // LiteLLM caught up on 2026-09-14 and now lists the same rate.
            'priceIn' => 0.05,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Jina rerank API. Seeded unselectable; enable after adding a Jina key on the Reranking tab.',
                'params' => ['model' => 'jina-reranker-v2-base-multilingual'],
                'features' => ['rerank'],
            ],
        ],
        [
            'id' => 346,
            'service' => 'cohere',
            'name' => 'Cohere Rerank v3.5',
            'tag' => 'rerank',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'rerank-v3.5',
            'priceIn' => 2.00,
            'inUnit' => 'per1K',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Cohere rerank v2 API. Seeded unselectable; enable after adding a Cohere key on the Reranking tab.',
                'params' => ['model' => 'rerank-v3.5'],
                'features' => ['rerank'],
                // $2.00 per 1,000 searches. Without this mode the token path
                // would treat per1K as $0.002/token (~1000× the real price).
                'pricing_mode' => 'per_request',
            ],
        ],
        [
            'id' => 347,
            'service' => 'voyage',
            'name' => 'Voyage Rerank 2',
            'tag' => 'rerank',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'rerank-2',
            'priceIn' => 0.05,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Voyage AI rerank API. Seeded unselectable; enable after adding a Voyage key on the Reranking tab.',
                'params' => ['model' => 'rerank-2'],
                'features' => ['rerank'],
            ],
        ],
        // ==================== LIVE VOICE (speech-to-speech) ====================
        // Prices verified 2026-10-12. Voice cost shares the user's monthly
        // budget; there is no minutes quota. See the live-voice plan.
        // GPT-Live bills $0.05/min active and $0.02/min on standby. The sidecar
        // opens WebRTC sessions with a speech wake policy. OpenAI's usage
        // seconds cover active time only; the seconds with inference paused
        // are metered apart and billed on top at `standby_price_in` (same
        // unit as priceIn). Relay sessions never pause.
        [
            'id' => 389,
            'service' => 'OpenAI',
            'name' => 'GPT-Live',
            'tag' => 'voice2voice',
            // Retired: deprecated by OpenAI. See ModelCatalog::RETIREMENTS[389].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'gpt-live-1',
            'priceIn' => 0.05,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-Live. Full-duplex speech-to-speech. Billed per second of the session ($0.05/min active, $0.02/min on standby). Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_second',
                'standby_price_in' => 0.02,
                'params' => ['model' => 'gpt-live-1'],
                'voices' => LiveVoiceRosters::GPT_LIVE,
                'features' => ['live_voice'],
            ],
        ],
        // GPT-Live 1.1: same Live sessions endpoint, context events and
        // per-minute price as GPT-Live, with more accurate transcription and a
        // steadier voice across languages
        // (https://developers.openai.com/api/docs/models/gpt-live-1.1, verified 2026-11-27).
        [
            'id' => 459,
            'service' => 'OpenAI',
            'name' => 'GPT-Live 1.1',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-live-1.1',
            'priceIn' => 0.05,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI GPT-Live 1.1. Full-duplex speech-to-speech for multilingual conversations, with more accurate transcription than GPT-Live. Billed per second of the session ($0.05/min active, $0.02/min on standby). Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_second',
                'standby_price_in' => 0.02,
                'params' => ['model' => 'gpt-live-1.1'],
                'voices' => LiveVoiceRosters::GPT_LIVE,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 390,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Live',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-live',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 4.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Gemini 3.8 Live. Speech-to-speech. Audio is billed per token (about $0.005/min in, $0.018/min out); text uses the prices above. Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_audio_token',
                'audio_price_in_per_1M' => 3.0,
                'audio_price_out_per_1M' => 12.0,
                'params' => ['model' => 'gemini-3.8-live'],
                'voices' => LiveVoiceRosters::GEMINI,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 391,
            'service' => 'OpenAI',
            'name' => 'GPT Realtime 2.1',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-realtime-2.1',
            'priceIn' => 4.0,
            'inUnit' => 'per1M',
            'priceOut' => 24.0,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI Realtime 2.1. Turn-based speech-to-speech. Audio is billed per token ($32 / $64 per 1M, cached audio $0.40); text uses the prices above. Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_audio_token',
                'audio_price_in_per_1M' => 32.0,
                'audio_cache_in_per_1M' => 0.40,
                'audio_price_out_per_1M' => 64.0,
                'params' => ['model' => 'gpt-realtime-2.1'],
                'voices' => LiveVoiceRosters::REALTIME,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 392,
            'service' => 'OpenAI',
            'name' => 'GPT Realtime 2.1 mini',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-realtime-2.1-mini',
            'priceIn' => 0.60,
            'inUnit' => 'per1M',
            'priceOut' => 2.40,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI Realtime 2.1 mini. Turn-based speech-to-speech. Audio is billed per token ($10 / $20 per 1M, cached audio $0.30); text uses the prices above. Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_audio_token',
                'audio_price_in_per_1M' => 10.0,
                'audio_cache_in_per_1M' => 0.30,
                'audio_price_out_per_1M' => 20.0,
                'params' => ['model' => 'gpt-realtime-2.1-mini'],
                'voices' => LiveVoiceRosters::REALTIME,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 393,
            'service' => 'Google',
            'name' => 'Gemini 3.8 Live extended thinking',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.8-live-extended-thinking',
            'priceIn' => 0.75,
            'inUnit' => 'per1M',
            'priceOut' => 4.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Gemini 3.8 Live with extended thinking. Same audio prices as Gemini 3.8 Live (about $0.005/min in, $0.018/min out); text uses the prices above. Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_audio_token',
                'audio_price_in_per_1M' => 3.0,
                'audio_price_out_per_1M' => 12.0,
                'params' => ['model' => 'gemini-3.8-live-extended-thinking'],
                'voices' => LiveVoiceRosters::GEMINI,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 394,
            'service' => 'xAI',
            'name' => 'Grok Voice 3',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            // Pin the version. grok-voice-latest currently aliases this id and
            // moves when xAI ships the next one. Verified 2026-10-15:
            // https://docs.x.ai/developers/model-capabilities/audio/speech-to-speech
            'providerId' => 'grok-voice-3.0',
            'priceIn' => 0.08,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Voice 3.0. Speech-to-speech, same API and price as Grok Voice 2.0: $0.08/min plus $0.004 per text item. Function outputs are free. Answers still come from the user\'s chat model. EU data handling for this model is not confirmed.',
                'pricing_mode' => 'per_second',
                'text_item_price' => 0.004,
                'params' => ['model' => 'grok-voice-3.0'],
                'voices' => LiveVoiceRosters::GROK,
                'features' => ['live_voice'],
            ],
        ],
        [
            'id' => 395,
            'service' => 'Compatible',
            'name' => 'Compatible realtime',
            'tag' => 'voice2voice',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3-omni',
            'priceIn' => 0,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'OpenAI-Realtime-compatible speech-to-speech on an endpoint you run or rent (vLLM-Omni, Azure Realtime, or Qwen Cloud). Off until LIVE_VOICE_COMPATIBLE_WS_URL is set. Synaplan does not add a per-minute price; duration is still recorded. Answers still come from the user\'s chat model.',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'qwen3-omni'],
                'features' => ['live_voice'],
            ],
        ],
        // ==================== SCALEWAY GENERATIVE APIS (Paris) ====================
        // First catalog, 2026-11-09, from the Scaleway console model list.
        // EUR per 1M (or per audio minute) converted to USD at the ECB rate
        // of 2026-11-06: 1 EUR = 1.1165 USD. glm-5.2 is on that list as
        // DEPRECATED and is not seeded. gpt-oss-120b returns its tool calls on
        // Chat Completions since at least 2026-12-10 (six of six runs of
        // three steps); offered as text it answers empty four times in ten.
        // https://www.scaleway.com/en/developers/api/generative-apis
        // https://www.scaleway.com/en/docs/generative-apis/reference-content/supported-models/
        [
            'id' => 427,
            'service' => 'Scaleway',
            'name' => 'GLM 5.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'glm-5.3',
            'priceIn' => 2.0097,
            'inUnit' => 'per1M',
            'priceOut' => 6.1408,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 on Scaleway (Paris) — open-weight model for long coding tasks. Preview. Text only. €1.80 / €5.50 per million tokens.',
                'max_tokens' => 16384,
                'params' => ['model' => 'glm-5.3'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '262144', 'max_output' => '16384', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        [
            'id' => 428,
            'service' => 'Scaleway',
            'name' => 'DeepSeek V4.1 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek-v4.1-flash-1017',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 2.0097,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4.1 Flash on Scaleway (Paris). Preview. Chat, code and images. Cached input is €0.12 per million. Scaleway caps completion at 32768 tokens.',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-v4.1-flash-1017'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.1340,
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        [
            'id' => 429,
            'service' => 'Scaleway',
            'name' => 'DeepSeek V4.1 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek-v4.1-flash-1017',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 2.0097,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4.1 Flash on Scaleway — image understanding. PNG, JPEG and WebP.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'deepseek-v4.1-flash-1017'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.1340,
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 430,
            'service' => 'Scaleway',
            'name' => 'LightOnOCR 3 0.8B',
            'tag' => 'chat',
            // PDF-only OCR. The chat path cannot send a PDF, so it stays out of the picker.
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'lightonocr-3-0.8b',
            'priceIn' => 2.4563,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => 'per1M',
            'quality' => 6,
            'rating' => 1,
            'json' => [
                'description' => 'LightOnOCR 3 0.8B on Scaleway — reads PDFs (English, French and other European languages). Not a general chat model and not a photo model. Output tokens are free. Preview.',
                'max_tokens' => 8192,
                'params' => ['model' => 'lightonocr-3-0.8b'],
                'features' => ['ocr', 'multilingual'],
                'meta' => ['host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true, 'input' => 'pdf'],
            ],
        ],
        [
            'id' => 408,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.8 27B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.8-27b',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 3.6845,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.8 27B on Scaleway (Paris) — agentic coding, tools and images. Preview. Cached input is €0.12 per million.',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen3.8-27b'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.1340,
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        [
            'id' => 409,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.8 27B (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.8-27b',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 3.6845,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.8 27B on Scaleway — image understanding. PNG, JPEG and GIF.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'qwen3.8-27b'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.1340,
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 410,
            'service' => 'Scaleway',
            'name' => 'Gemma 4 26B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemma-4-26b-a4b-it',
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 0.5583,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Gemma 4 26B A4B on Scaleway (Paris) — chat, code and images. Preview. €0.25 / €0.50 per million tokens.',
                'max_tokens' => 32768,
                'params' => ['model' => 'gemma-4-26b-a4b-it'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        [
            'id' => 411,
            'service' => 'Scaleway',
            'name' => 'Gemma 4 26B (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemma-4-26b-a4b-it',
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 0.5583,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Gemma 4 26B on Scaleway — image understanding. PNG, JPEG, WEBP and non-animated GIF.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'gemma-4-26b-a4b-it'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 412,
            'service' => 'Scaleway',
            'name' => 'Mistral Medium 3.5',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-medium-3.5-128b',
            'priceIn' => 1.6748,
            'inUnit' => 'per1M',
            'priceOut' => 8.3738,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Mistral Medium 3.5 128B on Scaleway (Paris). Preview. Chat, code and images. Serverless context is 180k during preview.',
                'max_tokens' => 16384,
                'params' => ['model' => 'mistral-medium-3.5-128b'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '180000', 'max_output' => '16384', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        [
            'id' => 413,
            'service' => 'Scaleway',
            'name' => 'Mistral Medium 3.5 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-medium-3.5-128b',
            'priceIn' => 1.6748,
            'inUnit' => 'per1M',
            'priceOut' => 8.3738,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Mistral Medium 3.5 on Scaleway — image understanding.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'mistral-medium-3.5-128b'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 414,
            'service' => 'Scaleway',
            'name' => 'Whisper Large v3',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'whisper-large-v3',
            'priceIn' => 0.0033,
            'inUnit' => 'permin',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Whisper Large v3 on Scaleway (Paris). €0.003 per audio minute. Files up to 25 MB.',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'whisper-large-v3', 'file' => '*LOCALFILEPATH*'],
                'features' => ['multilingual'],
                'meta' => ['host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 415,
            'service' => 'Scaleway',
            'name' => 'Llama 3.3 70B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'llama-3.3-70b-instruct',
            'priceIn' => 1.0049,
            'inUnit' => 'per1M',
            'priceOut' => 1.0049,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Llama 3.3 70B Instruct on Scaleway (Paris). Text only. Serverless context is 100k.',
                'max_tokens' => 16384,
                'params' => ['model' => 'llama-3.3-70b-instruct'],
                'features' => ['tool_use', 'multilingual'],
                'meta' => ['context_window' => '100000', 'max_output' => '16384', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 416,
            'service' => 'Scaleway',
            'name' => 'Qwen3 235B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3-235b-a22b-instruct-2507',
            'priceIn' => 0.8374,
            'inUnit' => 'per1M',
            'priceOut' => 2.5121,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3 235B A22B Instruct on Scaleway (Paris). Text and tools. 250k context.',
                'max_tokens' => 16384,
                'params' => ['model' => 'qwen3-235b-a22b-instruct-2507'],
                'features' => ['tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '250000', 'max_output' => '16384', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 417,
            'service' => 'Scaleway',
            'name' => 'Qwen3 Embedding 8B',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3-embedding-8b',
            'priceIn' => 0.1117,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen3 Embedding 8B on Scaleway (Paris). 4096 dimensions, 32k input. Not the platform search index (that stays bge-m3).',
                'params' => ['model' => 'qwen3-embedding-8b'],
                'meta' => ['dimensions' => 4096, 'context_window' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 418,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.6 35B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.6-35b-a3b',
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 1.6748,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.6 35B A3B on Scaleway (Paris). Chat, code and images. €0.25 / €1.50 per million tokens.',
                'max_tokens' => 32768,
                'params' => ['model' => 'qwen3.6-35b-a3b'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 419,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.6 35B (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.6-35b-a3b',
            'priceIn' => 0.2791,
            'inUnit' => 'per1M',
            'priceOut' => 1.6748,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.6 35B on Scaleway — image understanding. PNG, JPEG and GIF.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'qwen3.6-35b-a3b'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 420,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.5 397B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.5-397b-a17b',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 4.0194,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.5 397B A17B on Scaleway (Paris). Chat, code and images. 250k context.',
                'max_tokens' => 16384,
                'params' => ['model' => 'qwen3.5-397b-a17b'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '250000', 'max_output' => '16384', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 421,
            'service' => 'Scaleway',
            'name' => 'Qwen 3.5 397B (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'qwen3.5-397b-a17b',
            'priceIn' => 0.6699,
            'inUnit' => 'per1M',
            'priceOut' => 4.0194,
            'outUnit' => 'per1M',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.5 397B on Scaleway — image understanding.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'qwen3.5-397b-a17b'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'meta' => ['supports_images' => true, 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 422,
            'service' => 'Scaleway',
            'name' => 'Mistral Small 3.2',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'mistral-small-3.2-24b-instruct-2506',
            'priceIn' => 0.1675,
            'inUnit' => 'per1M',
            'priceOut' => 0.3908,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Mistral Small 3.2 24B on Scaleway (Paris). Chat and tools. €0.15 / €0.35 per million tokens. 128k context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'mistral-small-3.2-24b-instruct-2506'],
                'features' => ['tool_use', 'code', 'multilingual'],
                'meta' => ['context_window' => '128000', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 423,
            'service' => 'Scaleway',
            'name' => 'GPT OSS 120B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gpt-oss-120b',
            'priceIn' => 0.1675,
            'inUnit' => 'per1M',
            'priceOut' => 0.6699,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'GPT OSS 120B on Scaleway (Paris). Text chat and tools. 128k context.',
                'max_tokens' => 32768,
                'params' => ['model' => 'gpt-oss-120b'],
                'features' => ['reasoning', 'tool_use', 'multilingual'],
                'meta' => ['context_window' => '131072', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 424,
            'service' => 'Scaleway',
            'name' => 'GPT OSS 120B',
            'tag' => 'mem',
            'selectable' => 0,
            'active' => 1,
            'providerId' => 'gpt-oss-120b',
            'priceIn' => 0.1675,
            'inUnit' => 'per1M',
            'priceOut' => 0.6699,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'GPT OSS 120B on Scaleway for memory extraction. Hidden from the chat picker.',
                'max_tokens' => 4096,
                'is_system' => true,
                'params' => ['model' => 'gpt-oss-120b'],
                'meta' => ['context_window' => '131072', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            'id' => 425,
            'service' => 'Scaleway',
            'name' => 'BGE Multilingual Gemma2',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'bge-multilingual-gemma2',
            'priceIn' => 0.1117,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'BGE Multilingual Gemma2 on Scaleway (Paris). 3584 dimensions, 8k input. Not the platform search index (that stays bge-m3).',
                'params' => ['model' => 'bge-multilingual-gemma2'],
                'meta' => ['dimensions' => 3584, 'context_window' => '8192', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR'],
            ],
        ],
        [
            // Euro list (€0.40 / €0.80, cached €0.08) converted at the ECB rate
            // in the section comment. LiteLLM stores those euros as dollars;
            // LITELLM_DEVIATIONS pins that pair (#2957).
            'id' => 426,
            'service' => 'Scaleway',
            'name' => 'DeepSeek V4 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek-v4-flash-0731',
            'priceIn' => 0.4466,
            'inUnit' => 'per1M',
            'priceOut' => 0.8932,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4 Flash (0731) on Scaleway (Paris). Preview. Chat and code, no images. Cached input is €0.08 per million.',
                'max_tokens' => 32768,
                'params' => ['model' => 'deepseek-v4-flash-0731'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.0893,
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'api.scaleway.ai', 'jurisdiction' => 'FR', 'preview' => true],
            ],
        ],
        // ==================== LLMTR (Turkey) ====================
        // First-party rows under llmtr/, hosted in Turkey. Prices from
        // GET https://llmtr.com/v1/models on 2026-11-21 (USD per token → per1M).
        // The same key also lists global providers (moonshot/, zai/, …); those
        // are not seeded here. Trendyol Asure did not accept tools; LLMTR shut
        // it down on 2026-11-30. See ModelCatalog::RETIREMENTS[444].
        // https://llmtr.com/docs/en/gateway/llmtr-gemma/
        [
            'id' => 441,
            'service' => 'LLMTR',
            'name' => 'Gemma 4',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'llmtr/gemma-4',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 5.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Gemma 4 26B-A4B on LLMTR hardware in Turkey. Tools, optional reasoning (off unless asked) and images as base64. 128K context. $2 / $5 per million tokens; cached input is $0.50.',
                'max_tokens' => 16384,
                'params' => ['model' => 'llmtr/gemma-4'],
                'features' => ['vision', 'reasoning', 'tool_use', 'multilingual'],
                'cache_read_price_per_1M' => 0.50,
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'host' => 'llmtr.com', 'jurisdiction' => 'TR'],
            ],
        ],
        [
            'id' => 442,
            'service' => 'LLMTR',
            'name' => 'Gemma 4 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'llmtr/gemma-4',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 5.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Gemma 4 on LLMTR — image understanding. Images must be base64 data URLs; a remote https address is rejected.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'llmtr/gemma-4'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.50,
                'meta' => ['supports_images' => true, 'host' => 'llmtr.com', 'jurisdiction' => 'TR'],
            ],
        ],
        [
            'id' => 443,
            'service' => 'LLMTR',
            'name' => 'Qwen 3.8 27B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'llmtr/qwen3-8-27b',
            'priceIn' => 5.00,
            'inUnit' => 'per1M',
            'priceOut' => 7.00,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen 3.8 27B on LLMTR hardware in Turkey — agents, code and long documents. Tools and JSON schema. Text only. 262K context. $5 / $7 per million tokens; cached input is $1.25.',
                'max_tokens' => 32768,
                'params' => ['model' => 'llmtr/qwen3-8-27b'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 1.25,
                'meta' => ['context_window' => '262144', 'max_output' => '32768', 'host' => 'llmtr.com', 'jurisdiction' => 'TR'],
            ],
        ],
        [
            'id' => 444,
            'service' => 'LLMTR',
            'name' => 'Trendyol Asure 12B',
            'tag' => 'chat',
            // Retired: LLMTR shut the model down. See
            // ModelCatalog::RETIREMENTS[444].
            'selectable' => 0,
            'active' => 0,
            'providerId' => 'llmtr/trendyol-asure-12b',
            'priceIn' => 0.10,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 6,
            'rating' => 1,
            'json' => [
                'description' => 'Trendyol Asure 12B on LLMTR hardware in Turkey — Turkish chat, RAG and commerce text, and it can read images. No tool calling. 40K context. $0.10 / $0.50 per million tokens.',
                'max_tokens' => 8192,
                'params' => ['model' => 'llmtr/trendyol-asure-12b'],
                'features' => ['vision', 'multilingual'],
                'cache_read_price_per_1M' => 0.025,
                'meta' => ['context_window' => '40960', 'max_output' => '8192', 'host' => 'llmtr.com', 'jurisdiction' => 'TR'],
            ],
        ],
        [
            'id' => 445,
            'service' => 'LLMTR',
            'name' => 'Muse Glimmer 30B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'llmtr/muse-glimmer-30b-tr',
            'priceIn' => 2.00,
            'inUnit' => 'per1M',
            'priceOut' => 5.00,
            'outUnit' => 'per1M',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Muse Glimmer 30B on LLMTR hardware in Turkey — agents and reasoning, and it can read images. Reasoning stays on. Tools. 128K context. $2 / $5 per million tokens; cached input is $0.50.',
                'max_tokens' => 16384,
                'params' => ['model' => 'llmtr/muse-glimmer-30b-tr'],
                'features' => ['vision', 'reasoning', 'tool_use', 'multilingual'],
                'cache_read_price_per_1M' => 0.50,
                'meta' => ['context_window' => '131072', 'max_output' => '16384', 'host' => 'llmtr.com', 'jurisdiction' => 'TR'],
            ],
        ],
        // ==================== TENSORX (EU) ====================
        // Hosted in the EU; TensorX says it keeps no prompt data. Prices from
        // GET https://api.tensorx.ai/v1/models on 2026-12-10 (USD per million;
        // reasoning tokens bill as output). The same key lists eight more chat
        // models (DeepSeek, Kimi, MiniMax, Qwen); they are not seeded here.
        // `strict: true` is accepted and not enforced. 60 requests per minute
        // per key. https://docs.tensorx.ai/
        [
            'id' => 461,
            'service' => 'TensorX',
            'name' => 'GLM 5.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'z-ai/glm-5.3',
            'priceIn' => 1.75,
            'inUnit' => 'per1M',
            'priceOut' => 4.50,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 on TensorX, hosted in the EU with no prompt data kept — agents, code and long documents. Tools and reasoning. Text only. 1M context. $1.75 / $4.50 per million tokens; cached input is $0.4375.',
                'max_tokens' => 64000,
                'params' => ['model' => 'z-ai/glm-5.3'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 0.4375,
                'meta' => ['context_window' => '1048576', 'max_output' => '64000', 'host' => 'api.tensorx.ai', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 462,
            'service' => 'TensorX',
            'name' => 'GLM 5.3 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'z-ai/glm-5.3-flash',
            'priceIn' => 0.20,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 Flash on TensorX, hosted in the EU with no prompt data kept — the fast, low-cost model for everyday chat and summaries. Tools, reasoning and images. 1M context. $0.20 / $0.50 per million tokens; cached input is $0.05.',
                'max_tokens' => 64000,
                'params' => ['model' => 'z-ai/glm-5.3-flash'],
                'features' => ['vision', 'reasoning', 'tool_use', 'multilingual'],
                'cache_read_price_per_1M' => 0.05,
                'meta' => ['context_window' => '1048576', 'max_output' => '64000', 'host' => 'api.tensorx.ai', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 463,
            'service' => 'TensorX',
            'name' => 'GLM 5.3 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'z-ai/glm-5.3-flash',
            'priceIn' => 0.20,
            'inUnit' => 'per1M',
            'priceOut' => 0.50,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 Flash on TensorX — image understanding, hosted in the EU with no prompt data kept.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'z-ai/glm-5.3-flash'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.05,
                'meta' => ['supports_images' => true, 'host' => 'api.tensorx.ai', 'jurisdiction' => 'EU'],
            ],
        ],
        // ==================== HETZNER (Germany, Finland) ====================
        // Hetzner Inference API: Hetzner keeps no prompts or answers and trains
        // on none. Prices from https://www.hetzner.com/ai/inference-api on
        // 2026-12-16 (EUR per million excl. VAT), converted at the ECB rate the
        // Scaleway rows use (1 EUR = 1.1165 USD); reasoning tokens bill as
        // output. Ids and context windows from GET /v1/models the same day.
        // 100 requests per minute per model and token, 65,536 output tokens.
        // https://docs.hetzner.com/ai/inference-api/
        [
            'id' => 469,
            'service' => 'Hetzner',
            'name' => 'GLM 5.3',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3',
            'priceIn' => 0.7034,
            'inUnit' => 'per1M',
            'priceOut' => 2.8136,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 on Hetzner, hosted in Germany and Finland with no prompts kept — agents, code and long documents. Tools and reasoning. Text only. 1M context. €0.63 / €2.52 per million tokens excl. VAT; cached input €0.158.',
                'max_tokens' => 65536,
                'params' => ['model' => 'zai-org/GLM-5.3'],
                'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                'reasoning_effort_default' => 'high',
                'cache_read_price_per_1M' => 0.1764,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536', 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 470,
            'service' => 'Hetzner',
            'name' => 'GLM 5.3 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3-Flash',
            'priceIn' => 0.1117,
            'inUnit' => 'per1M',
            'priceOut' => 0.4466,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 Flash on Hetzner, hosted in Germany and Finland with no prompts kept — the fast, low-cost model for everyday chat and summaries. Tools, reasoning and images. 1M context. €0.10 / €0.40 per million tokens excl. VAT; cached input €0.025.',
                'max_tokens' => 65536,
                'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                'features' => ['vision', 'reasoning', 'tool_use', 'multilingual'],
                'reasoning_effort_default' => 'high',
                'cache_read_price_per_1M' => 0.0279,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536', 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 471,
            'service' => 'Hetzner',
            'name' => 'GLM 5.3 Flash (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'zai-org/GLM-5.3-Flash',
            'priceIn' => 0.1117,
            'inUnit' => 'per1M',
            'priceOut' => 0.4466,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.3 Flash on Hetzner — image understanding, hosted in Germany and Finland with no prompts kept.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 0.0279,
                'meta' => ['supports_images' => true, 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 472,
            'service' => 'Hetzner',
            'name' => 'Bienenelfe 1',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'Aleph-Alpha/Bienenelfe-1',
            'priceIn' => 0.0782,
            'inUnit' => 'per1M',
            'priceOut' => 0.3126,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'Bienenelfe 1 by Aleph Alpha on Hetzner, made for German and English, hosted in Germany and Finland with no prompts kept. Tools and reasoning. Text only. 262k context. €0.07 / €0.28 per million tokens excl. VAT; cached input €0.018.',
                'max_tokens' => 65536,
                'params' => ['model' => 'Aleph-Alpha/Bienenelfe-1'],
                'features' => ['reasoning', 'tool_use', 'multilingual'],
                'reasoning_effort_default' => 'medium',
                'cache_read_price_per_1M' => 0.0201,
                'meta' => ['context_window' => '262144', 'max_output' => '65536', 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 473,
            'service' => 'Hetzner',
            'name' => 'Qwen4 35B',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'Qwen/Qwen4-35B-A3B',
            'priceIn' => 0.0614,
            'inUnit' => 'per1M',
            'priceOut' => 0.3684,
            'outUnit' => 'per1M',
            'quality' => 6,
            'rating' => 1,
            'json' => [
                'description' => 'Qwen4 35B on Hetzner, hosted in Germany and Finland with no prompts kept — low-cost chat, code and images. Best in English: in other languages it can slip in Chinese words (Hetzner says so); for German use Bienenelfe 1. 1M context. €0.055 / €0.33 per million tokens excl. VAT; cached input €0.01.',
                'max_tokens' => 65536,
                'params' => ['model' => 'Qwen/Qwen4-35B-A3B'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code'],
                'reasoning_effort_default' => 'low',
                'cache_read_price_per_1M' => 0.0112,
                'meta' => ['context_window' => '1048576', 'max_output' => '65536', 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        [
            'id' => 474,
            'service' => 'Hetzner',
            'name' => 'BGE M3',
            'tag' => 'vectorize',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'BAAI/bge-m3',
            'priceIn' => 0.0112,
            'inUnit' => 'per1M',
            'priceOut' => 0,
            'outUnit' => '-',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'BGE M3 on Hetzner, hosted in Germany and Finland with no texts kept. 1024 dimensions, 8k input, 100+ languages — the same model as the local bge-m3 index. €0.01 per million tokens excl. VAT.',
                'params' => ['model' => 'BAAI/bge-m3'],
                'meta' => ['dimensions' => 1024, 'context_window' => '8192', 'host' => 'inference.hetzner.com', 'jurisdiction' => 'EU'],
            ],
        ],
        // ==================== OPENROUTER ====================
        // OpenRouter picks the host per request among those it lists as
        // keeping no prompt data (OpenRouterProvider::routingPolicy()), so no
        // row names a jurisdiction. A row's price is the highest any such
        // host listed on 2026-12-10 (GET /api/v1/endpoints/zdr, USD per
        // million): a cheaper host may answer, a dearer one never does while
        // the list holds. Cache prices differ per host, so the cache-read
        // price is the input price: without one, cached input would bill at
        // the default half rate. Every other OpenRouter model reaches people
        // through the model library.
        [
            'id' => 464,
            'service' => 'OpenRouter',
            'name' => 'GLM 5.4',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'z-ai/glm-5.4',
            'priceIn' => 1.40,
            'inUnit' => 'per1M',
            'priceOut' => 4.40,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.4 via OpenRouter — agents, code and long documents. Tools, reasoning and images. 1M context. OpenRouter picks a host that keeps no prompt data; hosts may be outside the EU. Up to $1.40 / $4.40 per million tokens.',
                'max_tokens' => 64000,
                'params' => ['model' => 'z-ai/glm-5.4'],
                'features' => ['vision', 'reasoning', 'tool_use', 'code', 'multilingual'],
                'cache_read_price_per_1M' => 1.40,
                'meta' => ['context_window' => '1048576', 'max_output' => '64000', 'host' => 'openrouter.ai'],
            ],
        ],
        [
            'id' => 465,
            'service' => 'OpenRouter',
            'name' => 'DeepSeek V4.1 Flash',
            'tag' => 'chat',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'deepseek/deepseek-v4.1-flash',
            'priceIn' => 0.58,
            'inUnit' => 'per1M',
            'priceOut' => 2.40,
            'outUnit' => 'per1M',
            'quality' => 7,
            'rating' => 1,
            'json' => [
                'description' => 'DeepSeek V4.1 Flash via OpenRouter — the fast, low-cost model for everyday chat, served by many hosts. Tools, reasoning and images. 1M context. OpenRouter picks a host that keeps no prompt data; hosts may be outside the EU. Up to $0.58 / $2.40 per million tokens.',
                'max_tokens' => 64000,
                'params' => ['model' => 'deepseek/deepseek-v4.1-flash'],
                'features' => ['vision', 'reasoning', 'tool_use', 'multilingual'],
                'cache_read_price_per_1M' => 0.58,
                'meta' => ['context_window' => '1048576', 'max_output' => '64000', 'host' => 'openrouter.ai'],
            ],
        ],
        [
            'id' => 466,
            'service' => 'OpenRouter',
            'name' => 'GLM 5.4 (Vision)',
            'tag' => 'pic2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'z-ai/glm-5.4',
            'priceIn' => 1.40,
            'inUnit' => 'per1M',
            'priceOut' => 4.40,
            'outUnit' => 'per1M',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'GLM 5.4 via OpenRouter — image understanding. OpenRouter picks a host that keeps no prompt data; hosts may be outside the EU.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'z-ai/glm-5.4'],
                'features' => ['vision', 'ocr', 'multilingual'],
                'cache_read_price_per_1M' => 1.40,
                'meta' => ['supports_images' => true, 'host' => 'openrouter.ai'],
            ],
        ],
        // ==================== loopling (https://loopling.ai/developers) ====================
        // priceOut = the 720p rate; json.resolution_prices overrides it. The
        // API reports what a finished clip was charged, and that is billed.
        [
            'id' => 487,
            'service' => 'loopling',
            'name' => 'HappyWan',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'happywan',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.077,
            'outUnit' => 'persec',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'HappyWan via loopling - text-to-video and image-to-video, 2-45 seconds. 480p: $0.0385/sec, 720p: $0.077/sec, 1080p: $0.154/sec.',
                'params' => ['model' => 'happywan'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['480p', '720p', '1080p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '480p' => 0.0385,
                    '720p' => 0.077,
                    '1080p' => 0.154,
                ],
                'default_duration' => 8,
                'min_duration' => 2,
                'max_duration' => 45,
            ],
        ],
        [
            'id' => 488,
            'service' => 'loopling',
            'name' => 'Seedance 2.6',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'seedance-2.6',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.169,
            'outUnit' => 'persec',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Seedance 2.6 via loopling - text-to-video and image-to-video, 4-30 seconds. 720p: $0.169/sec, 1080p: $0.479/sec, 4K: $0.7783/sec.',
                'params' => ['model' => 'seedance-2.6'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['720p', '1080p', '4K'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '720p' => 0.169,
                    '1080p' => 0.479,
                    '4K' => 0.7783,
                ],
                'default_duration' => 8,
                'min_duration' => 4,
                'max_duration' => 30,
            ],
        ],
        [
            'id' => 489,
            'service' => 'loopling',
            'name' => 'Seedance 2.6 Flash',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'seedance-2.6-flash',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.0781,
            'outUnit' => 'persec',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'Seedance 2.6 Flash via loopling - text-to-video and image-to-video, 4-30 seconds. 480p: $0.0384/sec, 720p: $0.0781/sec, 1080p: $0.1571/sec.',
                'params' => ['model' => 'seedance-2.6-flash'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['480p', '720p', '1080p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '480p' => 0.0384,
                    '720p' => 0.0781,
                    '1080p' => 0.1571,
                ],
                'default_duration' => 8,
                'min_duration' => 4,
                'max_duration' => 30,
            ],
        ],
        [
            'id' => 490,
            'service' => 'loopling',
            'name' => 'PixVerse V7',
            'tag' => 'text2vid',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'pixverse-v7',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.054,
            'outUnit' => 'persec',
            'quality' => 8,
            'rating' => 1,
            'json' => [
                'description' => 'PixVerse V7 via loopling - text-to-video and image-to-video, 4-60 seconds. 480p: $0.027/sec, 720p: $0.054/sec, 1080p: $0.108/sec.',
                'params' => ['model' => 'pixverse-v7'],
                'pricing_mode' => 'per_second',
                'allowed_resolutions' => ['480p', '720p', '1080p'],
                'default_resolution' => '720p',
                'resolution_prices' => [
                    '480p' => 0.027,
                    '720p' => 0.054,
                    '1080p' => 0.108,
                ],
                'default_duration' => 8,
                'min_duration' => 4,
                'max_duration' => 60,
            ],
        ],
    ];
}
