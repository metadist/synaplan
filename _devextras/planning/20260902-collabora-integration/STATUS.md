# Status — Collabora Integration

Plan of record: `00_master_plan.md`. Sibling plan for the Synaplan side of
office documents: `../2026-archive/20260902-office-docs/`.

Checked 2027-01-01 against `main` (`af5cca5af`) and Collabora CODE 26.04.7.1
(released 2026-12-28). Phase T, the convert sidecar, and Epic 0 are built:
"Edit document" opens a file from the Library or a chat in the editor.
With a switch that is off by default, `CheckFileInfo` sends
`UserPrivateInfo`, and the AI sidebar of the editor works with the person's
own Synaplan models.

The standard compose file pins `collabora/code:26.04.7.1.1` and publishes
the editor on `127.0.0.1:9981`. A separate Nextcloud CODE on host port 9980
is a partner installation (Epic 4), not the test bed. The Vultr openDesk
Collabora is the same: it cannot call a WOPI host on a developer machine.

## Epics

| Epic / step | Branch / repo | State | Notes |
| ----------- | ------------- | ----- | ----- |
| 0.1 — WOPI host endpoints | `main` (#2944, #3175) | done | CheckFileInfo, GetFile, PutFile, locks, edit-session. Editor flag is `officeEditorEnabled` (both URLs set). Discovery is fetched from `OFFICE_CONVERT_URL` and rewritten onto `OFFICE_PUBLIC_URL`. |
| 0.2 — Editor view + "Edit document" | `feat/office-editor-view` (#4447) | done | `/files/:id/edit`. `useCollaboraFrame.ts` and `composables/collabora/` are the single postMessage seam. An access lasts an hour and is renewed while the editor is open. A file is read again once the editor is closed (`EditedFileReader`), and stays marked until that worked. Walked against a real CODE 26.04.7.1. |
| 1.1 — Tool-calling-transparent `/v1/chat/completions` | office-docs Phase T (T1–T7) | done (#1685) | `ToolCallingChatProviderInterface` + `OpenAiGatewayToolLoop` are on `main`. `/v1/images/generations` is also on the gateway. Do not re-add them here. |
| 1.2 — Sidebar provisioning (WOPI `UserPrivateInfo`) | `feat/collabora-ai-provisioning` | done | Off by default (`FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED`), and Collabora needs `ai.enabled` and `ai.api_url`. One key per person with the scope `office:assistant`. Walked with Writer, Calc, Impress and a picture. Fixtures in `backend/tests/Fixtures/collabora/`. |
| 1.3 — Files, memories and a usage channel for the sidebar | `feat/collabora-ai-knowledge` | done | `knowledge_search` over the person's library and memories, answered by the gateway. Off by default (`FEATURE_DOCUMENT_TOOLS_EDITOR_KNOWLEDGE_ENABLED`). Usage channel `COLLABORA` came with 1.2. |
| 2.1 — `synaplan-collabora` repo + build + auth | new repo | planned | Extension framework is still experimental (manifest 0.1) as of 26.04.7 |
| 2.2 — Writer / Calc / Impress adapters (`cool.callRemote`) | new repo | planned | Nightly integration test against a real CODE container |
| 2.3 — Synaplan panel UI | new repo | planned | Same component hosted in Epic 0's editor view (2.4 fallback) |
| 2.4 — postMessage fallback | `synaplan` | planned | `Send_UNO_Command`, `Action_InsertGraphic`; no selection read |
| 3.1 — MCP verification spike | `feat/collabora-ai-provisioning` (notes only) | done | No-go for changing files, see "Spike 3.1" below. |
| 3.2 — Chat edit that keeps the formatting of an uploaded Word or PowerPoint file | `feat/office-edit-keeps-formatting` (#4449) | done | Changes the text inside the file itself, in our own code (`Service/Document/InFile`). Needs no Collabora and no setup |
| 3.3 — The same for spreadsheets, and in a saved task | `feat/office-cells-keep-formatting` | done | Values, formulas, rows and columns are changed in the sheet itself, and the formulas show their new results. Tried on 613 public workbooks. A chart, a new sheet or a formula over a table builds the copy anew, with a note under the answer |
| 4.1 — Provider provisioning per platform | integration repos | planned | Nextcloud first (`richdocuments` `UserPrivateInfo` hook). Follows Epic 1. |
| 4.2 — Extension distribution | `synaplan-collabora` | planned | |
| 4.3 — Platform-native AI hooks | integration repos | planned | Nextcloud Task Processing provider |
| Charts — editor URLs on openDesk | `synaplan-charts` #100 | done | `office.publicUrl` + `office.wopiUrl`, both or neither. Previews stay `apps.collabora.enabled`. The chart does not change openDesk's Collabora. |

## Decisions

| Date | Decision |
| ---- | -------- |
| 2026-09-02 | Ride Collabora 26.04's built-in AI Assistant first (Synaplan = OpenAI-compatible provider); own extension second; never patch Collabora. |
| 2026-09-02 | The Synaplan WOPI host ("Open in editor") belongs to this plan as Epic 0; the office-docs plan only links to it. |
| 2026-09-02 | Tool calling in chat providers is one shared building block for office-docs Phase B and Epic 1.1; whichever lands first records it in both STATUS files. |
| 2026-11-02 | Dev editor is the pinned CODE sidecar on `127.0.0.1:9981`, not the Nextcloud container on `:9980` and not the Vultr openDesk Collabora. A WOPI save does not append a document revision: the previous binary hash stops matching, so the next chat edit re-imports. |
| 2026-11-02 | openDesk in `synaplan-charts` keeps previews on `apps.collabora.enabled`. The editor is a separate pair of URLs and stays off until both are set. The chart does not edit openDesk's Collabora. |
| 2026-12-31 | Plan text refreshed against `main` and CODE 26.04.7.1. Next code is Epic 0.2, then Epic 1.2. Epic 2 stays behind the experimental flag. Epic 3 is spiked against the released `/cool/mcp` tools, not against a live editor session. |
| 2027-01-01 | The WOPI access lasts one hour, not minutes: Collabora warns the person 15 minutes before the end. The page renews it 20 minutes before. |
| 2027-01-01 | A save no longer empties the search index. A searchable file is marked `stale` and keeps its old entries; text and entries are built again when the last editor closes, not on every save, because Collabora saves while people type. |
| 2027-01-01 | A copy that follows a file in a connected cloud (`keepSynced`) is not opened for editing (409): the next version from there would replace every change. Any other copy from a cloud becomes a file of its own with the first save: its link to the cloud is removed. |
| 2027-01-01 | The entry is called "Edit document" and sits in the chat file menu and the Library row, not on shared files: only the owner can edit. |
| 2027-01-01 | The AI in the editor is off by default: what the sidebar reads goes to the provider of the model. The key is only given out for a document opened in a signed-in browser session. The planned admin card is dropped, there is nothing to paste or to test from our side. |
| 2027-01-01 | The sidebar's requests are not written into session chats, unlike those of coding clients: they hold the text of the document. |
| 2027-01-01 | The sidebar gets one search over files and memories that the model calls when it needs it, instead of passages in every request. One switch, off by default, because the editor's key can then read from the library through the model. |
| 2027-01-01 | Epic 3 does not use Collabora's MCP endpoint. It resets the text size on slides, refuses Word files until they are converted, and needs a shared key. Changing the text inside the file with our own code keeps everything else as it was, on every installation. |
| 2027-01-01 | The result of a formula comes from the spreadsheet library we have, in a process of its own with a limit on time and memory. What it cannot calculate (a link to another file, `LAMBDA`, a range over several sheets) keeps the last result until the file is opened in a spreadsheet program. |

## Versions and contracts we depend on

Re-verify on every Collabora bump.

| Item | Value |
| ---- | ----- |
| Collabora image tag + digest | `collabora/code:26.04.7.1.1` `sha256:4bd55e0ce1d019bd491c661136c69eac51d8e2d0b273ce3d3da33f54f2fc798d` |
| postMessage IDs used | Heard: `App_LoadingStatus` (`Frame_Ready`, `Document_Loaded`, `Failed`), `Action_Load_Resp`, `Doc_ModifiedStatus`, `Action_Save_Resp`, `Doc_LastModifiedTime`, `App_TokenExpiring`, `App_TokenExpired`, `Session_Closed`, `UI_Close`. Sent: `Host_PostmessageReady`, `Disable_Default_UIAction`, `Action_Save`, `Reset_Access_Token`. For Epic 2: `Send_UNO_Command`, `Action_InsertGraphic`, `Insert_Button` |
| WOPI `CheckFileInfo` keys used | `BaseFileName`, `Size`, `OwnerId`, `UserId`, `UserFriendlyName`, `UserCanWrite`, `ReadOnly`, `LastModifiedTime`, `Version`, `PostMessageOrigin`, `EnableInsertRemoteImage`, `SupportsLocks`, `SupportsGetLock`, `SupportsUpdate`, `UserCanNotWriteRelative`, `UserPrivateInfo` (`AIProviderURL`, `AIProviderAPIKey`, `AIProviderModel`, `AIImageProviderURL`, `AIImageProviderAPIKey`, `AIImageModel`, `AIImageSize`). |
| `coolwsd.xml` keys used | `aliasgroup1=http://backend:80`, `ssl.enable=false`, `ssl.termination=false`, `net.frame_ancestors` for the dev frontend origin (deprecated upstream: `frame-ancestors` in `net.content_security_policy`). For the AI: `ai.enabled=true`, `ai.api_url=<OFFICE_WOPI_URL>` |
| `cool.js` surface used | `cool.callRemote`, `cool.document.on*` (Epic 2, not called yet) |
| MCP endpoint | Not used. Facts about `/cool/mcp` on CODE 26.04.7.1 are in "Spike 3.1". |

## Spike 3.1 — what `/cool/mcp` can do (2027-01-01)

Measured against CODE 26.04.7.1.1 in a container of its own, with Word files
of four real templates, one Word file with a header, a footnote, a comment, a
content control, a table style and a shaded cell, and two presentations.

**How it is called.** POST with JSON-RPC only (GET answers 405). A missing or
wrong key answers 401. A document goes in as base64 (up to 16 MB) or as the
`file_id` of `POST /cool/mcp/upload?filename=…`, which lives for 15 minutes.
It comes back in the answer, or as a `download_url` that works once. There is
no WOPI source: Collabora never fetches a file from us, and it never sees who
the person is. So our side checks the access and passes bytes.

**Tools.** `extract_document_structure`, `extract_link_targets`,
`convert_document`, `transform_document_structure`, `list_design_templates`,
`create_presentation`.

| Question | Answer |
| -------- | ------ |
| Replace text in a Word file | Works in body, table, header and footnote, 0.1–0.2 s. Bold, colours, styles, shading, comment, footnote and margins are kept. |
| Replace as tracked change | Works: `.uno:TrackChanges` first, then the replacement. Word shows it as one deletion and one insertion, by "LocalUser#52". |
| Fill a content control | Works by tag, alias or index. |
| Replace text on a slide | `ReplaceText` does nothing there and says nothing. |
| Set the text of a shape | `JumpToSlide`, then `SetText.<shape>`, 0.2–0.4 s. The text loses its own size: a title of 32 pt came back with 18 pt. |
| Change a spreadsheet | Not offered. |
| A text that is not in the document | No error: the file comes back unchanged. The caller has to compare. |
| A session somebody has open | Not reachable. The endpoint works on the bytes it got. |
| Many calls at once | Eight run (`max_running_tools`), the next one is told "The server is busy". The caller waits and tries again. |

**One fault to work around.** `transform_document_structure` answers "The
transform was not applied." for every `.docx` that LibreOffice did not write
itself, so for every file from Word. `convert_document` from docx to docx
first makes it work, and kept everything in the list above. Presentations do
not need the detour.

**Result: no-go for changing files.** Word text works well, slides do not,
spreadsheets not at all. An operator would have to switch the endpoint on and
hand out one key that opens it for everybody. A Word or PowerPoint file is a
ZIP of XML, and the text of a paragraph can be changed in place: nothing else
in the file is touched, not even by a save through LibreOffice. Worth another
look when the endpoint can take a WOPI source, or for tracked changes.

## Investigation baseline (2026-12-31)

CODE 26.04.7.1 is the pin. What changed since the 2026-09-02 baseline:

- **AI Assistant** (SDK, current): OpenAI-compatible `/v1/chat/completions`
  and `/v1/models`; image generation via `/v1/images/generations`. Configured
  in `coolwsd.xml <ai>`, WOPI `UserPrivateInfo`, or File > Options. Off by
  default. Since 26.04.5 the assistant has its own notebookbar tab, Calc and
  Impress have dedicated AI tools, and `show_ai_sidebar` /
  `show_ai_notebookbar` exist. Since 26.04.7 users can save prompts, a
  first-use notice can be shown (`ai.first_use_notice`), and a user can turn
  the assistant off.
- **What the assistant does today:** reads the document (or a section / cell
  range), drafts text with Insert at cursor, writes spreadsheet formulas and
  values, builds and edits slides, fills content controls, generates and
  inserts images. Every read and every change needs the user's approval.
- **What it does not do:** change page layout; restructure Writer tables;
  format spreadsheet cells. It does replace body text in place, contrary to
  the first reading (seen in step 1.2). A document larger than about 60 KiB
  is not summarised in one step; the assistant asks the user to pick a
  section or a range.
- **MCP:** shipped in 26.04.7.1 at `/cool/mcp`. JSON-RPC, bearer key, POST
  only. Tools convert, extract structure, transform and build documents.
  This is document processing, not driving an open editor session.
- **Extensions:** still an experimental preview. `manifestVersion` 0.1,
  `experimental_features` required, API may change in any 26.04 point
  release. Panel and command extensions both exist; zip deploy is documented.
- **postMessage API:** unchanged. Insert yes, read selection no without
  Python.
- Synaplan on 2026-12-31 has tool calling on `/v1/chat/completions` (#1685),
  `/v1/images/generations`, and the WOPI host (#2944). The editor view
  followed on 2027-01-01.

## Investigation baseline (2026-09-02)

Kept as the original record.

- Collabora Online / CODE 26.04 (July 2026): built-in AI Assistant sidebar
  for Writer/Calc/Impress against any OpenAI-compatible `/v1/chat/completions`
  (+ `/v1/models`), document actions via model tool calling; configured in
  `coolwsd.xml <ai>`, WOPI `UserPrivateInfo`, or per user; off by default.
  Also an MCP endpoint for external clients. Upstream issue #15997 reports a
  tool/permission loop with some OpenAI-compatible proxies.
- iframe-hosted extension framework: `browser/dist/extensions/<id>/manifest.json`
  (0.1), `cool.js` with `cool.callRemote` (JS-UNO in the kit) and document
  event hooks; gated by `experimental_features`.
- postMessage API: `Insert_Button` (classic toolbar only), `Send_UNO_Command`
  (e.g. `.uno:InsertText`), `Action_InsertGraphic` (`lok_allow`),
  `CallPythonScript` (pyuno packages required); cannot read the selection.
- Synaplan on 2026-09-02 had no `tools` on `/v1/chat/completions`. That gap
  closed in #1685. The WOPI host was still absent on 2026-11-02.
