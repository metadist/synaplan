# Epic 3 — Collabora's MCP endpoint driven by Synaplan tasks and agents

Status: planned, scoped after a short verification spike
Depends on: Synaplan MCP connector layer, Epic 0 for file access;
independent of Epics 1–2

CODE 26.04.7.1 (released 2026-12-28) ships a **Model Context Protocol**
endpoint at `/cool/mcp`. It is off unless `ai.mcp.enable` is on and
`ai.mcp.api_key` is set. Clients POST JSON-RPC with the key as a bearer
token. The tools named in the release notes convert, extract structure,
transform and build documents. That is document processing without an open
editor session. It is not a remote control of Writer, Calc and Impress.

For Synaplan this may still be the server-side path for saved tasks and
agents, if a document can be opened, changed and saved with LibreOffice
fidelity. The spike decides that. Do not assume the September tool list
(text insert, cell fill, slide outline).

## Step 3.1 — Verification spike (time-boxed)

Record in `STATUS.md`:

- Confirm path `/cool/mcp`, POST-only JSON-RPC, bearer key, and how a
  document is addressed (inline base64, `file_id` after upload, or a WOPI
  source).
- The tool list the pinned image actually exposes, per document type, and
  whether a WOPI document from **our** host (Epic 0 tokens) can be opened,
  changed and saved back.
- Concurrency: does an MCP call share state with a live editing session?

Go/no-go: proceed only if a document can be opened, changed and saved
through MCP. If the tools only convert and transform structure, record a
narrower Epic 3 (PDF export, content-control fill, slide extract) or a
no-go, and leave live editing to Epic 1 and the office-docs tools.

## Step 3.2 — Connector

- Register Collabora as an MCP connector in Synaplan's connector layer
  (system-level, admin-configured; URL is the node-local `collabora:9980`
  `/cool/mcp`, never public). Auth is the MCP bearer key; per-request
  document access uses whatever the spike found, scoped so the connector
  can never touch a file the user cannot.
- Expose a small, curated capability set to the planner rather than the raw
  tool list. The September names (`office.applyInstructions`,
  `office.insertSection`, `office.fillRange`, `office.addSlides`,
  `office.exportPdf`) stay candidates. Keep only those the spike proved.

## Step 3.3 — Tasks and multitask

- `Capability::DocumentEdit` runner in the multitask executor that prefers
  the office-docs Phase B structured tools when the file has a model, and
  the Collabora MCP connector otherwise (uploaded files with formatting we
  must not lose).
- Saved task example to ship as a template: "Every Monday 08:00 update the
  KPI sheet in `<file>` from `<data source>` and export a PDF to the team
  channel" — ties together connectors (data), MCP (edit), engine (PDF) and
  channels (delivery).
- Provenance: a task-driven edit writes a revision with `source=binary`
  (office-docs Phase B rule) and refreshes thumbnail and PDF cache.

## Acceptance

Only after the spike is a go: a saved task changes a formatted uploaded
`.xlsx` (styles, merged cells, charts intact) through Collabora MCP, the
file's thumbnail updates, and a user who has the file open in the editor
sees the change arrive. If the spike is a no-go or a narrower go, replace
this acceptance with the tools the spike actually proved.
