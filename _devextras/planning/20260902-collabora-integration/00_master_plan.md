# Collabora Integration — Master Plan

Status: partly on `main` (see `STATUS.md`). Next: Epic 0.2, the editor view.
Date: 2026-09-02, refreshed 2026-12-31
Sibling plan: `../2026-archive/20260902-office-docs/` covers the **Synaplan side** (create,
analyse, convert, merge and edit office files inside Synaplan). This plan
covers the **Collabora side**: a user sitting in the Collabora Online editor
(Writer, Calc, Impress) uses Synaplan — chat, image generation, tasks,
knowledge — on the text, cells and slide elements in front of them.

## Goal

Synaplan becomes the AI behind the Collabora editor, in three places:

1. **Our own Collabora** — the `collabora/code` sidecar from the office-docs
   plan, opening Synaplan files via a Synaplan WOPI host.
2. **Partner-hosted Collabora** — Nextcloud, OpenCloud, ownCloud, where the
   platform already runs Collabora and Synaplan is installed as an app.
3. **Any Collabora** — a standard Synaplan extension that a Collabora
   operator can drop into their installation.

## What Collabora Online offers today (investigated 2026-12-31)

The pin on `main` is `collabora/code:26.04.7.1.1`. CODE 26.04.7.1 shipped
2026-12-28. The integration surfaces, from most to least standard:

| Surface | What it is | Access to document | Status |
| ------- | ---------- | ------------------ | ------ |
| **Built-in AI Assistant** | Sidebar in Writer/Calc/Impress that talks to any **OpenAI-compatible** `/v1/chat/completions` endpoint (`/v1/models` for the model list) and lets the model call **editor-provided tools**. Image generation uses `/v1/images/generations`. Configured in `coolwsd.xml <ai>`, per document via WOPI `CheckFileInfo.UserPrivateInfo` (`AIProviderURL`, `AIProviderAPIKey`, `AIProviderModel`, and the matching image keys), or per user in File > Options. Off by default. Since 26.04.5 it has its own notebookbar tab and Calc/Impress tools. Since 26.04.7 users can save prompts and turn the assistant off. | Read, draft, insert, formulas, slides, images. The assistant does **not** rewrite existing body text in place or change page layout. The model must support function calling. Every read and every change needs the user's approval. | Shipped; usable. Watch upstream issue #15997 on tool loops. |
| **MCP endpoint** | `/cool/mcp` on CODE 26.04.7.1. JSON-RPC, bearer key, POST only. Tools convert, extract structure, transform and build documents, without an open editor session. | Document processing, not a live editor session | Shipped in 26.04.7.1. Spike done 2027-01-01: Word and PowerPoint files, no spreadsheets (`STATUS.md`). |
| **iframe-hosted extensions** | A directory `browser/dist/extensions/<reverse-dns-id>/` with `manifest.json` (0.1), an HTML entry and an icon; appears as an "Extensions" notebookbar tab / menu and opens as a sidebar iframe. `cool.js` gives `cool.callRemote(fn, ...args)` — runs a JS function **inside the kit process** — and `cool.document.on*` hooks. Command extensions can run a script without a panel. | Full, via the scripting API | Still behind `experimental_features`; manifest 0.1; API may change in any 26.04 point release |
| **postMessage API** (integrator page ↔ editor iframe) | `Insert_Button`/`Button_Clicked` (classic toolbar only, not the notebookbar), `Send_UNO_Command` (`.uno:InsertText`, `.uno:ExecuteSearch`, …), `Action_InsertGraphic` (host must be in `lok_allow`), `CallPythonScript` (needs pyuno packages on the server) | Partial: insert yes, **read selection no** without Python | Stable for years |
| WOPI host | `CheckFileInfo` / `GetFile` / `PutFile` — the file storage side | File bytes only | Stable. Synaplan's host is on `main` (Epic 0.1). |

Synaplan already has what the first surface needs on the gateway:
`/v1/chat/completions` with tool calling, `/v1/models`, and
`/v1/images/generations` (API-key auth, `ApiKeyScope`). The WOPI host can
open a file. What it still lacks: the editor view (Epic 0.2), and
`UserPrivateInfo` so Collabora picks up Synaplan without the user pasting a
key (Epic 1.2).

