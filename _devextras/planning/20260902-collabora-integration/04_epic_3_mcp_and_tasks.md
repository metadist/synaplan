# Epic 3 — Uploaded Word and PowerPoint files are changed without losing their formatting

Status: step 3.1 done, narrower go; steps 3.2 and 3.3 planned
Depends on: Epic 0 (locks, file access); independent of Epics 1–2

## Why

The document tools of the chat rebuild a file from our own model. That is
right for files Synaplan made, and for spreadsheets. An uploaded Word or
PowerPoint file loses what the model does not know: header and footer,
comments, footnotes, content controls, its table styles. The import reports
that as `lossy`, and the person gets a file that looks different.

CODE 26.04.7.1 ships an endpoint for other programs at `/cool/mcp`. It takes
a file, changes it with LibreOffice, and gives it back. Everything the change
does not touch stays. The facts are in `STATUS.md`, "Spike 3.1".

## Step 3.1 — Verification spike (done)

A document can be opened, changed and given back, so the epic goes on. It is
narrower than the plan of September:

- Word and PowerPoint only. Spreadsheets stay with our own tools.
- Bytes in, bytes out. There is no WOPI source and no open editor session.
- It is not registered as an MCP connector that people or the planner see.
  The key opens one shared endpoint that knows no user, and the raw tools
  take whole files. It is an engine behind our own document tools.

## Step 3.2 — Chat edit that keeps the formatting

- `Service/Office/Mcp/`: a small client for the endpoint (upload, convert,
  transform, extract), with the docx detour and a retry when it is busy. The
  URL is `OFFICE_CONVERT_URL`, the key a new variable
  (`OFFICE_MCP_KEY`). Without the key nothing changes.
- When a turn edits an uploaded Word or PowerPoint file and our own import is
  lossy, the tool loop gets tools that work on the file itself instead of the
  model tools: read the document, replace text (also as tracked changes),
  fill a field, set the text of a slide.
- A replacement that matched nothing is told to the model as an error, not as
  a success.
- The result follows the rules of today's edit: who may open the file, a new
  version or a copy, preview and search text built again.
- A file somebody has open in the editor (a WOPI lock) is not overwritten.
  The person gets the change as a copy, and is told so.

## Step 3.3 — The same edit in a saved task

- The document step of a saved task uses 3.2 for the same files. No new
  capability in the planner.
- Example to ship: "Every Monday 08:00 put the new figures into
  `<report>.docx` and send it as PDF to the team channel."

## Acceptance

A person uploads a Word file with a header, a footnote, a comment, a content
control and a shaded table, and asks the chat to change a price. The new file
has the new price everywhere, and everything else is as it was. The same for
the title of a slide. With `OFFICE_MCP_KEY` unset the chat works as today.
