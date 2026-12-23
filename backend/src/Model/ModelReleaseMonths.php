<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The month each catalog model was first released by its maker, shown next to
 * the provider in every model picker ("Anthropic · Sep 2026").
 *
 * Keyed by the catalog short key (service:providerId, lower case). The month
 * is the model's own public release (API launch or open-weight publication),
 * not the day a host started serving it, so one model hosted by several
 * providers carries the same month everywhere. A model with no reliable
 * source is left out and shows no date. ModelReleaseMonthsTest fails when an
 * active catalog model has neither a month here nor a place in UNKNOWN.
 */
final class ModelReleaseMonths
{
    /**
     * Active catalog models whose release month has no reliable public source.
     * They show the provider alone.
     */
    public const UNKNOWN = [
        // A tier of Higgsfield DoP with no published launch date of its own.
        'higgsfield:higgsfield-ai/dop/lite',
    ];

    /** Each month with the source it was checked against (researched 2026-12-18). */
    private const MONTHS = [
        'a2agent:deepseek-v4-flash' => '2026-04', // https://api-docs.deepseek.com/news/news260424
        'a2agent:deepseek-v4-pro' => '2026-04', // https://api-docs.deepseek.com/news/news260424
        'a2agent:minimax-m3' => '2026-06', // https://minimax.io/blog/minimax-m3
        'a2agent:qwen3.8-flash' => '2026-08', // https://www.alibabacloud.com/blog/alibaba-releases-qwen3-8-flash-with-innovative-model-architecture-delivering-optimal-price-performance_603503
        'a2agent:qwen3.8-max' => '2026-07', // https://siliconangle.com/2026/07/19/alibaba-previews-qwen3-8-claims-second-claude-fable-5
        'anthropic:claude-fable-5' => '2026-06', // https://www.macrumors.com/2026/06/09/anthropic-fable-5
        'anthropic:claude-fable-5-1' => '2026-09', // https://claude.com/changelog/claude-fable-5-1-and-mythos-5-1
        'anthropic:claude-fable-5-2' => '2026-11', // https://platform.claude.com/docs/en/models/fable-5-2/whats-new-fable-5-2
        'anthropic:claude-haiku-5-5' => '2026-10', // https://www.anthropic.com/news/claude-haiku-5-5
        'anthropic:claude-opus-4-8' => '2026-05', // https://www.anthropic.com/news/claude-opus-4-8
        'anthropic:claude-opus-5' => '2026-07', // https://techcrunch.com/2026/07/24/anthropic-launches-opus-5
        'anthropic:claude-opus-5-5' => '2026-09', // https://www.anthropic.com/news/claude-opus-5-5
        'anthropic:claude-opus-5-6' => '2026-12', // https://platform.claude.com/docs/en/models/opus-5-6/overview
        'anthropic:claude-sonnet-5' => '2026-06', // https://techcrunch.com/2026/06/30/anthropic-launches-claude-sonnet-5-as-a-cheaper-way-to-run-agents
        'anthropic:claude-sonnet-5-5' => '2026-09', // https://thenewstack.io/claude-sonnet-55-launch
        'anthropic:claude-sonnet-5-6' => '2026-12', // https://platform.claude.com/docs/en/models/sonnet-5-6/overview
        'cerebras:gpt-oss-120b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'cerebras:qwen-3.8-27b' => '2026-08', // https://www.alibabacloud.com/blog/alibaba-unveils-qwen3-8-27b_603463
        'cloudflare:@cf/baai/bge-m3' => '2024-01', // https://huggingface.co/BAAI/bge-m3
        'cloudflare:@cf/qwen/qwen3-embedding-0.6b' => '2025-06', // https://qwenlm.github.io/blog/qwen3-embedding
        'cohere:rerank-v3.5' => '2024-12', // https://docs.cohere.com/changelog/rerank-v3.5
        'compatible:qwen3-omni' => '2025-09', // https://github.com/QwenLM/Qwen3-Omni
        'google:gemini-3-pro-image' => '2025-11', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.1-flash-image' => '2026-02', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.1-flash-lite-image' => '2026-06', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.5-flash-lite' => '2026-07', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.5-transcribe' => '2026-08', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.6-flash' => '2026-07', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.8-flash' => '2026-09', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.8-flash-lite-tts' => '2026-09', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.8-flash-tts' => '2026-09', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.8-live' => '2026-09', // https://aistudio.google.com/docs/changelog
        'google:gemini-3.8-live-extended-thinking' => '2026-09', // https://aistudio.google.com/docs/changelog
        'google:gemini-4-carbon' => '2026-11', // https://aistudio.google.com/docs/changelog
        'google:gemini-4-hydrogen' => '2026-11', // https://aistudio.google.com/docs/changelog
        'google:gemini-4-neon' => '2026-11', // https://aistudio.google.com/docs/changelog
        'google:gemini-nano-banana-2.1' => '2026-10', // https://aistudio.google.com/docs/changelog
        'google:gemini-nano-banana-3' => '2026-12', // https://aistudio.google.com/docs/changelog
        'google:gemini-omni-1.2-flash' => '2026-11', // https://aistudio.google.com/docs/changelog
        'groq:openai/gpt-oss-120b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'groq:openai/gpt-oss-20b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'groq:qwen/qwen3.6-27b' => '2026-04', // https://rits.shanghai.nyu.edu/ai/qwen3-6-27b-a-dense-27b-model-that-beats-a-397b-moe-on-coding
        'groq:qwen/qwen3.8-27b' => '2026-08', // https://www.alibabacloud.com/blog/alibaba-unveils-qwen3-8-27b_603463
        'groq:whisper-large-v3' => '2023-11', // https://huggingface.co/openai/whisper-large-v3
        'groq:whisper-large-v3-turbo' => '2024-10', // https://huggingface.co/openai/whisper-large-v3-turbo
        'hetzner:aleph-alpha/bienenelfe-1' => '2026-10', // https://innfactory.ai/en/ai-models/aleph-alpha-bienenelfe
        'hetzner:baai/bge-m3' => '2024-01', // https://huggingface.co/BAAI/bge-m3
        'hetzner:qwen/qwen4-35b-a3b' => '2026-12', // https://technode.com/2026/12/04/alibaba-opens-qwen4-35b-a3b-with-multimodal-input-and-million-token-context
        'hetzner:zai-org/glm-5.3' => '2026-08', // https://thenewstack.io/glm-5-3-post-training-coding
        'hetzner:zai-org/glm-5.3-flash' => '2026-08', // https://huggingface.co/zai-org/GLM-5.3-Flash
        'higgsfield:higgsfield-ai/dop/standard' => '2025-03', // https://higgsfield.ai/blog/Introducing-Higgsfield-DoP-preview
        'higgsfield:higgsfield-ai/dop/turbo' => '2025-04', // https://higgsfield.ai/blog/Higgsfield-Fastest-Model-Yet-Introducing-Turbo
        'higgsfield:higgsfield-ai/soul/standard' => '2025-06', // https://higgsfield.ai/blog/Higgsfield-SOUL-Turns-Prompts-Into-Fashion-Ready-Shots
        'higgsfield:kling-video/v2.1/master/image-to-video' => '2025-05', // https://cgworld.jp/flashnews/01-202506-Kling-21.html
        'higgsfield:kling-video/v2.1/pro/image-to-video' => '2025-05', // https://www.bloomberg.com/news/articles/2025-05-29/kuaishou-releases-faster-and-better-video-generation-ai-tool
        'higgsfield:reve/text-to-image' => '2025-03', // https://venturebeat.com/ai/the-new-best-ai-image-generation-model-is-here-say-hello-to-reve-image-1-0
        'huggingface:moonshotai/kimi-k2.6-deepinfra' => '2026-04', // https://siliconangle.com/2026/04/20/moonshot-ai-releases-kimi-k2-6-model-1t-parameters-attention-optimizations
        'huggingface:moonshotai/kimi-k3-deepinfra' => '2026-07', // https://fortune.com/2026/07/16/moonshots-kimi-k3-pushes-chinese-ai-into-fable-level-territory
        'huggingface:moonshotai/kimi-k3.1-pro-together' => '2026-10', // https://unite.ai/moonshot-ai-releases-kimi-k3-1-pro-first-model-in-new-k3-1-series
        'jina:jina-reranker-v2-base-multilingual' => '2024-06', // https://jina.ai/news/jina-reranker-v2-for-agentic-rag-ultra-fast-multilingual-function-calling-and-code-search
        'llmtr:llmtr/gemma-4' => '2026-04', // https://blog.google/innovation-and-ai/technology/developers-tools/gemma-4
        'llmtr:llmtr/muse-glimmer-30b-tr' => '2026-08', // https://huggingface.co/blog/muse-glimmer
        'llmtr:llmtr/qwen3-8-27b' => '2026-08', // https://www.alibabacloud.com/blog/alibaba-unveils-qwen3-8-27b_603463
        'loopling:happywan' => '2026-12', // https://openrouter.ai/alibaba/happywan
        'loopling:pixverse-v7' => '2026-12', // https://pixverse.ai/en/blog/pixverse-unveils-v7
        'loopling:seedance-2.6' => '2026-12', // https://dreamina.capcut.com/seedance/seedance-2-6
        'loopling:seedance-2.6-flash' => '2026-12', // https://openrouter.ai/bytedance/seedance-2.6-flash
        'meta:muse-image-1.0' => '2026-07', // https://about.fb.com/news/2026/07/introducing-muse-image
        'meta:muse-spark-1.3' => '2026-09', // https://research.meta.ai/blog/introducing-muse-spark-1-3
        'meta:muse-voice-transcribe-1.0' => '2026-09', // https://9to5mac.com/2026/09/01/meta-launches-muse-voice-transcribe-for-real-time-voice-dictation-on-mac
        'meta:muse-wonder-1.0' => '2026-10', // https://letsdatascience.com/news/meta-launches-muse-wonder-and-muse-wonder-full-for-agentic-t-41113cca
        'mistral:mistral-5-flash' => '2026-12', // https://docs.mistral.ai/resources/release-notes/2026-12-17-mistral-5-nano-and-flash-public-preview
        'mistral:mistral-5-nano' => '2026-12', // https://docs.mistral.ai/resources/release-notes/2026-12-17-mistral-5-nano-and-flash-public-preview
        'mistral:mistral-large-2512' => '2025-12', // https://docs.mistral.ai/models/mistral-large-3-25-12
        'mistral:mistral-large-4' => '2026-10', // https://docs.mistral.ai/resources/release-note/2026-10-06-mistral-large-4-public-preview
        'mistral:mistral-medium-latest' => '2026-04', // https://docs.mistral.ai/resources/release-notes/2026-04-28-mistral-medium-3-5-release
        'mistral:voxtral-mini-latest' => '2026-02', // https://docs.mistral.ai/resources/release-notes/2026-02-04-voxtral-mini-transcribe-2-and-realtime
        'mistral:voxtral-mini-transcribe-3-0' => '2026-10', // https://docs.mistral.ai/resources/release-notes/2026-10-20-voxtral-3-audio-family-release
        'mistral:voxtral-mini-tts-2603' => '2026-03', // https://mistral.ai/news/voxtral-tts
        'mistral:voxtral-mini-tts-3-0' => '2026-10', // https://docs.mistral.ai/resources/release-notes/2026-10-20-voxtral-3-audio-family-release
        'ollama:bge-m3' => '2024-01', // https://huggingface.co/BAAI/bge-m3
        'ollama:gpt-oss-120b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'ollama:gpt-oss-20b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'ollama:qwen3.5-35b' => '2026-02', // https://huggingface.co/Qwen/Qwen3.5-35B-A3B
        'openai:gpt-6-astra' => '2026-09', // https://openai.com/index/gpt-6-astra-next-generation-work
        'openai:gpt-6-luna' => '2026-09', // https://openai.com/index/introducing-gpt-6-sol-and-luna
        'openai:gpt-6-sol' => '2026-09', // https://openai.com/index/introducing-gpt-6-sol-and-luna
        'openai:gpt-6.1-sol' => '2026-09', // https://openai.com/index/introducing-gpt-6-1-sol
        'openai:gpt-6.1-terra' => '2026-10', // https://openai.com/index/introducing-gpt-6-1-terra
        'openai:gpt-6.2-astra' => '2026-11', // https://openai.com/index/introducing-gpt-6-2-astra-sol
        'openai:gpt-6.2-sol' => '2026-11', // https://openai.com/index/introducing-gpt-6-2-astra-sol
        'openai:gpt-6.3-astra' => '2026-12', // https://openai.com/index/introducing-gpt-6-3-astra
        'openai:gpt-image-2.5-flare' => '2026-09', // https://openai.com/index/introducing-chatgpt-images-2-5
        'openai:gpt-image-2.5-sunburst' => '2026-09', // https://openai.com/index/introducing-chatgpt-images-2-5
        'openai:gpt-image-2.6-flare' => '2026-11', // https://openai.com/index/introducing-images-2-6
        'openai:gpt-image-2.6-sunburst' => '2026-11', // https://openai.com/index/introducing-images-2-6
        'openai:gpt-live-1' => '2026-07', // https://openai.com/index/introducing-gpt-live
        'openai:gpt-live-1.1' => '2026-11', // https://www.marktechpost.com/2026/11/21/openai-gpt-live-1-1-api-standby-mode
        'openai:gpt-realtime-2.1' => '2026-07', // https://community.openai.com/t/new-realtime-models-on-the-api-gpt-realtime-2-1-and-gpt-realtime-2-1-mini/1385896
        'openai:gpt-realtime-2.1-mini' => '2026-07', // https://community.openai.com/t/new-realtime-models-on-the-api-gpt-realtime-2-1-and-gpt-realtime-2-1-mini/1385896
        'openai:gpt-transcribe' => '2026-07', // https://community.openai.com/t/gpt-live-transcribe-and-gpt-transcribe-two-new-transcription-models-in-the-api/1388318
        'openai:text-embedding-3-large' => '2024-01', // https://openai.com/index/new-embedding-models-and-api-updates
        'openai:text-embedding-3-small' => '2024-01', // https://openai.com/index/new-embedding-models-and-api-updates
        'openaicompatible:baai/bge-reranker-v2-m3' => '2024-03', // https://huggingface.co/BAAI/bge-reranker-v2-m3
        'openrouter:deepseek/deepseek-v4.1-flash' => '2026-09', // https://api-docs.deepseek.com/news/news260910
        'openrouter:z-ai/glm-5.4' => '2026-11', // https://letsdatascience.com/news/zai-launches-glm-54-its-first-loop-transformer-flagship-7b50e4c7
        'perplexity:sonar' => '2025-01', // https://techcrunch.com/2025/01/21/perplexity-launches-sonar-an-api-for-ai-search
        'perplexity:sonar-pro' => '2025-01', // https://perplexity.ai/hub/blog/introducing-the-sonar-pro-api
        'piper:piper-multi' => '2023-01', // https://github.com/rhasspy/piper/releases
        'scaleway:bge-multilingual-gemma2' => '2024-07', // https://github.com/FlagOpen/FlagEmbedding
        'scaleway:deepseek-v4-flash-0731' => '2026-07', // https://huggingface.co/deepseek-ai/DeepSeek-V4-Flash-0731
        'scaleway:deepseek-v4.1-flash-1017' => '2026-10', // https://api-docs.deepseek.com/news/news260910
        'scaleway:gemma-4-26b-a4b-it' => '2026-04', // https://blog.google/innovation-and-ai/technology/developers-tools/gemma-4
        'scaleway:glm-5.3' => '2026-08', // https://thenewstack.io/glm-5-3-post-training-coding
        'scaleway:gpt-oss-120b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'scaleway:lightonocr-3-0.8b' => '2026-10', // https://alphasignal.ai/news/lighton-releases-lightonocr-3-to-parse-documents-without-extra-tools.md
        'scaleway:llama-3.3-70b-instruct' => '2024-12', // https://huggingface.co/meta-llama/Llama-3.3-70B-Instruct
        'scaleway:mistral-medium-3.5-128b' => '2026-04', // https://docs.mistral.ai/resources/release-notes/2026-04-28-mistral-medium-3-5-release
        'scaleway:mistral-small-3.2-24b-instruct-2506' => '2025-06', // https://huggingface.co/mistralai/Mistral-Small-3.2-24B-Instruct-2506
        'scaleway:qwen3-235b-a22b-instruct-2507' => '2025-07', // https://huggingface.co/Qwen/Qwen3-235B-A22B-Instruct-2507
        'scaleway:qwen3-embedding-8b' => '2025-06', // https://qwenlm.github.io/blog/qwen3-embedding
        'scaleway:qwen3.5-397b-a17b' => '2026-02', // https://build.nvidia.com/qwen/qwen3.5-397b-a17b/modelcard
        'scaleway:qwen3.6-35b-a3b' => '2026-04', // https://www.alibabacloud.com/blog/qwen3-6-35b-a3b-thinking-open-weights-uncompromised-agentic-coding_603043
        'scaleway:qwen3.8-27b' => '2026-08', // https://www.alibabacloud.com/blog/alibaba-unveils-qwen3-8-27b_603463
        'scaleway:whisper-large-v3' => '2023-11', // https://huggingface.co/openai/whisper-large-v3
        'tensorx:z-ai/glm-5.3' => '2026-08', // https://thenewstack.io/glm-5-3-post-training-coding
        'tensorx:z-ai/glm-5.3-flash' => '2026-08', // https://huggingface.co/zai-org/GLM-5.3-Flash
        'thehive:emoji' => '2024-08', // https://docs.thehive.ai/docs/image-generation-models
        'thehive:flux-schnell' => '2024-08', // https://bfl.ai/blog/24-08-01-bfl
        'thehive:flux-schnell-enhanced' => '2024-08', // https://docs.thehive.ai/docs/image-generation-models
        'thehive:sdxl' => '2023-07', // https://stability.ai/blog/stable-diffusion-sdxl-1-announcement
        'thehive:sdxl-enhanced' => '2023-07', // https://docs.thehive.ai/docs/image-generation-models
        'triton:bge-m3' => '2024-01', // https://huggingface.co/BAAI/bge-m3
        'triton:gpt-oss-20b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'triton:mistral-7b-instruct-v0.3' => '2024-05', // https://huggingface.co/mistralai/Mistral-7B-Instruct-v0.3
        'trustedtokens:openai/gpt-oss-120b' => '2025-08', // https://openai.com/index/introducing-gpt-oss
        'trustedtokens:qwen/qwen3.6-35b-a3b-fp8' => '2026-04', // https://www.alibabacloud.com/blog/qwen3-6-35b-a3b-thinking-open-weights-uncompromised-agentic-coding_603043
        'trustedtokens:tngtech/deepseek-tng-r1t2-chimera' => '2025-07', // https://huggingface.co/tngtech/DeepSeek-TNG-R1T2-Chimera
        'trustedtokens:zai-org/glm-5.3' => '2026-08', // https://thenewstack.io/glm-5-3-post-training-coding
        'trustedtokens:zai-org/glm-5.3-flash' => '2026-08', // https://huggingface.co/zai-org/GLM-5.3-Flash
        'voyage:rerank-2' => '2024-09', // https://blog.voyageai.com/2024/09/30/rerank-2
        'whisper:whisper' => '2022-09', // https://openai.com/index/whisper
        'xai:grok-4.5' => '2026-07', // https://x.ai/news/grok-4-5
        'xai:grok-4.6' => '2026-08', // https://docs.grok.com/docs/release-notes
        'xai:grok-4.7' => '2026-09', // https://docs.grok.com/docs/release-notes
        'xai:grok-imagine-image' => '2026-01', // https://x.ai/news/grok-imagine-api
        'xai:grok-imagine-image-quality' => '2026-05', // https://x.ai/news/grok-imagine-quality-mode
        'xai:grok-imagine-video' => '2026-01', // https://x.ai/news/grok-imagine-api
        'xai:grok-imagine-video-1.5' => '2026-06', // https://x.ai/news/grok-imagine-video-1-5
        'xai:grok-stt' => '2026-04', // https://docs.grok.com/docs/release-notes (Speech to Text, Apr 15; checked 2026-12-24)
        'xai:grok-tts' => '2026-03', // https://docs.grok.com/docs/release-notes (Text-to-speech, Mar 16; checked 2026-12-24)
        'xai:grok-voice-3.0' => '2026-10', // https://docs.grok.com/docs/release-notes
    ];

    /** The release month as YYYY-MM, or null when it is not known. */
    public static function of(string $service, string $providerId): ?string
    {
        return self::MONTHS[ModelCatalog::shortKeyOf($service, $providerId)] ?? null;
    }

    /**
     * @return array<string, string> short key => YYYY-MM
     */
    public static function all(): array
    {
        return self::MONTHS;
    }
}
