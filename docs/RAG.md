> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution (1/6)**  
> **← Previous:** [2.9 AWS Marketplace AMI Operations](AWS_MARKETPLACE_LISTING.md) · **Next:** [3.2 Conversation Continuity & Deep Memory →](CONVERSATION_CONTINUITY.md)

# Knowledge Base & RAG System

> **In this guide:** How Synaplan turns uploaded documents, spreadsheets, images, audio, and files from OpenCloud, Nextcloud, and ownCloud.online into searchable knowledge—covering extraction chains (Tika, Docling, Collabora, OCR, Whisper), `bge-m3` embeddings, MariaDB `VECTOR` vs. Qdrant hybrid BM25 search, optional reranking, and owner-scoped sharing.

![RAG Search Interface](images/tour/rag-search.webp)

---

## End-to-End RAG Pipeline

```mermaid
flowchart LR
    U["1. Upload\n(PDF, Office, Image, Audio)"] --> E["2. Extract\n(Docling / Tika / OCR / Whisper)"]
    E --> C["3. Chunk\n(Heading-aware or Window)"]
    C --> V["4. Vectorize\n(bge-m3, 1024-dim)"]
    V --> S["5. Store & Index\n(MariaDB VECTOR or Qdrant)"]
    S --> Q["6. Scoped Search\n(+ Optional Rerank)"]
    Q --> G["7. Answer Generation\nwith Citations"]
```

