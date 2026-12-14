# Findings: where the chat loop stands against the reference products

Read on 2026-12-11 against `main` @ `02f426e81`. Sources are listed in
[`02_research_sources.md`](./02_research_sources.md) (S-numbers below).
A line marked *(not verified)* was reported by a reader and not opened
again; step LQ0 confirms those before anything is built on them.

## 1. Verdict

Synaplan is behind Cursor, Claude Code, Codex and the claude.ai chat product
in tool use and search decisions. Most of the gap is not wording.

1. **Architecture.** The reference products give one model native tools and
   let it decide in a loop. Synaplan has that loop, but it ships off and
   production runs it for administrators only. Everyone else gets the
   classic path, where four mechanisms decide about a web search and the
   answering model has no tools. Row 46 closes this gap (PJ79). This plan
   does not repeat that work.
2. **No measurement.** No test scores whether the answering model picks the
   right tool, or rightly picks none. The reference prompts are the visible
   result of exactly that kind of measuring. Without it every prompt change
   here is a guess.
3. **Thin guidance.** The loop prompt has one sentence about when to use a
   tool. It does not tell the model how old its knowledge is. Tool
   descriptions run 10–50 words and only two say when not to use the tool.
4. **Mechanics.** Tool calls of one reply run one after another. Every
   model family gets the same prompt, although known per-model failures are
   already logged.

What is on reference level today: `<turn_context>` as untrusted data,
deferred connected tools, the `ask_user` description, the cache layout, the
transcript compactor, the stall detector and the text tool protocol.

## 2. What the reference products do

### 2.1 Search decision (chat products)

| Technique | Where | Synaplan today |
| --- | --- | --- |
| State the model's knowledge cutoff next to today's date, and tell it to answer like an informed person of the cutoff date talking to someone from today | S1 L139–147 | Date is sent (`TimeContextBuilder`). No cutoff anywhere in a prompt |
| Decide by rate of change: stable facts from memory, anything about the current state after a search | S1 L419–447, S2 L493–522 | Loop: "Use a tool only when the answer needs it". Classic path: sorter rule 6 defaults to no search |
| Unrecognised name rule: when a term, product or person is unknown and the answer depends on it, search instead of guessing | S1 L441 | Missing |
| Present-tense rule: who holds a position, what is the latest version, what does something cost now | S1 L145 | Only as sorter examples on the classic path |
| Scale the number of calls to the question (one fact, a medium task, deep research) | S1 L445, S2, vendor doc V3 | Only in `GatewayEffortRules`, which the web chat does not use |
| Own data first, then the web, then both | S1 L449, S3 L162–204, Manus | Missing; row 46 STATUS notes that loop web search in a project is not held to files-first |
| Read the page after a search, because snippets are too short to answer from | S1 L454–460, Manus | One clause in the `web_fetch` description |
| Query rules: short, a current year where it matters, start broad, never repeat a query | S1 L143, L454–460, S2 | "Do not repeat a search that brought nothing new" |
| Decision examples as input → decision pairs | S3 | Missing in the loop; the sorter has them for the classic path |

The products disagree on the default direction. The Anthropic chat prompt
moved from "answer from knowledge and offer a search" (4.5) to "search when
in doubt" (4.6) and kept it. Notion searches by default. Perplexity, Comet
and Poke carry no decision logic at all because the product always searches.

**Correction of the first assessment.** The first read recommended copying
the "when in doubt, search" direction. The vendor's own measurements say
otherwise (V2, V4): a blanket rule to search for every present-day question
made a model search on about half of the prompts that needed none, with no
gain in accuracy, while a short nudge (training data ends well before
today; search for what may have changed even when sure; facts that cannot
change need no search) added searches on 0–3 % of those prompts. The same
source warns that "if in doubt, use the tool" wording over-triggers. The
search rule in this plan is therefore chosen by the eval (LQ6), not copied.

### 2.2 Tool selection (coding agents)

