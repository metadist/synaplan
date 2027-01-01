# Epic 3 — Uploaded office files are changed without losing their formatting

Status: done. Step 3.1 was a no-go for Collabora's MCP endpoint; 3.2 is #4449,
3.3 is `feat/office-cells-keep-formatting`
Depends on: nothing in the other epics

## Why

The document tools of the chat rebuild a file from our own model. That is
right for files Synaplan made. An uploaded file loses what the model does not
know: in Word images, header and footer, footnotes and most styles, in
PowerPoint the whole layout. The import reports that as `lossy`, the chat
tells the person, and they get a file that looks different.

The plan of September wanted to solve this with Collabora's MCP endpoint. The
spike (`STATUS.md`, "Spike 3.1") says no: it damages slides, leaves out
spreadsheets, and needs a key and a switch on every installation.

## Step 3.1 — Verification spike (done)

Recorded in `STATUS.md`. The name of this file stays, other notes link to it.

## Step 3.2 — Text changes inside the Word or PowerPoint file

Most requests are about text: a price, a name, a date, one more paragraph, a
bullet. For those the file is not rebuilt. Its XML is opened, the text of the
paragraph is changed, and the rest is written back as it was.

- New tools for a file our own model does not know (no stored version of it):
  replace text, add a paragraph after another one, remove a paragraph. They
  work in the body, tables, headers, footers and notes of a Word file, and on
  the slides of a presentation. A new paragraph looks like the one it follows.
- The model sees the paragraphs with a number each, so "the second price" has
  one meaning.
- A replacement that matched nothing is told to the model as an error.
- When the change needs more than text (a new table, a picture, another
  style), the model says so with a tool of its own, and the file is rebuilt as
  today, with today's warning.
- The result is a copy beside the original, as today. So a file somebody has
  open in the editor is never changed from outside.
- It needs no switch: the edit is offered today, it only loses less.

## Step 3.3 — Spreadsheets and saved tasks

- The same for cells: set values and formulas in the workbook the person
  uploaded, with styles, merged cells and charts left alone.
- The document step of a saved task uses both. No new capability in the
  planner.

Built with more than that: whole rows and columns can be added, and the
formulas around them follow, as in a spreadsheet program. The copy shows the
new results without being opened first, also in a preview and for the next
question in the chat.

Not in it, each a small step of its own when people ask for it: a chart
inside the uploaded file, deleting rows and columns, rows of a table in Word,
speaker notes, and the formats of LibreOffice (`.odt`, `.ods`, `.odp`).

## Acceptance

A person uploads a Word file with a header, a footnote, a picture, a content
control and a shaded table, and asks the chat to change a price. The new file
has the new price everywhere, and every other part of the file is byte for
byte as it was. The same for the title of a slide.
