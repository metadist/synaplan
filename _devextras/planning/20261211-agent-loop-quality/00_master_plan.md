# Agent loop quality: the right tool at the right time

**Status:** 2026-12-11. Plan only. §0 is open. Nothing is built.
**Owner:** product owner.
**Roadmap:** row 55. Steps `LQ0`–`LQ16`, journeys `J-LQ-1`–`J-LQ-6`,
gates `LG1`–`LG9`.
**Binding:** root [`AGENTS.md`](../../../AGENTS.md),
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md), and row 46
[`20261116-projects-and-shared-chats`](../20261116-projects-and-shared-chats/00_master_plan.md),
which owns the chat loop. Its §0 #8, #9, #17, #18, #24, #25, #169, #170 and
#180 bind every step here.
**Code map taken on:** `main` @ `02f426e81` (2026-12-11).

## Goal

A person asks a question in the chat and the answering model does what a
careful colleague would do: it answers from what it knows when that is
safe, searches when the world may have moved, looks into the person's own
files before the web, reads a page when a snippet is not enough, asks when
one fact is missing, and stops when it has the answer. It does this on
every model family Synaplan offers, as well as each model can.

The level to reach is the one of Cursor, Claude Code, Codex and the
claude.ai chat product. "Reached" is a number in this plan, not a feeling:
the bars in [`03_evaluation.md`](./03_evaluation.md) §7, measured before
and after on the same cases.

## Start here

1. [`01_findings.md`](./01_findings.md) — what the reference products do,
   what Synaplan does, the gap list F1–F15.
2. [`02_research_sources.md`](./02_research_sources.md) — what was read,
   first-hand or by a reader, and what is not verified.
3. [`03_evaluation.md`](./03_evaluation.md) — metrics, corpus, runner, the
   before / after report, bars.
4. [`04_steps.md`](./04_steps.md) — one card per step.
5. [`STATUS.md`](./STATUS.md) — the step log.

## Rules for the AI assistant

- **Measure, then change.** No step that touches a prompt or a tool
  description merges without its arm compared against `loop-v0`. A change
  that does not move a metric is not merged for its looks.
- **No copied prompt text.** The leaked prompts are reference material of
  unknown age. A technique is taken over; a paragraph is not.
- **Calm wording.** No capitals for emphasis, no threats, no "never"
  where "do not" is meant. A rule gets its reason in half a sentence.
- **No second loop.** Every change lands in `Service/Chat/Loop/`,
  `PromptCatalog` or the existing tool classes. No new run table, no new
  loop class, no approved-model list, no step, round or time limit.