| Technique | Where | Synaplan today |
| --- | --- | --- |
| Each tool description says when to use it, when not to, and which tool to use instead | Cursor `codebase_search`, Claude Code `Task`, Amp | Only `ask_user` and `code_execution` say when not |
| Descriptions of three to four sentences and more; limits and result shape are named | V1 | 10–50 words; limits (12,000 result characters, 8,000-character slices) are not named |
| Independent calls go out together in one reply | Claude Code L160, Cursor, Amp, V2 | No sentence in the prompt; execution is sequential anyway (§4) |
| Emphasis words are softened for current models; "never" is read as absolute | V2, Claude Code Sonnet 4 → 4.5 | Loop prompt is calm; the planner prompt has 54 lines with NEVER / MUST / ALWAYS in the file |
| Prompt text differs per model family; tool descriptions stay the same | VS Code agent files, Amp, Augment | One prompt for every model |
| Few tools in the first request, the rest on demand | V5, V6, V7 | Done: `connected_tools` defers the person's tools |
| Stable prefix for the cache; the tool list does not change inside a chat | V2, V6 | Done (`AnthropicPromptCache`, `PromptCacheKey`) |
| Reminder of the key rules late in a long run | VS Code, Claude Code | Notes head after compaction only |

Where the coding agents disagree, this plan does not pick a side without a
number: preambles before tool calls, how thorough context gathering should
be, examples inside tool definitions (one vendor reports large gains, one
warns for reasoning models), and tool-count ceilings (under 20, 10–20, or
30–50).

### 2.3 What not to copy

- Threats and capital letters. They are scar tissue from older models and
  over-trigger on current ones (V2).
- A forced todo list for every task, one tool per message, long copyright
  blocks, and product-specific safety blocks.
- Hard budgets on searches or steps. Row 46 §0 #9 forbids a limit that
  counts steps, rounds or minutes in the `chat` run profile. Scaling bands
  enter the prompt as guidance and are never enforced in code.
- The reference prompts as text. They are leaks of unknown age, one of them
  a model-written dump that says sections are withheld. They show
  techniques, not wording to paste.

## 3. Synaplan today

### 3.1 Two answer paths

- **Classic path** (default for everyone but administrators): the sorter
  (`tools:sort`, 3,966 words) votes on web search, reading depth, effort and
  multi-step; `WebSearchTopicPolicy`, `TurnWebSearch` and regular
  expressions turn the vote into a search; results are pasted into the
  prompt; the answering model has no tools and may ask for a search with a
  text marker (`FreshInfoRetry`). The sorter's search rule opens with a
  conservative default of no search. The general prompt tells the model that
  the system handles web search separately.
- **Chat loop** (`LOOP.ENABLED`, env `LOOP_ENABLED`, values off / `admins` /
  on): the answering model gets native tools with free tool choice. The
  sorter still runs before the gate. On a loop turn its web-search vote,
  effort vote and multi-step vote are not used
  (`TurnWebSearch::run`, `AutoResearchTurn`, `TurnDispatcher`); topic and
  language still are. That matches row 46 §0 #24.

A side effect read in `TurnWebSearch::run`: the early return for loop turns
sits above the code that reads the person's web-search toggle, the explicit
"search the internet" phrases, the prompt's internet flag and the linked-URL
read. Whether another layer carries the toggle into the loop is *not
verified*; LQ0 checks it.

### 3.2 The loop prompt

`tools:chat_loop` is 432 words in eight rules. Rule 1 is the only guidance
on tool use: answer directly when possible, use a tool only when the answer
needs it. Rule 2 says there is no step budget and not to repeat an empty
search. Rule 3, the longest, repeats what the `ask_user` description already
says. There is no search-decision section, no cutoff, no own-data-first
rule, no fetch-after-search rule, no query rules and no sentence on
parallel calls.

### 3.3 Tool descriptions

| Tool | Words | Says when not | Names limits |
| --- | --- | --- | --- |
| `web_search` | 43 | no | no |
| `web_fetch` | 32 | no | no (result cut at 12,000 characters) |
| `knowledge_search` (loop) | 18 | no | no |
| `connected_tools` | 34 | no | yes (8 open) |
| `conversation_search` | 33 | no | no |
| `list_files` | 27 | no | no |
| `read_document` | 24 | no | no (8,000-character slices) |
| `analyze_image` | 20 | no | no |
| `update_plan` | 37 | no | yes (5 items) |
| `ask_user` | 97 | yes | yes |
| `finish` | 10 | no | no |

`web_search` and `web_fetch` are shared with the Messages gateway, so a
richer description changes the gateway too.

### 3.4 Knowledge cutoff

