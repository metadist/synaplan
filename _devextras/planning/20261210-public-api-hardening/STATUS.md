# Public API hardening — status

Plan: [`00_master_plan.md`](./00_master_plan.md).

Decided 2026-12-10 by the owner:

- D1: new `api` scope for the gateway routes, the default for a manual key.
- D2: first "narrow now"; revised the same day after the production check
  (about 40 active `["webhooks:*"]` keys, many used daily by Nextcloud,
  shops, SIS and MCP clients). Keys with no scopes or only webhook scopes
  become `["legacy"]`: the old reach, a Legacy badge on the key list, no key
  management. New keys cannot be legacy. Narrowing them is a later step,
  after logging which routes they use.
- D5: server tools off on `/v1/chat/completions`; opt-in per request
  (`synaplan_tools`) only. No admin switch back to the old behaviour.
- D9: `/v1/models` lists every kind, filtered by the allow-list, deduplicated,
  with `synaplan:kind`.

D3, D4, D6, D7, D8 are open.

| Step | Class | State |
| ---- | ----- | ----- |
| PA1 | backend-only, migration | merged (#3642), legacy-key route log (#3652) |
| PA2 | backend-only | merged (#3660) |
| PA3 | backend-only | merged (#3665) |
| PA4 | backend-only | part 1 merged (#3673: admission on every paid route, Retry-After); part 2 merged (#3676: in-flight cap of 4 per account, budget check before every further tool round, stop on client disconnect); part 3 merged (#3678: count_tokens without MCP/RAG/memory, own 120/min limiter; STT upload cap 25 MB, prompt ≤ 4000 chars, language code validated; at most 2 open transcript streams per key). Weighted units for embeddings/images (F47) still open: needs a usage-units column |
| PA5 | backend-only | merged (#3680) |
| PA6 | backend-only | in review — branch `fix/api-strict-request-parsing` (D7: unknown keys ignored, known keys with a bad value → 400 naming `param`; no casts; roles, 2048 messages, 50 MB body; `max_tokens` lowered to the model ceiling; `/v1/messages` checks with Anthropic's ranges and the `thinking` budget; `x-synaplan-context: on` no longer widens the admin switch; priced `anthropic-beta` values dropped on the operator key; `x-fixture` dropped outside dev/test; media prompt 32k; image sides 256–4096; STT `response_format` checked up front). Passing `stop`, `seed`, penalties, `response_format` and `user` on to providers is part 2 |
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

2026-12-10: PA1. F13 resolved: WordPress keys are looked up by
`/api.php` itself (`WordPressIntegrationService::getUserByApiKey`), not by
scope; the issuer now mints `["widgets"]` and the migration drops the `api`
string from existing WordPress keys, because `api` now names the gateway.
Open: the Nextcloud and ownCloud apps live in another repository; the
provisioning route now answers 400 without scopes. Their documented request
sends `chat`, `files`, `rag`, `cloud:watch`.
