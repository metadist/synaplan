# Agent loop quality — STATUS

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk or a run is
an entry here, not a chat message. Numbers come from commands, with the
command next to them.

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| LQ0 | not started | — | waits for §0 #3 |
| LQ1 | not started | — | |
| LQ2 | not started | — | |
| LQ3 | not started | — | |
| LQ4 | not started | — | waits for §0 #4, #6; run again after row 46's PJ79 |
| LQ5 | not started | — | waits for PJ79, §0 #7 |
| LQ6 | not started | — | waits for §0 #8, #10 |
| LQ7 | not started | — | waits for §0 #11 |
| LQ8 | not started | — | waits for §0 #9 |
| LQ9 | not started | — | |
| LQ10 | not started | — | waits for §0 #15 |
| LQ11 | not started | — | waits for §0 #12 (Ask) |
| LQ12 | not started | — | waits for §0 #13 (Ask), #14 |
| LQ13 | not started | — | |
| LQ14 | not started | — | waits for §0 #16 |
| LQ15 | not started | — | waits for §0 #18 (Ask) |
| LQ16 | not started | — | |

## Plan written, 2026-12-11

Read for the plan (details in
[`02_research_sources.md`](./02_research_sources.md)):

| What | Command or place | Result |
| --- | --- | --- |
| Leaked-prompt repository | `gh repo clone x1xhlol/system-prompts-and-models-of-ai-tools -- --depth 1`, `git rev-parse HEAD` | `162db92f54d717d8ebd12292e155aeef32bb4b3c`, 122 files |
| Loop prompt size | `PromptCatalog::chatLoopPrompt()`, words counted with `wc -w` | 432 words; general 402, sort 3,966, plan 5,911 |
| Cutoff keys in the catalog | `grep -c "'knowledge_cutoff'" backend/src/Model/ModelCatalog.php` | 20 rows; 13 of them chat rows by a reader's load of `ModelCatalog::all()` |
| Readers of the cutoff | `grep -rln "knowledge_cutoff\|knowledgeCutoff" backend/src` | `ModelCatalog`, `OpenRouterModelSource`, `ListedFacts`; no prompt code |
| Page budget in the loop | `grep -n WebFetchBudget backend/src/Service/Chat/Loop/RegistryChatRunToolbox.php` | built per call at L117 |
| Loop turn skips the search policy | `backend/src/Service/Message/Processing/TurnWebSearch.php`, `run()` | early return before toggle and explicit-phrase code |
| Planning path classified | `grep -n _devextras .github/mobile-impact-policy.json` | `_devextras/**` is listed |

No code was changed and no eval was run. The first numbers of this track
are LQ4's.
