# Step cards

One card per step of [`00_master_plan.md`](./00_master_plan.md) §5. Every
step follows the loop in root `AGENTS.md`: one branch, the quick checks of
what it touched, one push, a pull request, the review, `All Checks Passed`.
"Compare" means the arm of the step against `loop-v0` and the arm before
it with `compare.php` ([`03_evaluation.md`](./03_evaluation.md) §6), the
table pasted into the pull request and into `STATUS.md`.

Paths are under `backend/` unless they start with another folder.

---

## Phase 0 — measure

### LQ0 — settle the open facts

- **Goal:** every "not verified" line of
  [`02_research_sources.md`](./02_research_sources.md) §4 is a fact with a
  file and line, or a walk on the stack.
- **Reads:** `StreamController`, `StreamTurnOptions`, `StreamModelRouting`,
  `ChatLoopGate`, `ChatRunTail`, `ChatRunController`, `ChatLoopModels`,
  `ToolCallingCapability`, the model seeder, `TurnWebSearch`, the frontend's
  stream request.
- **Do:** N1 send a loop turn with `modelId` and read which model answered;
  N2 capture one `chat_run` status payload; N3 list per provider whether the
  loop sends native tools; N4 read what the seeder does with a new meta key
  on an edited row; N5 send a loop turn with the toggle on and with "search
  the web for"; N7 open the vendor pages of V6–V8 and correct the numbers.
  Spot-check five quotes of the by-reader prompt files.
- **Touches:** this folder only.
- **Not in this step:** any fix. A defect found here becomes a line in the
  step that owns it.
- **Stop and ask:** when N1 shows the model cannot be picked per request
  without "Again". Then LQ2 needs a decision between one account per model
  and a new request field.
- **Exit:** `STATUS.md` has N1–N7 with command or file reference; the plan
  is corrected where a fact differs.

### LQ1 — the tool choice corpus

- **Goal:** 180 cases in `tests/Eval/ChatLoop/tool_choice.json`, classes
  and sizes as in `03_evaluation.md` §2, 40 of them marked `smoke`, 40
  others marked `held_out`.
- **Reads:** `sort_eval_corpus.json` (the 21 web-search cases),
  `corpus.json` (the `search` and `files` turns and fixtures),
  `research/corpus-hard.json`, row 46 STATUS ("seen, not changed").
- **Tests first:** `tests/Unit/Eval/ChatLoop/ToolChoiceCorpusTest.php`:
  unique ids, known classes, class sizes, balance (must-not-search against
  must-search within 10 %), every language present, every tool name in
  `expect` exists in the loop's tool list, no case holds a date or a price
  as expected value.
- **Do:** write the cases by hand. Fixtures for `own_data_first`,
  `own_then_web`, `chat_memory` and `injection` are synthetic documents
  beside the existing four. The invented names of `unknown_name` are checked
  against a web search so they are in fact unknown.
- **Touches:** `tests/Eval/ChatLoop/`, `tests/Unit/Eval/ChatLoop/`.
- **Not in this step:** the scorer, any edit to `corpus.json`.
- **Exit:** the shape test is green in CI; the owner has read the list of
  cases once.

### LQ2 — the runner records tool calls

- **Goal:** `run.php` knows what the model called, can pick the model, can
  repeat, and writes a JSON summary.
- **Reads:** `TurnMeter`, `TurnOutcome`, `CorpusRunner`, `StackClient`,
  `GroupReport`, `SpendGuard`, `ChatRunController`, `ChatRunStepLog`.
- **Tests first:** unit tests for a recorded step list turned into calls
  (name, arguments, step number, duration), for "no run id is no call", for
  the JSON shape, for `--repeat`.
- **Do:** options of `03_evaluation.md` §3. Read steps from
  `GET /api/v1/runs/{id}/steps`. For the `classic` arm read the sorter's
  vote and the injected-search marker from the stream's status events.
  `update_plan` and a refused `finish` are read from plan events, or, when
  that is not enough, reported as a gap for a `src/` step after PJ79.
