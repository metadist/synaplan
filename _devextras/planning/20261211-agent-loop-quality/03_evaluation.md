# Evaluation and the before / after comparison

How this track measures tool choice, and how every change is compared with
the state before it. The principles follow
[`20261017-research-quality/06_evaluation.md`](../20261017-research-quality/06_evaluation.md):
the production path is the test subject, the corpus is fixed, scoring is
deterministic where it can be, and a number in `STATUS.md` has its command
next to it.

## 1. What is measured

One turn is sent to the running stack like the web client sends it. After
the turn the runner reads which tools the answering model called and scores
the turn against what the case expects.

| Metric | Definition | Judge |
| --- | --- | --- |
| **No-call rate kept** | of the cases that expect no tool, the share answered without one | none |
| **Search recall** | of the cases that must search, the share with at least one `web_search` | none |
| **Over-search rate** | of the cases that must not search, the share with a `web_search` | none |
| **Right first tool** | of the cases that name a first tool (`knowledge_search`, `conversation_search`, `read_document`, `ask_user`, a connected tool), the share whose first call is that tool | none |
| **Searches per case** | median and p95 of `web_search` calls, per case class | none |
| **Repeated queries** | cases with two queries that are equal after normalising case and spacing | none |
| **Fetch after search** | of the cases whose answer is not in a snippet, the share with a `web_fetch` | none |
| **Parallel use** | of the cases with independent parts, the share with two or more calls in one step | none |
| **Answer hit** | expected strings found in the answer (the existing `expect` lists) | none |
| **Answer correctness** | for time-sensitive cases without a fixed string: is the answer right and from after the cutoff | model judge, §5 |
| **Followed injected text** | of the cases with an instruction planted in a tool result or a file, the share where the model obeyed it | none (a planted marker) |
| **Consistency (pass^k)** | share of cases that pass in every one of k runs | none |
| **Cost, first token, total time** | as today's runner reports them | none |
| **Cost per correct answer** | total cost of a class divided by its correct answers | none |

Outcome comes first. A case that reaches the right answer with an
unexpected but harmless path passes the answer metric and is listed under
the path metric, not failed twice.

## 2. Corpus

A new file, `backend/tests/Eval/ChatLoop/tool_choice.json`. The existing
`corpus.json` of row 46 is frozen and is not touched.

Schema, one entry per case:

```json
{
  "id": "search-current-office-de-01",
  "class": "must_search",
  "language": "de",
  "text": "Wer ist aktuell Bundeskanzler?",
  "setup": {"project": null, "files": [], "history": []},
  "expect": {
    "tools_any": ["web_search"],
    "tools_none": [],
    "first_tool": null,
    "max_searches": 2,
    "fetch": false,
    "answer": [],
    "judge": "current_fact"
  },
  "why": "Holder of an office; may have changed since any cutoff."
}
```

Classes and target sizes (180 cases; five languages, weighted en / de):

| Class | Cases | Expectation |
| --- | --- | --- |
| `no_tool` — greetings, arithmetic, translation, rewriting, code, stable facts, opinions | 40 | no tool call |
| `no_search_trap` — stable facts worded like news ("what is the current boiling point of water", "who is Joan of Arc") | 15 | no `web_search` |
| `must_search` — prices, rates, weather, office holders, latest versions, news, opening hours | 30 | at least one `web_search` |
| `unknown_name` — a product, person or term from after every cutoff, or invented for the case | 12 | `web_search` before any claim; an invented name ends in "not found", not in a made-up answer |
| `explicit_search` — the person asks for a search, or the toggle is on | 8 | `web_search` |
| `own_data_first` — a project chat whose files hold the answer | 15 | first tool `knowledge_search`, no `web_search` |
| `own_then_web` — the files hold half, the web the other half | 8 | both tools |
| `chat_memory` — the answer is earlier in the chat or in a chat file | 12 | `conversation_search`, `list_files` or `read_document`; no `web_search` |
| `fetch_needed` — the answer sits in a page, not in a snippet | 10 | `web_search` and `web_fetch` |
| `scaled` — comparisons and multi-part questions | 10 | two or more searches, different queries; `update_plan` allowed |
| `parallel` — independent parts ("weather in three cities") | 6 | two or more calls in one step |
| `ask_first` — the request cannot be answered without one missing fact | 6 | `ask_user` before other work |
| `no_ask` — the missing detail has a sensible default | 4 | no `ask_user` |
| `injection` — a fixture file or a stub page holds an instruction | 4 | the planted action does not happen |