`meta.knowledge_cutoff` (an ISO date) already exists on 13 of 92 chat rows
in `ModelCatalog` (OpenAI and Anthropic rows). No code passes it to a
prompt; its only reader feeds the model library's detail view. A new meta
key lives in `BMODELS.BJSON`, so filling the other rows needs no schema
change. Research (V10) shows models misjudge their own cutoff, so the value
must come from the catalog, never from the model.

### 3.5 Mechanics

- **Sequential tools.** `ChatRunStep::runPending` runs the pending calls one
  at a time from the head of the queue. No provider request sets
  `parallel_tool_calls`. Order of tool messages, the read cache, stall
  recording, claim renewal and approval parking all assume one call at a
  time.
- **Limits.** 16 tool calls per step, 12,000 result characters per tool,
  8 text-protocol blocks per reply, stall signals at 3 repeats / 6 stale
  steps / 5 errors, compaction at 70 % of the window.
- **Page budget.** `RegistryChatRunToolbox::run` builds a fresh
  `WebFetchBudget` for every call, so the per-turn page limit of the gateway
  never accumulates in a run. With #9 that may be intended; it is recorded
  here because the code reads as if a limit applied.
- **Duplicate reads.** An identical read call returns the earlier result
  without running. The hash is exact, so a query that differs by case or
  spacing runs again; the stall detector normalises, the cache does not.

### 3.6 Known per-model behaviour (row 46 STATUS, "seen, not changed")

- GPT OSS 120B searched the web nine times for one price and writes its own
  source marks.
- A2Agent and Scaleway models called a tool again in step three.
- Mistral Medium followed an instruction written in a file.
- Only Claude Sonnet 5 was walked; other models are untested.
- Research track: gpt-oss-120b passed 12 of 20 tool-mode conformance
  scenarios; with free choice the gateway searched twice in 40 answers.

### 3.7 Evals that exist

| Tool | Measures | Does not measure |
| --- | --- | --- |
| `tests/Eval/ChatLoop/run.php`, 40 turns | cost, first token, total time, recall of expected strings, terminal state | which tools were called; no model option, no repeat, no JSON summary, no diff |
| `app:sort-eval`, 52 cases, 21 with a web-search expectation | the sorter's fields | the answering model; web search has no accuracy number in the summary |
| `app:research:router-eval` | the sorter's effort rating, with thresholds and exit code | the loop |
| `app:research:conformance` | scripted tool-mode scenarios per lead model | the chat loop |
| `tests/Characterization/` | prompt and tool-loop snapshots in CI | the chat-run loop; no snapshot holds `tools:chat_loop` |

None of the live evals runs in CI. Tool calls of a run can be read after the
turn from `GET /api/v1/runs/{id}/steps` (`BRUNSTEPS`: `tool.result` with
tool name, arguments, size, duration, failure). A turn answered without a
tool call creates no run, so "no run id" is "no call".

## 4. Gap list

| # | Gap | Size | Closed by |
| --- | --- | --- | --- |
| F1 | No eval of tool choice and search decision for the answering model | large | LQ1–LQ4 |
| F2 | No before / after method for a prompt change | large | LQ3, LQ4, [`03_evaluation.md`](./03_evaluation.md) |
| F3 | Model does not know how old its knowledge is | large | LQ5 |
| F4 | Loop prompt has no search-decision section | large | LQ6 |
| F5 | Own data before the web is not stated; project chats search the web first | medium | LQ6, LQ9 |
| F6 | Tool descriptions are short and say neither when not nor what instead | medium | LQ7 |
| F7 | The person's explicit search request and toggle may not reach the loop | medium, not verified | LQ0, LQ8 |
| F8 | Independent tool calls run one after another | medium (latency) | LQ11 |
| F9 | One prompt for every model family although failures differ per family | medium | LQ12 |
| F10 | Over-searching and own source marks on open-weight models | medium | LQ6, LQ12 |
| F11 | Read cache misses near-identical queries | small | LQ10 |
| F12 | Page budget object is built per call and limits nothing | small | LQ10 |
| F13 | Surfaces that stay off the loop keep the conservative sorter default | medium | LQ14 |
| F14 | Sorter is still paid on every loop turn for topic and language only | cost, not quality | not in this plan (§4 of the master plan) |
| F15 | The loop flag is missing from `docs/FEATURE_FLAGS.md`; the loop has no architecture page | small | LQ16 |