## Decisions

1. **Ride the built-in AI Assistant first.** Synaplan as the provider behind
   Collabora's own sidebar is the standard, zero-install path that also works
   in Nextcloud/OpenCloud. It needs no Collabora plugin — only a
   tool-calling-transparent `/v1/chat/completions`. Everything Synaplan adds
   (memories, RAG knowledge, file context, rate limits, plugins) rides along
   because the request enters through our gateway.
2. **The Synaplan WOPI host lives in this plan.** "Open in editor" is the
   bridge between the two sides and the test bed for every epic here; it is
   built once (Epic 0) and the office-docs plan only links to it.
3. **Own extension = Epic 2, not Epic 1.** The iframe extension framework is
   experimental (0.1). Build it as the richer experience (Synaplan chat UI,
   image generation into the document, tasks) once the AI Assistant path is
   in production, and keep the postMessage path as the fallback for
   installations without the experimental flag.
4. **Never patch Collabora.** Everything is configuration (`coolwsd.xml`,
   WOPI), a drop-in extension directory, or Synaplan-side code. Partner
   platforms get the same Synaplan endpoint, provisioned through the apps we
   already ship (`synaplan-nextcloud`, `synaplan-opencloud`).

```mermaid
flowchart LR
    subgraph editor [Collabora Online 26.04]
        sidebar[AI Assistant sidebar]
        ext[Synaplan extension iframe]
        kit[kit process: UNO document]
        sidebar -->|editor tools| kit
        ext -->|cool.callRemote JS-UNO| kit
    end
    sidebar -->|"/v1/chat/completions + tools"| gateway[Synaplan OpenAI-compatible gateway]
    ext -->|"Synaplan API (chat, images, tasks)"| api[Synaplan API]
    wopi[Synaplan WOPI host] -->|CheckFileInfo UserPrivateInfo| editor
    tasks[Synaplan tasks / agents] -->|MCP| mcp[Collabora MCP endpoint]
    mcp --> kit
```

## Epics

| Epic | Content | Detail |
| ---- | ------- | ------ |
| 0 | Synaplan WOPI host + "Open in editor" (bridge and test bed) | `01_epic_0_wopi_host.md` |
| 1 | Synaplan as the provider of Collabora's built-in AI Assistant (tool-calling gateway, provisioning via WOPI / `coolwsd.xml`) | `02_epic_1_ai_assistant_provider.md` |
| 2 | Synaplan extension for Collabora (iframe-hosted, `cool.callRemote`), postMessage fallback | `03_epic_2_synaplan_extension.md` |
| 3 | Uploaded Word and PowerPoint files changed through Collabora's MCP endpoint, formatting kept | `04_epic_3_mcp_and_tasks.md` |
| 4 | Partner platforms: Nextcloud, OpenCloud, ownCloud provisioning | `05_epic_4_partner_platforms.md` |
| — | openDesk delivery in `synaplan-charts` (editor URLs, previews unchanged) | `06_charts_opendesk.md` |

Dependencies on the office-docs plan: A0 (the `collabora/code` sidecar and
`OFFICE_CONVERT_URL`) and Phase T (`ToolCallingChatProviderInterface`) are
on `main`. Do not rebuild them here.

Epic 0.2 (editor view) and Epic 1.2 (provision the AI Assistant) are built,
so is Epic 1.3 (files and memories for it), and the spike of Epic 3 is done.
Next code: Epic 3.2. Epic 2 stays behind the experimental flag.

## Ground rules

Same as `../2026-archive/20260902-office-docs/00_master_plan.md`, plus:

- Pin the Collabora version we test against (image tag + digest) and record
  the postMessage IDs, `UserPrivateInfo` keys and `cool.js` calls we depend
  on in `STATUS.md`; re-verify on every Collabora bump.
- Everything Collabora-facing is **default off** and additive: no behavior
  change for installations without Collabora.
- The OpenAI-compatible gateway is a public API surface: API-key scopes,
  rate limits and metering apply unchanged; never bypass them for the
  editor.
- No production hostnames, node details or keys in this public repository.