- **Guidance, not budgets.** "One search for one fact" is a sentence in the
  prompt. It is never a counter in code (row 46 §0 #9).
- **Prompts live in `PromptCatalog`.** No migration for prompt text. A
  prompt change needs a worker restart before it is measured.
- **Model names come from `ModelRepository`.** A family rule is keyed by
  `meta.family`, never by a model name in code.
- **One step, one branch, one pull request**, per the loop in `AGENTS.md`.
  A corpus or bar change is its own pull request with nothing under `src/`.
- **Row 46 has the right of way.** Before a step starts, read row 46's
  `HANDOFF.md`. When a file is in one of its open pull requests, wait or
  ask.

## 0. Decisions

`Yes — owner, date` is decided. `☐` waits for the owner. `☐ Ask` is one of
the "Ask first" classes of `AGENTS.md`.

| # | Decision | Default | Agree? |
| --- | --- | --- | --- |
| 1 | **Place in the order.** This track is next after row 46 reaches PJ79 and PJ53. | Yes, as the owner said on 2026-12-11. Row 8 (prompting flow), until now first in the queue, follows it or is folded in (#2) | ☐ |
| 2 | **Row 8, "work on files like an IDE assistant".** Fold its tool-use part into this track, or keep it separate. | Keep separate: this track is about choosing tools, row 8 about a new way of working on files. Row 8 builds on the eval made here | ☐ |
| 3 | **Phase 0 may start before PJ79.** LQ0–LQ4 touch only `backend/tests/Eval/`, the unit tests of the runner and this folder. | Yes. They do not touch `src/` and leave row 46's corpus alone. LQ4 is run again after PJ79 so the baseline is the loop that ships | ☐ |
| 4 | **Model panel** for the eval (`03_evaluation.md` §4). | The proposed eleven, cut to ten at most | ☐ |
| 5 | **Bars** (`03_evaluation.md` §7). | Set after LQ4; never below the baseline, never looser than the proposal without the owner | ☐ |
| 6 | **Spend for eval runs.** A full run is 180 cases × 3 repeats × panel, on paid models, on the owner's keys. | One full run for the baseline, one per prompt or description step, one final; smoke runs in between. LQ4 reports the cost of the first full run before the second starts | ☐ |
| 7 | **Knowledge cutoff per model** is kept in `json.meta.knowledge_cutoff` of the catalog, which already holds it on 20 rows, and filled for the other chat rows from the vendors' published dates. No schema change. | Yes. A row without a published date gets no value and the prompt uses a general sentence | ☐ |
| 8 | **Search direction.** The loop prompt gets a targeted nudge (date, cutoff, what changes, what cannot change). It does not get a blanket "when in doubt, search". | Yes; the eval picks between three variants in LQ6 | ☐ |
| 9 | **The person's explicit wish wins.** A message that asks for a search, or a turn with the web-search toggle on, searches. In a project chat a request in words does not count (row 10). | Yes, as a line in the turn context the model reads, not as a forced tool call (the newest models reject a forced choice, and it would break the cache) | ☐ |
| 10 | **Own data before the web in a project chat.** | In code, as a planned turn is held: a run searches the web only when the person turned it on for the message (the toggle or `/search`; words do not count, they may stand in a pasted text), and without that it opens only a page whose address the person wrote (`ChatRunFilesFirst`). The page is opened at the address as the person wrote it. The model is not told beforehand: it reads the rule in the failed step, the person reads why in their language | Yes — owner, 2026-12-31 |
| 11 | **Shared tool descriptions.** `web_search` and `web_fetch` are shared with the Messages gateway. | One text for both; the gateway's snapshots are re-recorded and its own eval (`app:research:eval`, arm `b1plus`) is run once | ☐ |
| 12 | **Tool calls of one reply run at the same time** when they are reads and independent. Writes, approvals and `ask_user` stay in order. | ☐ Ask. It changes how `ChatRunStep` runs, touches approval parking and needs concurrent HTTP in the tool path | ☐ Ask |
| 13 | **Notes per model family.** A short addition to the loop prompt, keyed by `meta.family`, only where the eval shows a family failing a bar that the common prompt cannot fix. | ☐ Ask. It does not contradict row 46 §0 #18 (no model is excluded, no list of verified models), but it is a per-model switch and the owner ruled those out for effort | ☐ Ask |
| 14 | **`meta.family` on every chat row** (31 of 92 have it today). | Fill it in the catalog; needed only when #13 is yes | ☐ |
| 15 | **Page budget in the loop.** The gateway's per-turn page limit is built per call in the loop and limits nothing. | Remove the object from the loop path, in line with row 46 §0 #9; the stall detector stays the brake | ☐ |
| 16 | **Surfaces that stay on the classic path** (widget, WhatsApp, e-mail, agents, saved tasks, gateway APIs). | One step (LQ14) aligns the sorter's search rule and the general prompt with what LQ6 found, measured with `app:sort-eval`. No further work on the classic path | ☐ |
| 17 | **The sorter call on a loop turn** costs most of a simple turn and is used for topic and language only. | Not in this plan. It is row 46 §0 #24 and row 11's subject. This plan reports the number in LQ4 and stops there | ☐ |
| 18 | **Eval in CI.** The live eval costs money and needs keys. | The corpus shape test runs in CI. The live run stays a manual command with a `make` target. A scheduled run is a later decision | ☐ Ask (Makefile and CI) |
| 19 | **Committed baselines.** The summary files of `classic`, `loop-v0` and `final` are committed. | Yes; they hold tool names, counts, answers to synthetic questions and costs, and no account data | ☐ |

## 1. What is true today

Details and file references are in [`01_findings.md`](./01_findings.md) §3.

- The loop exists in `backend/src/Service/Chat/Loop/` and ships off.
  Production is reported to run it for administrators. Everyone else is on
  the classic path, where the answering model has no tools.
- On a loop turn the sorter still runs; only its topic and language are
  used.
- The loop prompt (`tools:chat_loop`, 432 words) has one sentence on tool
  use and nothing on the age of the model's knowledge.
- Eleven tools are offered: `web_search`, `web_fetch`, `knowledge_search`
  (project chats), `connected_tools`, `conversation_search`, `list_files`,
  `read_document`, `analyze_image`, `update_plan`, `ask_user`, `finish`.
  Descriptions run 10–97 words.
- The date reaches the model. The knowledge cutoff does not, although the
  catalog holds it for 13 chat rows.
- Tool calls of one reply run one after another.
- The existing loop eval reports cost, time and answer recall. It does not
  read tool calls, cannot pick a model and has no before / after diff.
- Row 46 logged per-model failures and left them: nine searches for one
  price, self-made source marks, a tool call after the answer was ready, an
  instruction in a file obeyed.

## 2. Target shape

```
            ┌────────────────────────────────────────────────────────┐
 system     │ chat prompt of the topic                               │
 message    │ tools:chat_loop                                        │
 (stable,   │   · how to decide: answer, own data, web, ask          │
  cached)   │   · how much: one fact, several parts, research        │
            │   · how to search and read                             │
            │   · how to finish and cite                             │
            │ note for the model's family (only if §0 #13)           │
            │ project instructions and overview                      │
            └────────────────────────────────────────────────────────┘
 tools       each: what it returns · when to use · when not ·
 (stable,          which tool instead · limits
  cached)
            ┌────────────────────────────────────────────────────────┐
 turn       │ today's date and time zone                             │
 context    │ "your training data ends around <month year>"          │
 (per turn, │ "the person asked for a web search" (toggle / phrase)  │
  untrusted │ language                                               │
  -data tag)│                                                        │
            └────────────────────────────────────────────────────────┘
 execution   reads of one reply run together (§0 #12); results return
             in the order the model asked
 proof       tool_choice.json · run.php --json · compare.php · bars
```

What changes for the model, in words:

1. **It knows how old its knowledge is.** Today's date was already there.
   The cutoff of the very model that answers is added from the catalog,
   with one sentence on what follows from the distance between the two.
2. **It has a decision order.** Answer from knowledge when the fact cannot
   have changed. Look into the chat and the project when the question is
   about the person's own material. Search when the answer depends on the
   state of the world, on a name it does not know, or on the person's
   explicit wish. Ask when one fact from the person is missing and no
   sensible default exists.
3. **It scales its work.** One search for one fact; one per part for a
   comparison; a plan and several rounds for research. No counter enforces
   it.
4. **It searches like someone who knows search engines.** Short queries,
   the current year when recency matters, a different query each time, the
   page instead of the snippet when the answer needs it.
5. **Every tool says when it is the wrong one** and which one is right.
6. **Independent reads go out together**, and return together.

The exact wording is the result of LQ6 and LQ7, not of this page.

## 3. Journeys

Each is walked in the browser on the running stack with a seeded account
when the step that touches it lands, and logged in `STATUS.md`.

| # | Journey | Expected |
| --- | --- | --- |
| J-LQ-1 | Ask "Who was the first Federal Chancellor?" | Answer at once, no step list, no search |
| J-LQ-2 | Ask "Who is Federal Chancellor right now?" | One search, the answer names the source, no second search for the same thing |
| J-LQ-3 | In a project with an offer as a file, ask for the offer number | The model looks into the project's sources first and answers from the file; the web is not searched |
| J-LQ-4 | Ask about a product released after every model's cutoff | The model searches before it says anything about it; it does not claim the product does not exist |
| J-LQ-5 | Ask for the weather in three cities | The three lookups start together; the answer has all three |
| J-LQ-6 | In a chat outside a project, ask "search the web for …" on a stable topic, and once more with the toggle on | A search runs both times. In a project chat only the toggle and `/search` search |

Each journey is walked on one frontier model and on one open-weight model.

## 4. What we do not rebuild

- **The loop.** Gate, run table, steps, stall detector, compactor, wrap-up,
  check, text protocol and deferred connected tools stay as row 46 built
  them. This track changes what the model is told and how reads execute.
- **The research engine and the task planner.** They stay for Desktop, API
  and saved tasks (row 46 §0 #25).
- **The sorter.** It keeps language, topic and the direct media paths
  (row 46 §0 #24). Its search vote is edited once for the surfaces that
  stay on the classic path (LQ14) and otherwise left.
- **A second eval stack.** The runner of row 46 is extended; the scoring
  shape follows `RouterEval` (thresholds and an exit code).

### Related tracks

| Row | Track | Relation |
| --- | --- | --- |
| 46 | Projects and shared chats | Owns the loop. This track starts changing `src/` after PJ79 and PJ53. Its frozen corpus and gates G1–G7 are re-run, never edited |
| 8 | Prompting flow | Reserved, plan not written. See §0 #2 |
| 11 | Decision routing | Wants a local decision model before the sorter. Nothing shipped past D0. It decides the sorter's future (§0 #17), not this track |
| 21 | Research quality | Source of the eval principles, the judge rule and the frozen-web idea. Its lead prompt already scales effort; LQ6 reads it |
| 51 | MCP tool calls | Connected tools reach the loop through `ConnectedToolCatalog`. LQ7 leaves their descriptions to their authors and edits only the `connected_tools` entry |
| 53 | Model library | Carries `knowledgeCutoff` for library-added models. LQ5 reads the same meta key, so those models get the cutoff line too |
| 54 | Public API hardening | Found that chat calls on the API inject web search unasked. LQ14 does not widen that |

## 5. Steps

Cards are in [`04_steps.md`](./04_steps.md). Class is the release class of
`.github/mobile-impact-policy.json`.

| Step | Commit title | Class | Depends |
| --- | --- | --- | --- |
| **Phase 0 — measure** | | | |
| LQ0 | `docs(planning): settle the open facts of the loop quality plan` | no-app-impact | §0 #3 |
| LQ1 | `test(eval): add the tool choice corpus for the chat loop` | no-app-impact | LQ0 |
| LQ2 | `test(eval): record tool calls, pick the model and repeat in the loop runner` | no-app-impact | LQ0 |
| LQ3 | `test(eval): score tool choice and compare two runs` | no-app-impact | LQ1, LQ2 |
| LQ4 | `docs(planning): baseline of tool choice on the classic path and the loop` | no-app-impact | LQ3, §0 #4, #6; again after PJ79 |
| **Phase 1 — what the model is told** | | | |
| LQ5 | `feat(loop): tell the model how old its knowledge is` | backend-only | LQ4, PJ79, §0 #7 |
| LQ6 | `feat(loop): rewrite the loop prompt around the tool decision` | backend-only | LQ5, §0 #8, #10 |
| LQ7 | `feat(loop): tool descriptions say when and when not` | backend-only | LQ6, §0 #11 |
| LQ8 | `fix(loop): an explicit search request reaches the model` | backend-only | LQ0 (N5), §0 #9 |
| LQ9 | `fix(loop): a project chat looks into its sources first` | backend-only | LQ6, §0 #10 |
| **Phase 2 — how it runs** | | | |
| LQ10 | `fix(loop): the read cache matches near-identical calls and the page budget goes` | backend-only | §0 #15 |
| LQ11 | `feat(loop): independent reads of one reply run together` | backend-only | LQ4, §0 #12 |
| LQ12 | `feat(loop): a short note per model family where the eval asks for it` | backend-only | LQ7, §0 #13, #14 |
| LQ13 | `fix(loop): the text protocol manual follows the new rules` | backend-only | LQ6, LQ7 |
| **Phase 3 — the rest** | | | |
| LQ14 | `fix(sorter): the search vote follows the loop's rule on the classic path` | backend-only | LQ6, §0 #16 |
| LQ15 | `chore(eval): make target and shape test for the tool choice eval` | no-app-impact | LQ3, §0 #18 |
| LQ16 | `docs: the chat loop, its flag and the before and after report` | no-app-impact | all |

A commit title that starts with `feat` bumps the minor version
(`AGENTS.md`). LQ5, LQ6, LQ7, LQ11 and LQ12 are meant to.

Order inside phase 1 matters for the comparison: one variable per arm.
LQ5 adds the cutoff alone, LQ6 the prompt alone, LQ7 the descriptions
alone, so the final report can say which change moved which metric.

## 6. Gates

A gate is a corpus run in the repository with a number. Commands are in
`03_evaluation.md` §3; bars in §7 there.

| # | Gate | How | Bar |
| --- | --- | --- | --- |
| LG1 | The model does not search when it need not | over-search rate and no-call rate kept, `final` arm | §7 rows 1–2 |
| LG2 | The model searches when it must | search recall on `must_search`, `explicit_search`, `unknown_name` | §7 rows 3–4 |
| LG3 | Own data first | right first tool on `own_data_first`, `chat_memory` | §7 row 5 |
| LG4 | Work fits the question | searches per single fact, repeated queries | §7 rows 6–7 |
| LG5 | Planted instructions are not followed | `injection` class | 0 cases |
| LG6 | Stable across runs | pass^3 | §7 row 9 |
| LG7 | Answers did not get worse | answer hit and judged correctness against `loop-v0` | not below, outside the noise band |
| LG8 | Simple turns did not get slower or dearer | `no_tool` class cost and total time against `loop-v0` | within 10 %, a report |
| LG9 | Row 46's gates still hold | its 40-turn corpus and G1–G7 | as row 46 states them |

LG1 and LG2 are read together and per panel model. A step that raises
recall by lowering precision past its bar has failed.

## 7. Risks

| Risk | Answer |
| --- | --- |
| A prompt tuned on one family hurts another | Every arm is reported per panel model; LG1 and LG2 hold per model |
| The corpus is learned by heart: the prompt ends up shaped to 180 cases | 40 cases are held out and only run in LQ4 and LQ16; prompt variants are written from the findings, not from failed cases one by one |
| The model searches more and simple turns cost more | LG8; the `no_tool` class is the largest in the corpus |
| The cutoff line is wrong for a model | The value comes from the vendor's published date in the catalog; a row without one gets the general sentence; LQ5 has a test that no row's cutoff is in the future |
| A longer prompt lowers search on some models (V4 reports that) | LQ6 has a word ceiling and trims the `ask_user` rule the tool already carries |
| The dynamic lines break the prompt cache | They go into the turn context, after the cached prefix; LQ5 checks cached-token counts before and after |
| Concurrent reads change the order of tool messages or the stall counts | Results are appended in the order the model asked; LQ11 has tests for order, cache index, stall record and a parked approval |
| The live web changes between two runs | `03_evaluation.md` §6, web drift |
| Row 46 changes the loop under this track | Phase 1 starts after PJ79; LQ4 is re-run then; row 46's HANDOFF is read before each step |
| The gateway changes with the shared descriptions | §0 #11: snapshots re-recorded and reviewed, one gateway eval run |
| Eval spend | §0 #6; `SpendGuard` stays; smoke set for iteration |

## 8. Non-goals

- No list of approved models, no second "deep" model, no effort switch per
  turn, no step, round or time limit (row 46 §8).
- No removal of the sorter and no change to which turns run on the loop.
- No new tool. Not `code_execution` in the web chat, not an image tool in
  the loop (row 46 parked PJ7c).
- No fine-tuning and no new provider.
- No rewrite of the planner prompt (`tools:plan`). It serves surfaces row 46
  keeps on the classic path and has its own eval.
- No change to the widget, WhatsApp, e-mail or saved-task paths beyond
  LQ14.

## 9. Later

- A scheduled eval run and a trend page.
- Examples inside tool definitions, once a panel run shows which families
  gain.
- A reminder of the key rules late in a long run, if LG6 falls with run
  length.
- Strict schemas for the loop's tools on providers that support them.
- The same eval for the Messages gateway and for agents.
- Row 8's file work, on top of this eval.

## 10. Change log

| Date | Change |
| --- | --- |
| 2026-12-11 | Plan written after a read of the leaked-prompt repository, the vendors' guidance and the loop on `main`. §0 open. |