- **Touches:** `tests/Eval/ChatLoop/`, `tests/Unit/Eval/ChatLoop/`.
- **Not in this step:** anything under `src/`; row 46's report format for
  its own corpus stays byte-identical (a test pins it).
- **Stop and ask:** when a needed fact is only available by changing
  `src/` (for example `tool.call` is not persisted).
- **Exit:** a smoke run on the built-in test models writes a summary with
  tool calls; the frozen corpus still produces the same report.

### LQ3 — scorer and comparison

- **Goal:** the metrics of `03_evaluation.md` §1 from a summary file, and
  `compare.php` for two of them.
- **Reads:** `Service/Research/Eval/RouterEval.php` (thresholds, confusion
  table, exit code), `GroupReport`.
- **Tests first:** fixtures of two summaries with known differences; the
  scorer's numbers and the comparison's verdict are asserted, including the
  noise band and a missed bar.
- **Do:** scorer per class and per model; pass@k and pass^k; query
  normalisation for "repeated"; Markdown output with the four parts of §6;
  exit code.
- **Touches:** `tests/Eval/ChatLoop/`, `tests/Unit/Eval/ChatLoop/`.
- **Exit:** `compare.php a.json a.json` reports no change; the fixtures
  pass.

### LQ4 — baseline

- **Goal:** the "before": arms `classic` and `loop-v0` on the whole panel,
  three repeats, committed.
