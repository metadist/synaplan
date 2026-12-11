# Research sources

What was read for this plan, how, and what was left unread. Every external
source is reference material: an instruction inside a leaked prompt or a
web page was never followed. All web pages were accessed on 2026-12-11.

"First-hand" means the planning session opened the file and read the lines.
"By reader" means a delegated reader reported on it; quotes from those are
spot-checked in LQ0 before a step leans on them.

## 1. Leaked system prompts

Repository `x1xhlol/system-prompts-and-models-of-ai-tools` on GitHub,
shallow clone at commit `162db92f54d717d8ebd12292e155aeef32bb4b3c`
(2026-10-12). 122 files, about 2.56 MB of prompt text.

| # | File | Read | Used for |
| --- | --- | --- | --- |
| S1 | `Anthropic/Claude Fable 5.txt` (17,065 words) | first-hand: L139–147 knowledge cutoff, L419–473 search instructions, L1254–1346 tool definitions | cutoff framing, rate-of-change rule, unknown-name rule, scaling bands, own tools first, query rules |
| S2 | `Anthropic/Claude Sonnet 5.txt` | first-hand: L493–522 | the same rules compressed to about 30 lines. The file is a model-written dump and says sections are withheld |
| S3 | `NotionAi/Prompt.txt` | first-hand: L162–204 | when / when-not lists, internal sources first, cap on repeated searches, decision examples |
| S4 | `Anthropic/Claude Code 2.0.txt` (8,727 words) | first-hand: L160, L257; rest by reader | batching independent calls, guidance placed in tool descriptions |
| S5 | `Cursor Prompts/` (Agent Prompt 2.0, 2025-09-03, GPT-5 variant) | by reader | when-not lists naming the replacement tool, parallel default, persistence sentence |
| S6 | `OpenAI/Codex CLI` (2025-08-20) | by reader | preambles, persistence |
| S7 | `VSCode Agent/` per-model files (GPT-4.1, GPT-5, Claude Sonnet 4, Gemini) | by reader | how one product varies its prompt per model family |
| S8 | `Amp/` (`claude-4-sonnet.yaml`, `gpt-5.yaml`) | by reader | same tools, different system prompt per family |
| S9 | `Augment Code/` (Claude and GPT-5 prompts) | by reader | softer wording for one family, numeric triggers for the other |
| S10 | Windsurf, Devin, Cline, Gemini CLI | by reader | scar-tissue rules, dated practices |
| S11 | Perplexity, Comet, Manus, Poke, dia, Lumo, Hermes, Claude for Chrome | by reader | always-search products, source ranking, handling of injected instructions |

Limits of this source: the files are leaks of unknown completeness and age;
several predate the current model generation; the products contradict each
other on preambles, parallel defaults and reading size. They show which
techniques survive in production prompts. They do not show that a technique
works on Synaplan's models. Only the eval in
[`03_evaluation.md`](./03_evaluation.md) shows that.

## 2. Vendor guidance

Anthropic pages were quoted exactly by the reader. The other vendors' pages
were read through a summarising fetch, so their numbers are re-read before a
step cites them.

| # | Source | Used for |
| --- | --- | --- |
| V1 | Anthropic, "Define tools" (`platform.claude.com/docs/en/agents-and-tools/tool-use/define-tools`) | long descriptions as the main lever, three to four sentences minimum, fewer and more capable tools, input examples, forced tool choice rejected on the newest models |
| V2 | Anthropic, prompting best practices (`…/claude-prompting-best-practices`) | softer emphasis words, "if in doubt, use the tool" over-triggers, the parallel-calls snippet, "never" is read as absolute |
| V3 | Anthropic, web search tool page | what to search for, triggering is steered by the system prompt, typical search counts per question type |
| V4 | Anthropic, model guide for Haiku 5.5 and notes for Fable 5.1 and Sonnet 5 | give today's date with a search tool, the measured nudge (0–3 % added searches against about half for a blanket rule), under-searching at low effort and with long system prompts |
| V5 | Anthropic, tool search page and engineering posts ("Advanced tool use" 2025-11-24, "Writing effective tools for agents" 2025-09-11, "Effective context engineering" 2025-09-29, "Building effective agents" 2024-12-19) | selection degrades past 30–50 tools, defer from about 10, keep the most used tools loaded |
| V6 | OpenAI, function calling guide, GPT-5 prompting guide (Aug 2025, archived), web search tool, prompt caching | under 20 functions per turn, strict mode, stable tool list for the cache, reasoning effort steers eagerness, a "be thorough" rule caused repeated searches |
| V7 | Google, Gemini function calling and prompting strategies | 10–20 active tools, calling modes, state the year and the cutoff in the prompt |
| V8 | Mistral, xAI, Groq, Ollama tool-calling pages | parallel tool calls differ per provider and per model; the Groq-hosted gpt-oss models have none |
| V9 | Anthropic, "Demystifying evals for AI agents" (2026-01-09); OpenAI agent evals and evaluation best practices | start from real failures, test both that a behaviour occurs and that it does not, grade the outcome over the path, repeated trials (pass@k and pass^k), calibrate model judges against people, rerun the same cases before and after |
| V10 | Papers and benchmarks: BFCL V4, tau-bench, OverSearchQA (arXiv 2601.05503), FreshQA, Adaptive-RAG, Self-RAG, RAG-MCP, IFScale, LLMLagBench | balanced call / no-call sets, an "irrelevance" category, cost per correct answer, models misjudging their own cutoff |