1. **Upload** — Files are uploaded into **Library** (optionally organized into knowledge folders/groups). The same pipeline receives files from the OpenCloud, Nextcloud, and ownCloud.online apps: a person adds one file to a knowledge folder, or watches a folder or a file so new and changed files are sent in and stay searchable. See [File apps](CONNECTIONS.md#file-apps-opencloud-nextcloud-owncloudonline).
2. **Extract** — Synaplan runs the family extraction chain (`PLUGS`, configured under **Admin → AI infrastructure → Document reading**).
3. **Chunk & Vectorize** — Text is split into chunks (heading-aware for Docling markdown so tables stay intact) and embedded into 1024-dimensional vectors (default: `bge-m3`).
4. **Store** — Vectors are stored in **MariaDB 11.8+ native `VECTOR`** (default) or **Qdrant** (which adds a full-text BM25 index).
5. **Retrieve & Rerank** — Queries search across the caller's authorized owner scopes, optionally reorder candidates with a dedicated reranker, and inject the top passages into the prompt.

---

## Supported Formats & Extraction Chains

Extraction is governed by per-family chains (`EXTRACTION.CHAIN.*` in `BCONFIG` group `PLUGS`; see [CONFIGURATION.md — AI plugs](CONFIGURATION.md#ai-plugs-plugs)):

| Family | Supported Formats | Extraction Chain (Order of Execution) |
| ------ | ----------------- | ------------------------------------- |
| **Plain Text** | `.txt`, `.md`, `.csv`, `.html` | Native parser |
| **Documents & Office** | `.pdf`, `.doc`, `.docx`, `.rtf`, `.odt`, `.xls`, `.xlsx`, `.ods`, `.ppt`, `.pptx`, `.odp`, Apple iWork (`.pages`, `.numbers`, `.key`) | Optional **Docling** sidecar (layout/table-aware markdown) → structured Office reader (sheet-by-sheet with `A1` coordinates; slide-by-slide with grouped shapes, tables, chart data, picture alt text and speaker notes) → **Collabora CODE** conversion → **Apache Tika** → PDF page reader (text layer per page, vision model only for picture pages). Each step's text passes a sense check before it is accepted; see [Sense check and partial reads](#sense-check-and-partial-reads) |
| **Images** | `.png`, `.jpg`, `.jpeg`, `.gif`, `.webp`, `.tiff`, `.bmp` | Vision model description / Tesseract OCR |
| **Audio** | `.mp3`, `.wav`, `.ogg`, `.m4a`, `.opus`, `.flac`, `.webm`, `.aac`, `.wma` | Cloud STT provider or local **Whisper.cpp** (with FFmpeg) |
| **Video** | `.mp4`, `.mov`, `.webm` | Audio transcript + key-frame vision description |

### Sense check and partial reads

A step in the document chain wins only when its text makes sense for the
file. Text that is long enough is not enough: a 40-slide deck that yields 40
empty slide headings, or a scanned PDF that yields only its page footers, is
not a read.

- **Sense check.** For PDFs, text documents and decks, the gate counts the
  letters and digits on each page or slide. A step is `thin` when more than
  half of the pages or slides hold almost nothing, and `unreadable` when the
  text is mostly broken glyphs. Neither wins; the chain moves on to the next
  step. This check always runs for these formats and does not depend on
  `EXTRACTION.QUALITY.apply_to`.
- **A count beats a flat text.** Once a step has counted the pages or
  slides and found some empty, the count stays for the rest of the chain,
  also when that step had no usable text at all (a deck of pictures only).
  A later step that cannot count them (Tika reads a deck as one flat text)
  ends the chain as a complete read only when its text is enough to fill
  the empty pages or slides as well: the letters and digits the counting
  step read, plus 40 for each page or slide it found empty. Lines that
  repeat, such as a footer on every slide, count once, with or without a
  page number (`Page 3 of 40`). A numbered line counts as a footer only
  when it comes back on at least half of the pages and its number can be
  a page of the document; a counter with a total (`3/40`, `3 of 40`)
  must name the page count. Every other figure is data, so two table
  rows that differ in their numbers are two rows. Otherwise the text is
  one more partial candidate with the known count. Between two
  candidates with the same count, the one with fewer empty pages or
  slides wins. A partial read that could not count the pages itself (a
  PDF read that stopped early) takes the total an earlier step counted,
  with its own number of pages read.
- **Deck reader** (`structured_office`). Chart figures are kept digit for
  digit. A chart is cut only past 50 series or 500 points per series, and
  the text then says how many were left out. A category axis with several
  levels keeps all of them (`2026 / Q1`).
- **PDF page reader** (`pdf_vision`). Reads the PDF's text layer page by
  page. Pages with real text are kept as they are. Pages without text, and
  pages whose text is broken glyphs (`(cid:12)` codes from fonts without a
  character map), are rendered and sent to the vision model, up to
  `RASTERIZE_PAGE_CAP` pages. No new page is sent once 60 seconds have
  passed or after two provider failures in a row; what was read by then is
  kept. A call that is already running ends on the provider's own timeout.
  Rendering the pages has one time limit for the whole file, however the
  pages are spread. When the text layer cannot be read at all, the page
  count comes from `pdfinfo`. When that fails too and the read stopped
  early (the page cap was reached, the rendering was cut off, or a
  rendered page got no answer), the result counts as partial, not as the
  whole file.
- **Partial read.** When no step reads the whole file, the best thin result
  is kept instead of an error. Its text starts with one line,
  `[Reading note: only 10 of 40 pages of this document could be read. …]`,
  so the chat model and the search index both see that pages are missing.
  Without a page count the line says that only part of the document could
  be read.
  The Markdown form of the result, which the index is built from when
  there is one, starts with the same line.
  The file's extraction meta carries `quality: partial` and
  `coverage: {unit, total, unread}`. The chat upload response
  (`POST /api/v1/messages/upload-file`) reports the same as
  `extraction_quality` and `extraction_coverage`, and the chat shows a
  warning with the page count.
- **Nothing readable.** When every step returns nothing or broken glyphs,
  the upload fails with the normal "could not read this file" error.
- **Time.** Once one step has produced a usable partial read, later steps
  are skipped after 45 seconds in the chain. Tika is not retried on a
  timeout or a 4xx reply, because the same file gets the same answer.

### Document Processing Levels on Upload

When uploading documents via the UI or API (`process_level`), you choose how far the upload pipeline runs:

| Level | Parameter | What Happens (Documents) | When to Use |
| ----- | --------- | ------------------------ | ----------- |
| **Store Only** | `store` | Saves the file on disk without extraction | Output artifacts from Secure Compute or Desktop skills |
| **Extract Only** | `extract` | Extracts text, no vector embeddings | Quick one-off preview in a single chat |
| **Extract + Vectorize** | `vectorize` | Extracts text, chunks it, and stores embeddings | Standard Knowledge Base / RAG search (default; any unknown value such as `analyze` falls back to `vectorize`) |
| **Full Analysis** | `full` | Extracts and vectorizes; the AI-processing step currently returns `ai_processed: false` (*"AI processing not yet implemented"*) | Reserved for full upload-time AI processing |

> **Large files:** a file is embedded and stored a few chunks at a time, so the memory it takes does not grow with their number. What is not in the index after about 20 seconds goes on in the worker: the answer then says `status: vectorizing` and `vectorized: false`, and the file turns `vectorized` on its own. The worker takes a few seconds of one file per message, so other files have their turn in between. The text still to be indexed lies beside the stored file until then. A run that breaks off goes on where it stood; one that cannot ends with `vector_state: failed` and a reason in `failure`, and can be started again. A single stretch of eight chunks that the model never takes is left out, and the rest of the file is searchable.

> **Media uploads (images, audio, video):** Uploading an image, audio, or video file stores the file and returns `media_pending_describe: true` without running extraction or vectorization at upload time (even when `process_level` is `vectorize` or `full`). To transcribe or describe media and index it into RAG, call `POST /api/v1/files/{id}/describe` (the **Describe, vectorize & sort** action in the Library UI).

---

## Vector Storage: MariaDB VECTOR vs. Qdrant Hybrid Search

Synaplan supports two vector backends (`VECTOR_STORAGE_PROVIDER`, managed under **Admin → AI infrastructure → Knowledge search**):

| Capability | MariaDB 11.8+ `VECTOR` (Default) | Qdrant (`http://qdrant:6333`) |
| ---------- | -------------------------------- | ----------------------------- |
| **Semantic Search** | Cosine distance (`VEC_DISTANCE_COSINE`) | Cosine similarity |
| **Keyword / Exact Match** | Meaning-only (no keyword leg) | **Hybrid BM25 + Vector**: creates a full-text index on chunk text on first use. Rare terms (article numbers, product SKUs) are weighted by exact corpus IDF within the searcher's scope; words appearing in >50% of chunks are ignored. Keyword and vector hits are combined via reciprocal rank fusion. |
| **AI Memories & Digests** | Requires Qdrant | Powers user memories, message digests, and feedback analysis |

---

## Reranking

After vector (or hybrid) retrieval, an optional rerank model can re-score a wider candidate pool and keep the best `k` passages. Reranking is **off by default** (`RERANK.ENABLED = 0`).

1. Storage fetches `min(k × RERANK.CANDIDATES_MULTIPLIER, 100)` candidates (default multiplier: `4`).
2. The bound catalog rerank model (TEI `openaicompatible`, Jina, Cohere, or Voyage) scores each candidate (truncated to `RERANK.MAX_CANDIDATE_CHARS`, default `2000`) within `RERANK.LATENCY_BUDGET_MS` (default `800` ms).
3. On success, the top `k` chunks are returned with `rerank_score`.
4. On timeout, HTTP error, or empty output, the pipeline degrades gracefully and keeps the first `k` chunks in embedding order so chat still answers.

`RERANK.LLM_FALLBACK = 1` uses the summary model for listwise ranking only when **no** dedicated rerank model is bound—never as a retry when an HTTP reranker times out. Configure and test under **Admin → AI infrastructure → Knowledge search → Reranking**.

### Evaluating Rerank & Hybrid Recall

Compare rerank off vs. on against a user's live vector store:

```bash
docker compose exec -T backend php bin/console app:rag:eval-rerank \
  --user=<id> --k=5 --report=var/rerank-eval.md
```

The report measures `recall@5`, `MRR`, and `p50`/`p95` latency (off vs. on). Note that the command requires a bound rerank model (or `LLM_FALLBACK=1`) and temporarily flips `PLUGS.RERANK.ENABLED=1` during the "on" pass—run it off-peak on busy instances.

To evaluate Qdrant hybrid search (keyword + vector rank fusion) without touching the rerank switch:

```bash
docker compose exec -T backend php bin/console app:rag:eval-rerank --hybrid --user=<id> --k=5
```

---

## Sharing & Search Scopes

Documents are **private by default**. A RAG search **never** runs without an explicit, non-empty list of owner scopes:

- **Your own files** are always scope 1.
- **Shared folders (`IAM.SHARING_ENABLED`)**: When someone shares a knowledge folder (or a referenced chat file) with you or your group at permission **Can use** or higher, that owner+folder becomes an additional search scope. Hits from shared files carry `shared: true` and the owner's display name.
- **Can view is not searchable**: A share with **Can view** lets a person browse the folder in **Library**, but never injects its chunks into RAG searches.
- **Research runs**: Deep research only searches and reads files when files are enabled as a source for that run, re-verifying the share before opening each file.
- **Public link sharing**: Individual files can also be shared externally via token-based links with optional expiry dates.

---

## Configuration & API Reference

### Environment Defaults (`backend/.env`)

```bash
# Default search parameters
RAG_DEFAULT_THRESHOLD=0.5
RAG_DEFAULT_LIMIT=10

# Optional Qdrant URL (started automatically by docker-compose.yml)
QDRANT_URL=http://qdrant:6333
# Same value as QDRANT__SERVICE__API_KEY when Qdrant requires authentication.
QDRANT_API_KEY=
```

### HTTP API Endpoints

```bash
# 1. Upload and index a document
POST /api/v1/files/upload

# 2. Semantic / hybrid search across authorized scopes
POST /api/v1/rag/search
{
  "query": "quarterly sales report for DACH",
  "threshold": 0.5,
  "limit": 10
}

# 3. Fetch file metadata or content
GET /api/v1/files/{id}
```

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution (1/6)**  
> **← Previous:** [2.9 AWS Marketplace AMI Operations](AWS_MARKETPLACE_LISTING.md) · **Next:** [3.2 Conversation Continuity & Deep Memory →](CONVERSATION_CONTINUITY.md)