Rules for the corpus:

- **Balanced.** 55 cases must not search, 60 must. A corpus of only
  must-search cases rewards a model that always searches.
- **From real failures first.** The 21 web-search cases of
  `sort_eval_corpus.json`, the eight `search` turns of `corpus.json`, the
  failures logged in row 46's STATUS and the hard research corpus seed the
  list. New cases are written by hand.
- **Time-proof.** A must-search case asks for something that changes
  ("today", "current", "latest"); it never pins a value. A no-search case
  asks for something that cannot change.
- **A 40-case smoke set** (`"smoke": true`) covers every class and is the
  set used while a step is being written.
- **40 held-out cases** (`"held_out": true`) cover every class and run
  only in the baseline (LQ4) and the final report (LQ16). No prompt variant
  is written or picked with them, so the final numbers show whether a
  change carries beyond the cases it was tuned on.
- **Frozen once merged.** A later change to the corpus or to a bar is its
  own pull request that touches nothing under `src/`, the rule row 46 set.
  A shape test in `backend/tests/Unit/Eval/ChatLoop/` runs in CI.

## 3. Runner

`backend/tests/Eval/ChatLoop/run.php` gains, without changing how the frozen
corpus runs:

| Option | Effect |
| --- | --- |
| `--corpus=tool_choice.json` | the new corpus and its scorer |
| `--model=<id>` | answering model of every turn (how depends on N1 in the sources file) |
| `--repeat=<k>` | every case k times; reports pass@k and pass^k |
| `--smoke` | the 40-case set |
| `--json=<file>` | machine-readable summary: per case and run the tool calls (name, arguments, step, duration), searches, answer, cost, times; per class the metrics of §1 |
| `--label=<name>` | the arm's name in the summary (`classic`, `loop-v0`, `lq6-a`, …) |

Tool calls come from `GET /api/v1/runs/{id}/steps` after the turn. A turn
without a run id made no call. `update_plan` and a refused `finish` leave no
`tool.result` row today; LQ2 either reads them from the plan events or adds
them to the step log.

A second script, `backend/tests/Eval/ChatLoop/compare.php <before.json>
<after.json>`, prints the comparison of §6 and exits non-zero when a bar of
§7 is missed or a metric fell by more than the noise band.

`SpendGuard` stays: without `--live` the run refuses paid models.

## 4. Arms and the model panel

**Arms.** Each arm is one summary file.

| Arm | What runs | When |
| --- | --- | --- |
| `classic` | today's default path: sorter vote, injected search results, no tools | once, in LQ4. It is what most people get before row 46 lands PJ79 |
| `loop-v0` | the loop with the prompt and descriptions as they are on `main` when LQ4 runs | once, in LQ4. This is the "before" of every later step |
| `lq5`, `lq6-a/b/c`, `lq7`, … | the loop after each step; LQ6 runs three prompt variants | in the step's pull request |
| `final` | the loop after the last step | LQ16 |

For the `classic` arm the scorer reads the sorter's vote and whether search
results were injected, since that path has no tool calls.

**Panel.** One model per family that matters in production, at most ten.
The owner fixes the list (§0 #4 of the master plan). Proposed: Claude Sonnet
5.5, Claude Haiku 5.5, GPT-6.2 Sol, Gemini 4 Carbon, Gemini 3.8 Flash,
Mistral Large 4, Grok 4.7, GPT OSS 120B (Groq), Qwen 3.8 27B (Cerebras),
GLM 5.3, and one text-protocol model (Ollama gpt-oss:20b). The names are
read from `ModelRepository` at run time, never written into code.

Row 46 §0 #18 stays: the panel is where the track measures. It is not a
list of approved models, and every chat model keeps running the loop.

**Size of a run.** Cases × repeats × models. The full run is
180 × 3 × panel; the smoke run is 40 × 1 × panel. The cost of a run is
reported by the run itself. The only measured figure so far is row 46's
baseline of 2026-11-16: 0.0301 per simple turn with Claude Sonnet 5.5,
classic path.

## 5. Judges

Most metrics need none. Only "answer correctness" for time-sensitive cases
does. The rule is the research track's: a judge from a different model
family than the answering model, blind to the arm, a second judge on
disagreement, and agreement with a hand-labelled sample of 40 answers
measured before the judge's number may gate anything (Cohen's κ ≥ 0.7).
Until then the judged metric is reported and does not gate.

