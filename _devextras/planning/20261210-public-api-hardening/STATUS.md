# Public API hardening — status

Plan: [`00_master_plan.md`](./00_master_plan.md). Not started. No code.
§0 decisions D1–D9 are open.

| Step | Class | State |
| ---- | ----- | ----- |
| PA1 | backend-only | not started — needs D1, D2 |
| PA2 | backend-only | not started — needs D9 |
| PA3 | backend-only | not started — needs D5 |
| PA4 | backend-only | not started |
| PA5 | backend-only | not started |
| PA6 | backend-only | not started — needs D7 |
| PA7 | backend-only | not started — needs D3 |
| PA8 | backend-only, schema | not started — needs D4, D8; ask first |
| PA9 | backend-only, migration | not started — needs D6 |
| PA10 | ota-candidate | not started — blocked on PA1 |
| PA11 | backend-only | not started — blocked on PA3 |
| PA12 | no-app-impact | not started — after PA1–PA6; docs.synaplan.com is another repository |

Journeys J-PA-1 and J-PA-2 are not walked. A walk is a dated entry here.

2026-12-10: plan written from a read of `main` at `4a9a97725`. The read
covered `/v1/chat/completions`, `/v1/models`, `/v1/embeddings`,
`/v1/images/generations`, `/v1/messages`, `/v1/messages/count_tokens`,
`/v1/research*`, `/v1/audio/*`, `/v1/media/generate`, `/v1/assistants*`,
API key creation, scopes and authentication, and the key management page.
Nothing was called against a running stack; every finding is from the
code and the docs, with file and line. F13 (WordPress key scopes) is a
suspicion to verify first.
