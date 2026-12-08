# Status — Backend integrations (Wave 6)

Plan of record for this folder: [`00_master_plan.md`](./00_master_plan.md) (catalog and clients).
Jitsi meeting notes: [`plugins/synascriber`](../../../plugins/synascriber/README.md) (the metadist/synaScriber repository is archived). The September sketch [`04_opendesk_audio_transcriber.md`](./04_opendesk_audio_transcriber.md) is superseded.

## Steps

| Step | State | Notes |
| ---- | ----- | ----- |
| Master plan + catalog written | done 2026-09-17 | This folder |
| Decision checklist (§0) | open | Tick before any product PR |
| BI1 — Integrations page + Connect form | planned | synaplan `ota-candidate` |
| BI2 — Catalog docs + snippets | planned | synaplan-docs |
| BI3 — VS Code / Cursor client | planned | new repo |
| BI4 — Neovim client | planned | new repo |
| BI5 — openDesk Jitsi transcriber (OD-A) | shipped | as `plugins/synascriber` and the transcriber image ([#2252](https://github.com/metadist/synaplan/pull/2252), [#2441](https://github.com/metadist/synaplan/pull/2441)), not as a new repo |
| BI6 — Element voice messages (OD-B) | planned | after OD-A |
| BI7 — Element Call captions (OD-C) | planned | after OD-B |
| BI8 — Word / Excel spike | planned | Synaoffice; see `03_office_and_mail.md` |

## Decisions

| Date | Decision |
| ---- | -------- |
| 2026-09-17 | Track created. openDesk chat = Element; meetings = Jitsi. v1 STT = Jitsi meetings. Nextcloud Talk is not the openDesk path. |
| 2026-09-27 | In-app sound transcription is row 1b and is not gated on BI1. openDesk product UI starts after J-STT-1. See [`../20260925_roadmap.md`](../2026-archive/20260925_roadmap/20260925_roadmap.md) §1. |

## Review log

**2026-09-17 (first pass):** catalog and transcriber plan drafted against
verified Synaplan APIs (`/v1/messages`, `/v1/chat/completions`,
`/v1/audio/transcriptions` + sessions) and official openDesk docs.
No code in this change.
