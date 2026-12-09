# Planning

Open plans only. **Start with [`ROADMAP.md`](./ROADMAP.md):** one page with
what shipped lately, what comes next, and one line per open plan. The
roadmap is the only list of plans; this file does not repeat it.

## Conventions

- Folder and file names are `YYYYMMDD-topic` (a day, not only a month).
- A track is a folder with `00_master_plan.md` (decisions, journeys, step
  table, gates), optional sprint files, and `STATUS.md` as the step log.
  A walk is a STATUS entry, not a chat message.
- A step file that touches a user-visible surface names its journey and
  the five exit bullets from the UX contract (`docs/UX_CONTRACT.md` §6)
  before implementation.
- Release class per step: `no-app-impact`, `backend-only`,
  `ota-candidate`, `store-required` (`.github/mobile-impact-policy.json`).
- Implementation follows the repository root [`AGENTS.md`](../../AGENTS.md):
  one branch, commit, push and pull request per topic, green before the
  next. The previous planning rules are
  [`../bak_AGENTS_planning.md`](../bak_AGENTS_planning.md).
- A new plan gets a row in `ROADMAP.md` and a dated line in its Decisions
  table. Row numbers never change, because plans cite them.

## Binding

| Path | Role |
| ---- | ---- |
| [`docs/UX_CONTRACT.md`](../../docs/UX_CONTRACT.md) | UX contract U1–U12, shared patterns, sprint-file contract |
| [`20260913-use-case-research/`](./20260913-use-case-research/README.md) | Ten jobs, the Perfect-UX bar, the Q-list |

## Archive

A plan moves to [`2026-archive/`](./2026-archive/readme.txt) the day its
last step in this repository lands, with a dated note at the top of its
STATUS or README saying why; work left for other repositories or for
operations is named in that note. The archive also holds the frozen
roadmaps (2026-09-03, 09-10, 09-17, 09-25 and 12-08) and the April/May
topical dump. Its `readme.txt` logs every housekeeping pass.