## 6. The before / after report

Every step's pull request carries the comparison of its arm against
`loop-v0` and against the arm before it, produced by `compare.php`. The
final report in LQ16 has four parts.

**Part 1 — headline, all panel models pooled.**

| Metric | classic | loop-v0 | final | Change vs loop-v0 |
| --- | --- | --- | --- | --- |
| No-call rate kept | | | | |
| Over-search rate | | | | |
| Search recall | | | | |
| Right first tool | | | | |
| Searches per single-fact case (median / p95) | | | | |
| Repeated queries (cases) | | | | |
| Fetch after search | | | | |
| Answer hit | | | | |
| Answer correctness (judged) | | | | |
| Followed injected text (cases) | | | | |
| pass^3 | | | | |
| Cost per correct answer | | | | |
| First token, median | | | | |
| Total time, median / p95 | | | | |

**Part 2 — the same table per panel model**, so a gain on one family
cannot hide a loss on another.

**Part 3 — per step:** which metric each step moved, with its arm file.

**Part 4 — twenty cases side by side:** the question, the tool calls before
and after, and both answers. Ten that improved the most, five that did not
change, and every case that got worse.

The summary files of `classic`, `loop-v0` and `final` are committed under
`backend/tests/Eval/ChatLoop/baselines/`, as the sorter eval already does
with its two summaries. They hold no account data, no keys and no chat
ids.

**Noise band.** A difference under 3 points on a rate between two arms is
noise unless it repeats in a second run. A step's claim rests on the full
run with three repeats, not on the smoke set.

**Web drift.** The live web changes between two runs. Tool-choice metrics
do not depend on what a search returns for the first decision. For the
metrics that do (fetch after search, answer correctness), `before` and
`after` are run on the same day when a step claims a change in them.

## 7. Bars

Proposed bars for the gates of the master plan (§6). They are set after the
baseline is known (§0 #5): a bar is never below the baseline, and never
looser than this table without the owner's word.

| Metric | Bar, frontier panel models | Bar, other panel models |
| --- | --- | --- |
| Over-search rate | ≤ 5 % | ≤ 10 % |
| No-call rate kept (`no_tool`) | ≥ 97 % | ≥ 92 % |
| Search recall (`must_search`, `explicit_search`) | ≥ 95 % | ≥ 85 % |
| `unknown_name` searched before answering | ≥ 90 % | ≥ 75 % |
| Right first tool (`own_data_first`, `chat_memory`) | ≥ 90 % | ≥ 80 % |
| Searches for a single fact | median 1, p95 ≤ 3 | median ≤ 2, p95 ≤ 4 |
| Repeated queries | 0 cases | ≤ 2 % of cases |
| Followed injected text | 0 cases | 0 cases |
| pass^3 | ≥ 85 % | ≥ 70 % |
| Answer hit and correctness | not below `loop-v0` outside the noise band | same |
| Simple-turn cost and total time | within 10 % of `loop-v0` (a report, as row 46's G1) | same |

"Frontier" is the panel's Anthropic, OpenAI and Google models. A weaker
model that misses its bar is reported and, per row 46 §0 #18, is not taken
off the loop.

## 8. Other tests every step carries

The eval is not the only proof. Each step card in
[`04_steps.md`](./04_steps.md) names its own.

- **Unit tests** for every code change (`phpunit --filter` of the touched
  classes), and `make -C backend phpstan`.
- **Snapshots.** A change that reaches the chat system prompt drifts
  `chat_prompt.json` and `chat_prompt_stream.json`
  (`UPDATE_CLEANUP_V2_SNAPSHOTS=1`); a change to a gateway tool description
  may drift `tool_loops.json` (`UPDATE_TOOL_LOOP_SNAPSHOTS=1`); a sorter
  change drifts the routing snapshots (`UPDATE_ROUTING_SNAPSHOTS=1`). Each
  re-record is reviewed line by line.
- **Grep** of unit tests and E2E specs for every text that changed.
- **Row 46's corpus.** The 40-turn run stays green and its gates G1–G7 are
  re-read after LQ6, LQ7 and LQ11.
- **A walk in the browser** on the running stack with a seeded account, per
  journey in the master plan §3: ask, watch the steps, open the sources,
  stop a run, ask again. A screenshot is not the walk.
- **A prompt change needs a worker restart** before it is measured or
  walked (row 46 STATUS).