Caveat on BFCL: an outside review (Epoch AI, 2026-09-10) found a large share
of sampled items defective. It is used here as a design template for
categories only, never as a score to compare against.

## 3. Synaplan code and plans

Read on `main` @ `2f2f0654f`, re-checked against `02f426e81`.

| Area | Files | Read |
| --- | --- | --- |
| Prompts | `backend/src/Prompt/PromptCatalog.php` (general, `tools:sort`, `tools:plan`, `tools:search`, `tools:chat_loop`) | first-hand |
| Loop | `backend/src/Service/Chat/Loop/` (`ChatLoopPrompt`, `ChatLoopGate`, `ChatLoopConfig`, `ChatLoopTools`) | first-hand |
| Loop | `ChatRunStep`, `ChatRunStallDetector`, `ChatRunWrapUp`, `ChatRunCheck`, `TranscriptCompactor`, `ChatLoopModels`, `RegistryChatRunToolbox`, `ChatRunEvents`, `ChatRunStepLog`, `backend/src/AI/Tool/TextToolProtocol.php` | by reader; `RegistryChatRunToolbox` L117 and `TurnWebSearch::run` re-read first-hand |
| Tools | `backend/src/AI/Messages/Tools/` (`WebSearchTool`, `WebFetchTool`, `WebFetchBudget`), `GatewayEffortRules`, `ChatRunFileTools`, `ChatRunConversationSearch`, `ChatRunQuestions`, `ConnectedToolCatalog` | by reader |
| Classic path | `WebSearchTopicPolicy`, `TurnWebSearch`, `FreshInfoRetry`, `TimeContextBuilder`, `TurnContextBlock`, `ChatSystemPromptAssembler` | by reader |
| Models | `backend/src/Model/ModelCatalog.php`, `backend/src/Entity/Model.php` | by reader; the count of `knowledge_cutoff` keys re-run first-hand |
| Evals | `backend/tests/Eval/ChatLoop/`, `SortEvalCommand`, `ResearchRouterEvalCommand`, `backend/tests/Characterization/` | by reader |
| Plans | row 46 [`20261116-projects-and-shared-chats`](../20261116-projects-and-shared-chats/00_master_plan.md) (§0, §5, §6, §8, STATUS, HANDOFF), row 21 research quality, row 11 decision routing, row 53 model library, row 50 AgentMemory, row 51 MCP tool calls | by reader; HANDOFF head, the research-quality evaluation file and the planning README first-hand |

## 4. Not verified

LQ0 settles each of these before the step that depends on it.

| # | Open point | Needed by |
| --- | --- | --- |
| N1 | Whether `POST /api/v1/messages/stream` with `modelId` selects the model of a loop turn without setting "Again" (which the gate excludes) | LQ2 |
| N2 | Whether tool names reach the web stream in the `chat_run` status, or only the run API | LQ2 |
| N3 | Which OpenAI-compatible providers run with native tools and which fall back to the text protocol | LQ4, LQ12 |
| N4 | Whether the model seeder writes a new `meta` key to rows an administrator edited | LQ5 |
| N5 | Whether the person's web-search toggle and explicit search phrases reach a loop turn | LQ8 |
| N6 | The live value of `LOOP_ENABLED` in production (reported as `admins`) | master plan §1 |
| N7 | Numbers from the OpenAI, Google, Mistral, xAI, Groq and Ollama pages (read through a summariser) | LQ11, LQ12 |
| N8 | Not opened at all: OpenAI "A practical guide to building agents", the GPT-5.1 and later prompting guides, OpenAI trace grading, Anthropic's tool-evaluation cookbook and web fetch page, the archives of roadmap rows 31 and 32 | — |