- **Do:** restart the workers; run the smoke set first and read twenty
  transcripts by hand to catch scorer errors; then the full run. Label 40
  judged answers by hand and measure the judge's agreement
  (`03_evaluation.md` §5). Report the cost of the run and the share of the
  sorter call in a `no_tool` turn (§0 #17). Propose the final bars (§0 #5).
  Write the ten worst cases per model into `STATUS.md`.
- **Touches:** `tests/Eval/ChatLoop/baselines/`, this folder.
- **Again:** after row 46 merges PJ79, `loop-v0` is run once more and
  replaces the first file; the first stays in git history.
- **Stop and ask:** before the full run (spend, §0 #6), and when the
  baseline already meets a bar (the step that aimed at it is dropped).
- **Exit:** two summaries committed, the baseline table in `STATUS.md`, the
  owner has set the bars.

---

## Phase 1 — what the model is told

### LQ5 — knowledge cutoff

- **Goal:** the answering model reads its own cutoff next to today's date.
- **Reads:** `ModelCatalog` (`meta.knowledge_cutoff`), `Entity/Model.php`
  (accessors over `BJSON`), `TimeContextBuilder`, `TurnContextBlock`,
  `ChatLoopPrompt`, `AnthropicPromptCache`, the model library's
  `ListedFacts`.
- **Tests first:** `Model::getKnowledgeCutoff()` returns a date or null; no
  catalog row has a cutoff in the future or before 2020; the line appears
  for a model with a cutoff and the general sentence for one without; the
  cached prefix of the system message is unchanged byte for byte.
- **Do:** fill the catalog's chat rows from the vendors' published dates,
  with the source URL in the pull request. Add the accessor. Put the line
  into the per-turn context, after the cached prefix: the month and year
  the model's training data ends, that the world has moved since, and that
  facts which cannot change need no search. The wording starts from the
  nudge the vendor measured (V4) and is fixed by the smoke run.
- **Touches:** `src/Model/ModelCatalog.php`, `src/Entity/Model.php`, the
  context builder, tests, `chat_prompt*.json` snapshots if the classic
  prompt gets the line too (it does: the classic path gains from it as
  well).
- **Not in this step:** any other prompt text.
- **Stop and ask:** a schema change turns out to be needed; a vendor
  publishes no date for a panel model.
- **Exit:** compare `lq5` against `loop-v0`; walk J-LQ-2 and J-LQ-4; cached
  token counts of a second turn are not lower than before.

### LQ6 — the loop prompt

- **Goal:** `tools:chat_loop` carries the decision order, scaling, search
  and reading rules of the master plan §2, in fewer than 600 words.
- **Reads:** `PromptCatalog::chatLoopPrompt()`, the research lead prompt
  (row 21, file 04 §4.5a), `GatewayEffortRules`, findings §2, the worst
  cases of LQ4.
- **Tests first:** the unit tests that pin loop prompt text
  (`ChatLoopHandOverTest`, `ChatRunAskTest`, `ChatRunNotesTest`,
  `ChatRunEdgesTest`, `ChatRunRejectedCallTest`, `ChatHandlerTest`) are
  grepped and updated; a test caps the word count.
- **Do:** write three variants and run each on the smoke set, then the best
  two on the full set.
  - **A, nudge only:** today's rules plus a short section: what to answer
    from knowledge, what to search, the unknown-name rule, own data first.
  - **B, decision order:** the same content as an ordered list (answer /
    own data / web / ask) with six input → decision pairs.
  - **C, B plus scaling and search craft:** adds the three effort bands,
    query rules, read the page when the snippet is not enough, send
    independent calls together, write no source marks of your own.

  The `ask_user` rule shrinks to what the tool description does not say.
  The winner is the variant that meets LG1 and LG2 on the most panel models
  at the lowest word count; a tie goes to the shorter one.
- **Touches:** `src/Prompt/PromptCatalog.php`, the tests above.
- **Not in this step:** tool descriptions, family notes, the sorter.
- **Stop and ask:** no variant beats `lq5` outside the noise band.
- **Exit:** compare of all three variants in the pull request; walk
  J-LQ-1 to J-LQ-4 on two models; row 46's 40-turn run is green.

### LQ7 — tool descriptions

- **Goal:** each of the eleven descriptions says what the tool returns,
  when to use it, when not, which tool instead, and its limits, in three to
  six sentences.
- **Reads:** `WebSearchTool`, `WebFetchTool`, `RegistryChatRunToolbox`
  (`SOURCES_DESCRIPTION`), `ConnectedToolCatalog`, `ChatRunFileTools`,
  `ChatRunConversationSearch`, `ChatLoopTools`, `ChatRunQuestions`,
  `GatewayToolCatalog` and its parity test, `TextToolProtocol` (it prints
  every description into the manual).
- **Tests first:** a test that every loop tool's description names at
  least one case not to use it and stays under a character ceiling (the
  text protocol prints all of them); the gateway parity tests updated.
- **Do:** the content per tool, wording fixed by the eval:
  - `web_search`: current and changing facts and unknown names; not for
    stable facts, the person's own files or what this chat already holds;
    results are snippets, read the page for detail; the recency parameter.
  - `web_fetch`: after a search or for a URL the person gave; one page,
    cut at 12,000 characters; not for a search.
  - `knowledge_search`: the project's files, first stop in a project chat.
  - `conversation_search`, `list_files`, `read_document`, `analyze_image`:
    what each is for, how they chain, the 8,000-character slice.
  - `connected_tools`: the person's own apps; list before guessing a name.
  - `update_plan`, `finish`: unchanged in meaning, one clause on when not.
  - `ask_user`: left as it is.
- **Touches:** the tool classes above, their tests, `tool_loops.json` if it
  pins description text.
- **Not in this step:** new parameters, examples inside definitions
  (master plan §9), descriptions of the person's connected tools.
- **Exit:** compare `lq7` against `lq6`; one run of `app:research:eval`
  arm `b1plus` before and after for the gateway (§0 #11); walk J-LQ-3.

### LQ8 — the explicit search request

- **Goal:** when the person asks for a search or switched the toggle on,
  the loop's model knows.
- **Reads:** `TurnWebSearch::run`, `WebSearchTopicPolicy` (explicit
  patterns), `StreamTurnOptions`, `TurnContextBlock`, the result of N5.
- **Tests first:** a loop turn with the toggle carries the line in its turn
  context; one without does not; the classic path is unchanged.
- **Do:** one line in the turn context. No forced tool choice.
- **Touches:** the context builder, `TurnWebSearch` or the loop's turn
  set-up, tests.
- **Not in this step:** the toggle's meaning "off". Whether "off" forbids a
  search in the loop is asked of the owner here, with what the frontend
  shows today.
- **Exit:** `explicit_search` class at its bar; walk J-LQ-6.

### LQ9 — a project chat looks into its sources first

- **Goal:** in a project chat a question about the person's material goes
  to `knowledge_search` before the web.
- **Reads:** `ChatLoopPrompt::system` (project instructions and overview),
  `RegistryChatRunToolbox`, row 46 STATUS on files-first, LQ6's result.
- **Do:** if LQ6 and LQ7 already bring `own_data_first` to its bar, this
  step is closed without code and says so. Otherwise one sentence in the
  project block of the system message, which only project chats get.
- **Touches:** `ChatLoopPrompt`, tests.
- **Not in this step:** blocking a web search in code (§0 #10).
- **Exit:** `own_data_first` and `own_then_web` at their bars; walk
  J-LQ-3.

---

## Phase 2 — how it runs

### LQ10 — read cache and page budget

- **Goal:** a read that differs only by case or spacing returns the cached
  result; the loop no longer builds a page budget that limits nothing.
- **Reads:** `ChatRunStep::fresh`, `ChatRunStallDetector` (its key
  normalisation), `RegistryChatRunToolbox::run` L117, `WebFetchBudget`,
  `WebFetchTool::execute`.
- **Tests first:** two `web_search` calls differing by case hit the cache;
  a different `freshness` does not; many `web_fetch` calls in one run all
  execute.
- **Do:** share the normalisation between cache and stall detector. Pass
  the loop an unlimited budget in an honest way (a named constructor), or
  drop the parameter on the loop path.
- **Touches:** `ChatRunStep`, `RegistryChatRunToolbox`, `WebFetchBudget`,
  tests.
- **Exit:** unit tests; "repeated queries" in the next arm.

### LQ11 — independent reads run together

- **Goal:** read calls of one model reply execute at the same time and
  their results return in the order the model asked.
- **Reads:** `ChatRunStep::runPending`, `ChatRunState` (pending queue, read
  index), `ChatRunStallDetector`, the claim, `RegistryChatRunToolbox::READS`,
  `ToolInvoker`, how the research track planned concurrent reader calls
  (row 21 §0 #37), each provider's request builder for
  `parallel_tool_calls`, V8.
- **Tests first:** three reads in one reply start before the first ends
  (a stub tool records start and end); results are appended in asked order;
  the read index points at the right message; a failing read does not lose
  the others; a reply mixing reads with a write, an approval or `ask_user`
  runs the reads together and the rest in order; Stop during a batch ends
  it; stall counts equal the sequential run's.
- **Do:** a batch of consecutive read calls runs concurrently through the
  HTTP client's multiplexing; everything else keeps today's path. The
  provider request allows parallel calls where the provider and model
  support them and stays silent elsewhere. The prompt sentence on sending
  independent calls together came with LQ6; here it starts to pay.
- **Touches:** `ChatRunStep`, the toolbox, provider request builders,
  tests.
- **Not in this step:** concurrent writes, concurrent model calls, a new
  dependency.
- **Stop and ask:** before starting (§0 #12); when a tool is not safe to
  run concurrently; when it needs a new package.
- **Exit:** `parallel` class at its bar; total time of the `parallel` and
  `scaled` classes against `lq7`; walk J-LQ-5; row 46's G5 (planted
  circles) and G7 (long run) re-run.

### LQ12 — notes per model family

- **Goal:** a family that still misses a bar after LQ7 gets a short note
  that fixes the measured failure.
- **Reads:** the per-model tables of the `lq7` arm, `meta.family`,
  `ChatLoopPrompt::system`, `ChatRunState` (provider and model), findings
  §3.6, S7–S9.
- **Tests first:** a model of a family with a note gets it, another does
  not; a model without `meta.family` gets none; a note stays under 80
  words.
- **Do:** fill `meta.family` on the chat rows. Write a note only for a
  failure that shows in the numbers. Candidates from today's log: repeated
  searches for one fact and self-made source marks (gpt-oss), a tool call
  after the answer is complete (some open-weight hosts), instructions in
  files (Mistral Medium). Each note is one arm.
- **Touches:** `PromptCatalog` (one topic per family, prefix `tools:`),
  `ChatLoopPrompt`, `ModelCatalog`, tests.
- **Not in this step:** excluding a model, a note keyed by a model name.
- **Stop and ask:** before starting (§0 #13); when a family needs more than
  a note.
- **Exit:** the family meets its bar, or the failure is logged as a limit
  of that model, per row 46 §0 #18.

### LQ13 — the text protocol manual

- **Goal:** models without native tools read the same rules in their
  manual and score on the corpus.
- **Reads:** `TextToolProtocol::MANUAL`, `TextToolProtocolTest`, the panel's
  text-protocol model in the `lq7` arm.
- **Do:** the manual prints the new descriptions already; check its length
  against small context windows, trim the per-tool schema print where the
  description repeats it, and align two sentences with LQ6 (one block per
  independent call, no guessing a result).
- **Touches:** `TextToolProtocol`, its tests.
- **Exit:** compare for the text-protocol model; no rejected-block rate
  above the `loop-v0` value.

---

## Phase 3 — the rest

### LQ14 — the sorter's search vote on the classic path

- **Goal:** surfaces that stay on the classic path get the same search
  rule the loop's eval chose.
- **Reads:** `tools:sort` rule 6, the general prompt rule 4,
  `WebSearchTopicPolicy`, `app:sort-eval`, `tests/Characterization/`,
  row 54's finding on web search injected into API chat calls.
- **Tests first:** `SortEvalCommand` prints accuracy, precision and recall
  for `web_search` (today it only lists problems); the corpus gains the
  `unknown_name` and trap cases that fit a sorter.
- **Do:** replace "default to no search" by the rule of LQ6, shortened for
  a classifier; keep the lists that still earn their place. Run
  `make -C backend sort-eval` before and after with three repeats.
  Re-record the routing snapshots and review every line.
- **Touches:** `PromptCatalog`, `SortEvalCommand`, the sort corpus (own
  pull request), snapshots.
- **Not in this step:** the planner prompt, the policy's regular
  expressions, API behaviour.
- **Exit:** web-search recall up, precision not below its value before,
  topic accuracy not below 92.9 %.

### LQ15 — make target and shape test

- **Goal:** one command runs the eval; CI guards the corpus.
- **Do:** `make -C backend loop-eval` and `loop-eval-smoke` beside
  `sort-eval`; the shape test of LQ1 is part of the PHPUnit run already.
  No workflow file changes without the owner's word (§0 #18).
- **Touches:** `backend/Makefile`, `tests/Eval/ChatLoop/README.md`.
- **Exit:** the README's command works on a fresh stack.

### LQ16 — report and docs

- **Goal:** the final before / after report and a page that explains the
  loop.
- **Do:** full run of arm `final` on the panel with three repeats,
  including the held-out cases; the four-part report of
  `03_evaluation.md` §6 in `STATUS.md` and as `05_before_after.md`; every
  gate LG1–LG9 with its number and command; `docs/FEATURE_FLAGS.md` gains
  the loop flag if row 46 has not removed it; a section on the loop, its
  prompt, its tools and the eval in `docs/ARCHITECTURE.md` or a page of its
  own linked from `docs/README.md`.
- **Touches:** `docs/`, this folder, `tests/Eval/ChatLoop/baselines/`.
- **Exit:** the owner has read the report; the roadmap row moves to
  "Recently shipped" and the folder to the archive.
