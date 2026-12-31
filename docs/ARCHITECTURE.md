> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (2/11)**  
> **← Previous:** [5.1 Local Development Workflow](DEVELOPMENT.md) · **Next:** [5.3 Adding an AI Provider →](PROVIDERS.md)

# Backend Architecture & Request Lifecycle

> **In this guide:** How the Symfony backend in `backend/` is structured—covering the Deptrac layer contract, size and thin-controller ratchets, FrankenPHP worker pools, and the end-to-end execution paths for `MessageProcessor`, `ChatHandler`, `StreamController`, channel turns, `MediaGenerationHandler`, `AiCallPipeline`, `ProviderCatalog`, `ToolInvoker`, and GDPR account erasure.

**On this page:**
- [Layers (Deptrac)](#layers) · [Size Limits (`SizeRatchetTest`)](#size-limits)
- [Runtime Config (`RuntimeConfigAssembler`)](#runtime-config--get-apiv1configruntime) · [Readiness (`/api/health/ready`)](#readiness--get-apihealthready) · [Two Worker Pools](#two-worker-pools)
- [Chat Turn (`ChatHandler`)](#chat-turn--chathandler) · [Chat Stream (`StreamController`)](#chat-stream--postget-apiv1messagesstream) · [Message Turn (`MessageProcessor`)](#message-turn--messageprocessor)
- [Channel Turns (Widget, Email, WhatsApp)](#channel-turns) · [Media Turn (`MediaGenerationHandler`)](#media-turn--mediagenerationhandler) · [File Analysis (`FileAnalysisHandler`)](#file-analysis--fileanalysishandler)
- [Provider Adapters (`AiCallPipeline` & `ProviderCatalog`)](#provider-adapters) · [Tool Path (`ToolInvoker`)](#tool-path)
- [Tagged Collections, Account Erasure & System Settings](#lists-are-tagged-collections) · [Research Runs](#research-runs) · [Where New Code Goes](#where-new-code-goes)

---

How the Symfony backend in `backend/` is put together, and where new code
goes. Two checks keep the shape: deptrac enforces the layers, and the size
ratchet keeps classes and methods small. Both run in `make ci-local` and CI.

The request paths below were "god classes" until the code cleanup V2 and V3
sprints (`_devextras/planning/2026-archive/20261014-code-cleanup-V2/`,
`_devextras/planning/2026-archive/20261015-code-cleanup-V3/`). The runtime
config and the chat turn sections describe the code of
[#2498](https://github.com/metadist/synaplan/pull/2498) and
[#2499](https://github.com/metadist/synaplan/pull/2499); the message turn,
file analysis and tagged-list sections the V3 pull requests
[#2512](https://github.com/metadist/synaplan/pull/2512)–[#2514](https://github.com/metadist/synaplan/pull/2514).

## Layers

```mermaid
flowchart TD
    E["Entrypoint<br/>Controller, Command"]
    A["Application<br/>Service, AI, MessageHandler, Realtime, Security, …"]
    R["Repository"]
    N["Entity"]
    S["Shared<br/>DTO, Model, Attribute, Exception"]
    E --> A
    E --> R
    A --> R
    A --> N
    R --> N
    N --> R
    N --> S
    A --> S
    R --> S
```

| Layer | Namespaces (`App\…`) | May use |
| ----- | -------------------- | ------- |
| Entrypoint | `Controller`, `Command` | Application, Repository, Entity, Shared |
| Application | `Service`, `AI`, `Mcp`, `Realtime`, `Plug`, `Prompt`, `Module`, `Runtime`, `Message`, `MessageHandler`, `EventSubscriber`, `EventListener`, `Security`, `Seed`, `Observability`, … | Application, Repository, Entity, Shared |
| Repository | `Repository` | Repository, Entity, Shared |
| Entity | `Entity` | Entity, Repository, Shared |
| Shared | `DTO`, `Model`, `Attribute`, `Exception` | Shared |

`backend/deptrac.yaml` is the source of truth. `make -C backend deptrac` fails
on a new violation. The baseline (`deptrac.baseline.yaml`) only lists what
predates the gate and may only shrink: fix the import (move a value object to
`App\Model\`, pass a value instead of a service), never add an entry.

Controllers are thin, and a gate says so beside deptrac and the size ratchet
below: `tests/Architecture/ThinControllerTest.php` allows a controller method
at most 50 lines and no `EntityManagerInterface` or `AiFacade` in a
constructor or action — queries go to a repository, writes to a repository
or service, an AI call behind its domain service (`DocumentSummarizer`,
`MemoryInputParser`, `InputEnhancer`). `thinControllerBaseline.json` freezes
the offenders that predate the gate; they may only shrink or leave, and
`UPDATE_THIN_CONTROLLER=1` regenerates it. `make -C backend metrics` prints
the three counts. Those two names are an exact reflection check rather than
a deptrac layer: `AiFacade` is application code the entry layer may use.

## Size limits

A file has at most 800 lines, a constructor at most 10 parameters, a method
body at most 100 lines. `make -C backend metrics` prints how many files,
constructors and methods exceed that, with the largest of each kind.

`tests/Architecture/SizeRatchetTest.php` freezes every offender that existed
when the limits came in (`sizeRatchetBaseline.json`). A frozen entry may
shrink or disappear, never grow, and a new offender fails the test. When the
test goes red, put the new code into a class of its own instead of the one
that is already too big. After shrinking a class, regenerate the ledger with
`UPDATE_SIZE_RATCHET=1` — its diff contains removals only.

Value objects count too: a constructor with eleven fields is split into
smaller objects that each mean something (see the stream request below).

## Runtime config — `GET /api/v1/config/runtime`

`ConfigController` only delegates. `RuntimeConfigAssembler` merges the
payload from services tagged `app.runtime_config.contributor`: auth, billing,
chat, features, branding, speech and modules each own their part. `features`
is merged one level deep; every other top-level key belongs to exactly one
contributor, and a second writer throws. A new runtime key is a new
contributor, not a new branch in the controller.

The model routes of the same controller delegate to `ModelListingService`,
`ModelDefaultsService`, `RoutingModelsService` and `ModelAvailabilityCheck`.
Large OpenAPI response schemas live in `App\Attribute\OpenApi\Config\*`, so
the routes stay in one controller: the spec orders `paths` by route
registration, and the frontend pins a hash of the spec.

## Readiness — `GET /api/health/ready`

`GET /api/health` reports providers, Whisper and Redis. Whisper's probe
(`whisper --help` and the model scan) is cached for five minutes when it
succeeds and for one minute when it fails, so a health poll does not start
a program on every call. The result is kept per server, because the binary
and the models live on each server. A missing binary is not cached.

`GET /api/health/ready` is the short probe for a load balancer or the
watchdog. It pings Redis and returns `status` plus that Redis result. It
does not ask a provider, does not start a program and does not query the
database. Redis down is `503`, the same rule as `/api/health`. Both are
public. `GET /api/health/probe` stays the authenticated check.

## Chat turn — `ChatHandler`

`App\Service\Message\Handler\ChatHandler` answers a message with the model the
person chose. It is a short orchestrator; every turn runs through the same
stages in `App\Service\Message\Chat\`:

| Stage | Produces |
| ----- | -------- |
| `ChatTurnContextLoader` | `ChatTurn`: runtime profile, topic prompt, knowledge base, memories |
| `ChatModelSelector` | `ChatModelChoice`: "Again" > widget > agent > prompt > default; retired models swapped; image model fallback |
| `ChatSystemPromptAssembler` | `ChatSystemPrompt`: sections in channel order, or a user-turn fallback for models without a system role |
| `ChatMessageAssembler` | the provider messages |
| `ChatRequestOptions` | document schema, routing tools, token ceiling, sampling, reasoning level |
| `ChatReplyGenerator` | `ChatReply`: document tool loop or chat call, with the cut-off and empty-answer checks |
| `PendingMemoryExtraction` | the memory job, dispatched now or after the reply is stored |

`handle()` serves the buffered channels (email, webhook, MCP, Telegram) and
`handleStream()` the web chat and the widget. Each stage has a
`forBufferedTurn()` and a `forStreamedTurn()` that share their private
sections. The remaining differences between the two (when a deferred routing
decision is checked, the voice rules, how a generated file is delivered) are
named in the stage that owns them. Aligning them is behaviour work and shows
in the prompt snapshots of `tests/Characterization/`.

## Chat stream — `POST|GET /api/v1/messages/stream`

`StreamController` keeps its four routes and their OpenAPI attributes and
delegates:

```mermaid
flowchart LR
    C["StreamController"] --> Q["StreamRequestResolver"]
    Q --> T["StreamTurnRequest"]
    C --> O["ChatStreamOrchestrator"]
    O --> P["StreamTurnPreparer"]
    O --> M["StreamModelRouting"]
    O --> X["StreamChunkRelay"]
    O --> F["StreamFailureReporter"]
    O --> W["StreamReplyPersister"]
    O --> D["StreamCompletion"]
    M -.-> B["NonStreamingTurn"]
```

- **Request.** `StreamRequestResolver` turns the request into a typed
  `StreamTurnRequest`: the caller (signed-in person, widget visitor, guest —
  `StreamCallerResolver`), the pinned agent (`StreamAgentPinResolver`),
  the input, the options and the incognito history. A request that cannot
  start a turn becomes a `StreamRequestRejected` with its JSON error, or the
  guest-limit event.
- **Turn.** `ChatStreamOrchestrator` runs inside the streamed response:
  report a rate limit, open the resumable run, prepare the chat and the
  incoming message, route a model that cannot stream to `NonStreamingTurn`,
  relay the chunks, then report a failure or store the reply and send
  `complete`. Every path closes the run; nothing is left "running".
- **Wire.** `SseWriter` writes one `data:` frame per event and records it in
  the run, so a client that reloads can re-attach. The event names are an
  external contract: the web chat, the widget, the desktop and the mobile
  apps read them. A new event is a `feat:` with frontend work.
- **Pump.** When `RUNTIME.STREAM_PUMP` is `all` and the percent selects the
  turn, a signed-in web chat is queued and the request only copies frames.
  The `pump` role runs the same orchestrator and writes those frames to
  `chatrun:{id}:stream`. The switch is off until an operator turns it on.
  Guests, widgets, incognito turns and the gateways stay in the request.
  `SYNAPLAN_RELAY=1` sends the long routes to the watchdog, which copies
  the same frames and checks the attach token.
- **Stop.** `CancelledTurns` flags a turn the caller owns and stores the
  partial answer the client sends.
## Two worker pools

Production worker mode runs two FrankenPHP pools from
`_docker/backend/synaplan-worker-mode.Caddyfile`. `streams` takes the long
routes (chat and its re-attach, the widget message, both gateways, the
dictation session stream, TTS and `/mcp`). `api` takes every other request,
including the usage CSV export and a one-shot transcription that only
streams a result it already has. `FRANKENPHP_STREAM_WORKER_NUM` defaults to
`FRANKENPHP_WORKER_NUM`, so stream capacity stays what it is today and short
requests get a pool of their own. A request that waits longer than
`FRANKENPHP_MAX_WAIT_TIME` (15 seconds) is a 503. FrankenPHP writes that
503 itself, so the public listener proxies PHP to `127.0.0.1:9080` in
worker mode and replaces only that status with a `server_busy` body and
`Retry-After: 5`, readable from another origin. A CORS preflight for a long
route goes to the `api` pool, so a full `streams` pool cannot refuse it. The
entrypoint trusts that localhost hop, which keeps the
client address Caddy accepted. Dev and the ordinary test stack stay on
`php_server` directly and do not proxy.

Adding the stream pool holds one more set of database connections on each
web node. Check Galera `max_connections` before enabling it, and enable it
on one node first. [Capacity and Sizing](CAPACITY.md) turns the pool sizes
into answers at once per server and servers per installation.

- **Database.** A FrankenPHP worker keeps its Doctrine connections between
  requests, so a held connection follows every worker, streaming or idle.
  `DatabaseConnectionRelease` closes every open connection that is outside a
  transaction; Doctrine reconnects on the next query. `ChatReplyGenerator`
  calls it right before the provider stream of a chat answer (web chat and
  widget) and once more on the stream's first chunk, because provider setup
  (endpoint, credentials) can reconnect in between;
  `StreamedResponseConnectionRelease` calls it on `terminate`
  after every `StreamedResponse`, so a worker idle between streams holds
  none. The gateways (`/v1/chat/completions`, `/v1/messages`) and file
  analysis give theirs back only after the response for now: their
  provider calls run through `AiFacade` and the gateway loops, which the
  size ledger freezes; the before-call release joins the AI call pipeline
  (architecture update, S1).

`tests/Characterization/StreamTranscriptCharacterizationTest.php` locks the
ordered event names and payload shapes of six turns; a split that changes a
frame fails it.

## Message turn — `MessageProcessor`

Below the stream (and below email, MCP, Saved Tasks and webhooks),
`App\Service\Message\MessageProcessor` runs one turn. `process()` is the
buffered turn, `processStream()` the streamed one; both run the same stages
in `App\Service\Message\Processing\`:

| Stage | Does |
| ----- | ---- |
| `TurnClassificationResolver` | fixed prompt, Again, forced image description or the AI sorter; the `classifying` / `classified` statuses; the prompt behind the topic |
| `TurnHistoryLoader` | incognito, chat or legacy history; the rolling summary of older turns |
| `TurnWebSearch` + `LinkedContentReader` | pasted links first (Confluence and Jira through the user's connection), then the search decision, the search and the page reads |
| `TurnDispatcher` | the `generating` status, then the task plan executor or the inference router; the handler's effective classification |
| `TurnStatus` | one turn's statuses, to the caller's callback and the log |

Both turns decide alike. A turn is classified once, with its history; the
caller's widget flag and knowledge-base scope go on the classification. When
the sorter does not run, the caller's language wins, then the message's own,
then English (`auto` for a fixed prompt). The prompt is looked up once in the
turn's language: its metadata on the classification, the bundle in
`resolved_prompt_data`. Web results travel in `options['search_results']`.

Of the differences code cleanup V3 named, three stay, each because only one
transport has what it needs:

| Difference | `process()` (buffered) | `processStream()` (streamed) | Why |
| ---------- | ---------------------- | ---------------------------- | --- |
| `complete` / `error` status | reported by the turn | reported by the caller | the stream's caller owns its terminal events; a buffered caller has no stream |
| A user's Stop | a generic failure | `cancelled: true` | only a stream has a Stop button |
| Phase timings | none | a `PerfTimer` per phase | only the stream has a consumer for them |

A buffered turn's `classified` status also carries the verdict.
`MessageTurnCharacterizationTest` pins both turns and the sorter calls each
makes; `TurnAlignmentTest` pins every aligned rule. The moved code keeps weak
typing (no `strict_types`) until its boundaries are typed.

A model the user picked routes by one rule. A model override in
`MessageClassifier` and an Again in `TurnClassificationResolver` both ask
`Capability\TopicIntentRule`: the model's tag names the kind of answer when
it can (media tags `mediamaker`, vision and analysis tags `general`, document
tags `officemaker`); any other tag, a chat model among them, keeps the
message's topic, so a custom prompt survives, and a message without one goes
to `general` (the placeholders `UNKNOWN`, `CHAT` and `CONTINUE` are no topic).
The intent comes from `SystemCapabilityRegistry`, then the routing aliases,
else chat. A media route takes a media model: a chat model kept on a media
topic leaves the choice to the media handler's default.
`OverrideAndAgainRoutingTest` pins both paths on one table.

`MessageClassifier::classify()` is a cascade of steps in
`App\Service\Message\Classification\`, in the order it runs. The first step
that decides returns, before the AI sorter's paid call:

| Step | Decides |
| ---- | ------- |
| `SlashCommandRoute` | on every channel (#2280): a bare command answers with its usage hint, even for a pinned agent; a tool command (`/pic`, `/vid`, …) routes to its tool; `/search` and `/docs` with an argument become overlays on whatever classifies the rest (`SlashOutcome`); `/docs <query>` without a pin searches the knowledge base |
| `AgentPinRoute` | a pinned agent answers with its own prompt and models, asking the sorter only whether the turn needs the web |
| `FastPathClassifier` | an obviously plain chat message in a certain language skips the sorter (`CLASSIFIER.FAST_PATH_ENABLED`, off by default) |
| `AgainOverride` | the prompt or the model a user picked for an Again (`BMESSAGEMETA`) |
| `AttachmentIntent` | a document, audio or video goes to file analysis (#595, #722), unless it is an office edit, a merge or PDF export, or a demand for a new file (#2047) |
| `EmbeddingRoute` | a confident anchor match for a system topic (Phase 8, `EMBEDDING_ROUTER`, off by default); a match declined for its language (`EmbeddingVerdict`) also keeps the deferral off |
| `RoutingDeferral` | hands the decision to the answering call's hand-off tools when the account's chat provider can call tools (Phase 9, `NATIVE_TOOL_ROUTING`, off by default) |
| `SorterVerdict` | the AI sorter (`DEFAULTMODEL.SORT`, reading `SorterInput`), then the overlays on its verdict: media type, the describe reroute (#1237), the planner for code on files and for a spoken answer, a forced search, duration, resolution, input mode |

`ThreadArtifacts` (what the previous turns produced), `ConfidentLanguage`
and `SelfAwareQuestion` (a question about Synaplan itself, which only the
sorter routes) serve several steps. A turn that asks for a new file or a
spoken answer skips the embedding router and the deferral, because only the
sorter and the planner deliver it. `RoutingCharacterizationTest` pins the
cascade, including the cases where two steps compete.

## Channel turns

A channel's entry point reads as its stages, in order. Each stage is a
service and hands the next one a typed value, never the request or a loose
array.

**Widget** — `WidgetPublicController::message()`, `App\Service\Widget\Turn\`:

| Stage | Does |
| ----- | ---- |
| `WidgetTurnGate` | admits the visitor's message as a `WidgetTurn` or refuses it (`WidgetRequestRefused`): the body, the widget and its owner's limits, the domain (`WidgetDomainGuard`), the session (`WidgetSessionResolver`, the owner's test and internal mode), the session's message limit, the owner; records the visitor's country |
| `WidgetConversation` | stores the message (`StoredVisitorMessage`): the session's chat or a new one with the welcome, the live dashboard event, the trigger-phrase page (`WidgetHandoff`), the session's own files, one flush for counter, preview and chat link; `awaitOperator()` when a person runs the session |
| `WidgetReply` | streams the AI answer through `SseWriter`, detached from the connection and recorded as a resumable run; `WidgetAnswerChunks` turns chunks into frames, `WidgetAnswerStore` keeps the finished answer |

A turn that got no answer has one status on every channel: `Message::STATUS_FAILED`
(`failed`). The chat stream, the queue worker, a saved task run, the widget and
the stuck-chat reaper all write it, and `FailedTurnStatusTest` fails when a
writer spells a failure itself. That test reads the code as PHP tokens: every
`setStatus()` with `'error'` or `'failed'` among its arguments, whatever the
receiver is called (a file, a mail handler, a run and a job have a status of
their own and are left out by name), and every call that hands over a Message
together with such a string. The widget's visitor limit and its export skip
failed messages, so a visitor message that fails also leaves the session's
counter: `WidgetSessionService::failVisitorMessage()` is the one place that
does both, once per message. The request that owns a message and the reaper
are two processes, so the database decides it in one statement
(`WidgetSessionRepository::refundFailedVisitorMessage()`): the status changes
only while the message is not failed yet, and the count goes down by one from
what the row holds then. A failed message stays failed. An answer that arrives
after the reaper gave the turn up is kept, and
`WidgetSessionService::completeVisitorMessage()` completes the visitor's
message only while its row is not failed: completed again it would be answered
and uncounted, and a failure after that would take it off the count twice.
`WidgetAnswerStore` completes the message and stores the answer in one
transaction, so a worker that stops in between leaves the message waiting and
the reaper still finds it. Only those two rows are in it: a generated file is
registered after the commit, because `GeneratedFileRegistrar` names the file
under a lock and queues its preview, and both need the file row committed.
`ChatTurnCompletedListener` queues its event with a delay when the flush ran
inside a caller's transaction, so a watcher that reloads on it finds the
answer. A session that was deleted after the reaper read
its batch has no count to take from; its message is failed all the same. The
reaper reads a message again after its refund and holds no status to write, so
its one flush for the batch puts nothing over what the message's own request
stored in between. The visitor's row, its count, the session's chat and a
note on the message of which session counted it (meta `widget_session`,
`WidgetSessionService::countVisitorMessage()`) are written in one flush, so a
refund never takes back a count a message did not add. Counting a new message
is still a write of the number the request holds, as it was before. The
reaper refunds by that note and reads the sessions of a whole batch in one
query. It does not go by the chat: an earlier release took the chat id from
the browser, so the session a chat names today need not be the one that
counted a message in it. A visitor message without the note (stored by an
earlier release) or whose session is gone is failed under the same condition,
only while it is still stuck, and no counter moves. Rows an earlier release
stored as `error` are not rewritten and stay counted.

`WidgetTurnCharacterizationTest` pins every way the turn's output leaves —
frames, stored rows, realtime events, Slack, Discord, usage, generated
media, the run and the flush count — over nineteen cases.

**Inbound email** — `WebhookController::email()`, `App\Service\Email\Turn\`:

| Stage | Does |
| ----- | ---- |
| `InboundEmailIntake` | accepts the relay's email as an `InboundEmail` (with its `EmailThread`) or answers it without a turn (`InboundEmailAnswered`): the payload, a raw MIME body read as its text, the keyword, the idempotency check (a redelivery is a duplicate, never answered twice), the sender's account and its limit; a refused sender and a spent limit are told by mail |
| `EmailConversation` | stores the email in the sender's email chat (`StoredInboundEmail`) with its metadata and attachments; an audio attachment asks for a spoken reply |
| `EmailReply` | answers by mail: the usage and the stored answer (`EmailAnswerStore`), the spoken reply (`EmailVoiceReply`), the reply in the same thread with its files (`EmailReplyAttachments`) and doc links; a failed answer still mails the sender |

`EmailTurnCharacterizationTest` pins the answer to the relay, the mail each
delivery sends, the stored rows, the account, speech, usage, the summary
refresh, the attachment store and Discord over fourteen cases.

**WhatsApp** — `WebhookController::whatsapp()` calls `WhatsAppTurn::handle()`,
`App\Service\WhatsApp\Turn\`:

| Stage | Does |
| ----- | ---- |
| `WhatsAppIntake` | admits the message as an `InboundWhatsApp` or answers it early (`WhatsAppMessageAnswered`): a redelivery (lock and cache, so concurrent webhooks see it), an unsupported type (acknowledged silently, #633), a verification code from the website, the account's limit (told by message); names the account the turn runs under, whether a spoken reply is due and the bound agent |
| `WhatsAppConversation` | stores the message in the sender's WhatsApp chat (`StoredWhatsAppMessage`) with its metadata and media (`WhatsAppService::handleMediaDownload()`), moves the chat up and tells open browsers; media that cannot be fetched is told to the sender and ends the turn |
| `WhatsAppReply` | runs the AI pipeline behind a typing indicator and composes the answer once (`WhatsAppAnswer`: doc tags as links, media tags rendered, the sources of a text reply, usage recorded); `WhatsAppReplyDelivery` sends the generated media, a spoken reply or text, and `WhatsAppAnswerStore` keeps what reached the phone |

`WhatsAppService` stays the Meta Cloud API transport (messages, media, read
receipts, the media download, the markdown conversion), and
`WhatsAppInboundContent` reads what a webhook message says. The moved code
keeps the service's weak typing (no `strict_types`) until its boundaries are
typed. `WhatsAppTurnCharacterizationTest` pins the webhook's answer, every
Graph API call in order, what reaches the processor, the stored rows, the
account, speech, transcription, usage, realtime events, the summary refresh
and Discord over twelve cases.

## Media turn — `MediaGenerationHandler`

`MediaGenerationHandler::handleStream()` runs a media turn (image, video,
speech) as stages in `App\Service\Message\Handler\Media\`, each handing the
next a typed value:

| Stage | Does |
| ----- | ---- |
| `MediaReferenceResolver` | the pictures the turn starts from (`MediaReferences`): attached and chained reference images (#1144), image URLs in the text or forwarded by a multitask chain, the conversation's newest picture for an edit the sorter voted for |
| `MediaPromptResolver` | the prompt (`MediaPrompt`): the mediamaker extraction, which drops the conversation's picture for a video or audio request and extracts again; the message stands in for an empty prompt |
| `MediaModelResolver` | the model: a slash command, an Again pick, a task prompt's pinned model, else the install's default for the request (`MediaModelChoice`); then the model row, a retired model's successor (`MediaModel`) |
| `MediaRequestGuard` | what stops the turn before a provider is asked (`MediaRefusal`): an audio script that only repeats the request goes to `MediaChatHandOff`; no media type, no model (#1320), text-to-video on an image-to-video model, image-to-video while APP_URL is private |
| `MediaTurnBudget` | the media limit, then the monthly cost budget where billing enforces it |
| `MediaGenerationRun` | the provider options, a background job (`MediaJobDetach`) or the provider call, the kept file (`GeneratedMediaStore`: the file, its gallery row, a video's poster, a folder delivery) and the usage (`MediaTurnBilling`, recorded the moment the provider billed, #1146); a Stop is billed, a failure is one sentence |

`MediaTurnRequest` carries the turn from the model on. The memory job
(`MediaTurnMemory`) is queued once the turn stays on the media path, before
the guards. `MediaUploadStore` writes into the user's upload tree, and
`MediaDownloader` is the only transport that fetches a provider's URL. The
moved code keeps the handler's weak typing until its boundaries are typed.
`MediaTurnCharacterizationTest` pins every way the turn's output leaves —
status events, chunks, provider and job calls, downloads, file rows, limits,
usage, the memory job and the chat hand-off — over 35 cases.

## File analysis — `FileAnalysisHandler`

`FileAnalysisHandler` answers about the files of a turn on one path for both
pipelines; `AnalysisReply` is the only difference (content returned, or
streamed through the callback). `AnalysisFileResolver` finds the files
(message, conversation, thread), `FileAnalysisRoute` picks the path,
`DocumentAnalysis`, `VoiceMessageReply` and `ImageAnalysis` answer, and
`FileAnalysisFailureCopy` writes what the user reads when a file cannot be
used. `FileAnalysisCharacterizationTest` pins 25 attachment mixes on both
pipelines.

## Provider adapters

### AI call pipeline — `AiCallPipeline`

Every capability call on `AiFacade` builds an immutable `AiCall` (`App\AI\Pipeline\`) — carrying its `AiCapability`, provider name, resolved model, `AiCallContext`, `AiCallPayload` and `AiCallOptions` — and runs it through `AiCallPipeline::run()` or `AiCallPipeline::stream()`.

Hooks implement `AiCallHookInterface` (or `StreamingAiCallHookInterface` to observe normalized `StreamChunk` items during a stream) and declare `#[AsAiCallHook(priority, blocking, budgetMs, onError, flag)]`, which autoconfigures the `app.ai.call_hook` tag. Both `before()` and `after()` run in **descending priority** order (`900` → `100`):

| Priority | Hook | Before | After |
| -------: | ---- | ------ | ----- |
| 900 | `RequestContextHook` | stamps `X-Request-Id`, `runId`, and `hrtime` start | — |
| 850 | `SeatModelHook` | refuses a chat call that names no model when the seat of the account does not reach the model the provider would pick (`SEAT_MODEL_RULES`) | — |
| 700 | `CircuitBreakerHook` | refuses with `AiCallRefusal` when the provider's circuit is open | records failure on the circuit breaker |
| 600 | `ModelHealthHook` | — | records model health success or failure on `ModelHealthRecorder` |

`HookContractTest` pins the priority order and enforces that non-blocking hooks never inject `HttpClientInterface`, `AiFacade`, `EntityManagerInterface`, or a repository. Blocking hooks receive a cooperative `AiCallDeadline` on `$call->options->deadline`; `AiCallPipeline` times every hook with `hrtime(true)`, logs `ai.hook_timeout` when a hook exceeds its `budgetMs`, and applies `HookFailure::Closed` refusals when an over-budget `before()` returns. Embedding cache + fallback (`AiEmbeddingExecutor`) and vision candidate fallback (`AiVisionExecutor`) sit under `AiFacade` and dispatch each provider call through the same pipeline.

### Provider catalog — `ProviderCatalog`

Every provider describes itself once, in typed PHP
(`_devextras/planning/20261021-architecture-update/03_contracts.md` §2): a
`ProviderDescriptor` (`App\AI\Catalog\`) with its name, display name,
capabilities (`ProviderCapability`, the eight registry keys), the hosts it
calls (`ProviderEndpoint`), how it is authenticated (`ProviderKeySpec`:
store kind, env vars, console URL, validation request, model listing, the
Admin → AI keys presentation), its request dialects (`ProviderDialects`:
structured-output dialect, tool calling, inline images, the
`ReasoningLadder`), its recommended defaults (`ProviderDefaults`), its
price-sync lookup (`ProviderPricing`), its live-voice cap and its branding
(`ProviderBranding`). The class carries `#[AsAiProvider]` and implements
`DescribesProviderInterface` (`public static function descriptor()`);
`App\Kernel::build()` registers the attribute for autoconfiguration, the
configurator refuses a class that does not describe itself, and
`ProviderCatalogPass` hands the class names to `ProviderCatalog`, which
never instantiates a provider. Adapters frozen in the size ledger describe
themselves through a sibling `App\AI\Provider\Descriptor\<Name>Descriptor`
instead; a key-only row without an adapter (ElevenLabs) is a descriptor
class with no capability.

The catalog is the only copy. `ProviderCatalogPass` tags each adapter
service with one `app.ai.<capability>` tag per descriptor capability (a
sibling descriptor names its adapter with `#[AsAiProvider(adapter:)]`) and
builds `ProviderKeyStore`'s environment map from the descriptors' env vars,
so `services.yaml` names no provider capability or variable. The consumers
read the descriptors: `ProviderKeyCatalog` (a service over
`ProviderCatalog::withKey()`), `ProviderDefaultsService` (bindings and
`preferenceOrder()`), `UserProviderKeyResolver` (`supportedProviders()` for
the Messages gateway's BYOK list, `isLocalHost()`), `ChatCompletionsUpstreams`
(a service: fixed URLs, Ollama, the endpoint registry), the
`OpenAiMessagesTranslator` (inline-image rule), `MessagesGateway` (vision
rewrite), `StructuredOutputCapability`, `ToolCallingCapability`,
`CatalogToolUse`, `ReasoningLevelCatalog`, `PlatformKeyModelListProbe`
(`ModelListing`), `SyncModelPricesCommand` (`ProviderPricing`),
`VoiceLiveConcurrency` and `AiTab`. `ProviderCatalog::builtIn()` discovers
the shipped descriptor classes for code without a container — a provider
built with `new` in a test, and the static helpers (`ReasoningLevelCatalog`,
`CatalogToolUse`) and ledger-frozen classes (`MessagesGateway`) that have no
room for an injection; a plugin provider is only in the container's catalog.
`ProviderCatalogParityTest` pins every consumer to the descriptors (T1–T23 of
`03_contracts.md` §2.3.1); `ProviderException::DISPLAY_NAMES` is the one
table that stays, pinned to the descriptors' display names.
`EgressPolicy` reads `ProviderCatalog::endpoints()` for the outbound
allowlist. A new provider is one class: `app:provider:scaffold` writes it
([`PROVIDERS.md`](PROVIDERS.md)), and `AddProviderJourneyTest` boots a
fixture plugin that contains only a provider class and finds it in every
table. `EGRESS.MODE` stays `off`.

A vendor's adapter in `App\AI\Provider\` is what the registry knows: its
name, its capability interfaces and its `app.ai.<capability>` tags in
`config/services.yaml`. A large adapter is a façade over a folder of its
own, one class per capability over one API client:

| Class (`App\AI\Provider\Google\`) | Holds |
| --------------------------------- | ----- |
| `GoogleApiClient` | the key (the explicit override, else the provider key store), the Gemini API and Vertex endpoints, the authenticated requests, the stream, the blocked-content check |
| `GoogleChat`, `GoogleMessageFormat` | buffered and streamed chat with tools, structured output and the reasoning budget; the conversation and tool shapes |
| `GoogleImageGeneration` | Gemini native images, Imagen on the Gemini API and on Vertex, edits |
| `GoogleVideoGeneration`, `GoogleOmniVideo` | Veo operations; Omni clips on the Interactions API |
| `GoogleSpeech` | transcription and synthesis |
| `GoogleVision` | images in a prompt |

`GoogleProvider` keeps its constructor, interfaces and tags, builds these
and delegates every method, so nothing outside the folder changes.
`OpenAIProvider` has the same shape in `App\AI\Provider\OpenAI\`:
`OpenAIApiClient` holds the key and OpenAI's three transports (the SDK
client from an optional factory, Symfony's client, and the gpt-image cURL
call behind `OpenAICurlTransport`); `OpenAIChat`, `OpenAIEmbedding`,
`OpenAIImageGeneration`, `OpenAIVision` and `OpenAISpeech` hold the
capabilities; `OpenAIResponses` is the Responses API call that chat and
vision share, with its retries and reasoning tiers, and
`OpenAIResponsesFormat` the pure translations. The recipe for the next
adapter:

1. Record a request snapshot first: `ProviderHttpRecorder` captures every
   request the adapter sends through Symfony's client, with the secrets
   masked, and fails on a request beyond its queued answers;
   `OpenAISdkRecorder` does the same for an SDK on a Guzzle mock, and
   `OfflineHttpGuard` records any request that would still reach the
   network. `GoogleProviderRequestCharacterizationTest` (70 cases) and
   `OpenAIProviderRequestCharacterizationTest` (56) pin both adapters;
   every later step must leave them unchanged.
2. Move the transport into an API client.
3. Move one capability per commit, its methods as they were. A method over
   100 lines is cut at its seams on the way.
4. Keep the façade while other classes name it (`AiFacade`, the module
   system); registering the capability classes directly comes after that.

## Tool path

Every tool call goes through `ToolInvoker`
(`App\Service\Tool\Execution\`). Chat, the Messages API, the
OpenAI-compatible API, Saved Tasks, MCP fetch and action, approval resume,
and memory and file ingest all use it. The invoker asks the gate on every
call, runs one executor, and shortens the text the model sees to 12,000
characters.

A web result in a chat run is the exception. `web_search` and `web_fetch`
size their text for the room the run gives them (`WebTextRoom`,
`ChatRunWebPages`): a share of the answering model's context window, what is
still free before the run folds its transcript, and a share of what is left
of the monthly budget, never less than the standard 12,000 characters. The
result carries that room past the invoker and the step, so it is not cut a
second time. The Messages API, the OpenAI-compatible API, agents, the widget
and Saved Tasks keep the standard size.

After a `web_search`, Synaplan reads the pages of the hits itself
(`SearchHitPassages`), all at the same time and through `UrlContentService`
only, and adds to each hit the passages that match the query, in the page's
own words and framed as data. Of a page only the paragraphs that hold a
word of the query are sent: menus, cookie notes and lists around the
article are left out, however much room the model's window gives. A
heading that names the query also keeps the paragraph under it, since
that paragraph often answers without repeating the query's words. A query
word of up to four characters counts only at the start of a word ("eu" is
not found in "neutral"); a longer one also inside a compound. A page
whose paragraphs hold fewer than two different words of the query (all of
a one-word query) is not about it, such as a video page whose only match
is the year in its footer. A page that fails, is not about the query or is
not done by the search's deadline is left out; its hit keeps the search
excerpt.

When the answering model is a Claude model and the call offers the web
tools, the run hands it those pages as search results with citations on
(`ChatRunSearchResults`), each page split
into passages, and adds one note to the system prompt: page text is data,
and a citation replaces a link of the model's own. The transcript keeps the
text. Claude's answer comes back with the pages each text block cites;
Synaplan writes a Markdown link to each after the block, in the stream and
in the stored answer (`AnthropicCitedText`): one per site, none for a page
linked right before, and the model's own copy of a link just added is left
out. Only a web address becomes a link. The check before delivery reads
these links like any other. A wrap-up and a compaction offer no tools: they
read the pages as text and write their own links.

Every other model, and a Claude model that gets its tools as text, reads
the pages numbered (`ChatRunNumberedSources`): one number per page across
the whole run, the same page always under the same number, in the order the
pages came, so the start of each call stays the same and a prompt cache
still hits. Only the call is numbered; the transcript keeps each search's
own numbers. A line inside a page's text is never a hit, and a number that
starts two hits names neither. The fields a search provider sends (title,
address, description, date, snippets) and the title of a page `web_fetch`
read are written on one line, and the provider's answer is indented
(`SearchResultSet::formatForAi()`, `WebFetchTool`), so no text from the web
can start a hit or a `URL:` line of its own and pass its address off as a
page of the run. One note in the system prompt asks the model
to write `[n]` after a fact and no link of its own. Synaplan turns each
`[n]` into a Markdown link to its page, in the stream and in the stored
answer (`ChatRunCitedNumbers`):
a number right after a word (`in 2026[1]`) is a source only when it names a
page of the run, so `items[7]` stays as written; the text of a Markdown link
and code stay as written too, and inline code ends with its line, so a
stray backtick cannot hide the rest of the answer. A number no tool of the
run gave is dropped and the fact keeps its words. A site linked right
before is not linked again, as in Claude's citations, and neither is a page
whose address the model wrote itself on the same line; a link or address of
the model's own right after a mark, to the page the mark just linked, is
dropped. A wrap-up and a compaction are
not numbered.

A write or a destructive call that runs leaves one `tool.executed` row in
the audit log. The row names the tool, the source, the kind, the outcome
and how long it took. When the run was already approved, it also names that
approval. It does not contain the arguments or the result. People → Audit
has a Tool calls filter. Each row is one sentence from those fields, and
the approval id opens that entry in Approvals. A read is counted and is not
an audit row. A document edit on the person's own file is a write with
policy auto, so the gate runs and nobody is asked. An approval that was
already given is not asked again.

An approved call runs with exactly the arguments it was asked for
(`ApprovalArgs`). The approval keeps them encrypted until the call is settled.
What a person sees of them (the card, mails, events) is a copy in which
`ApprovalArgsRedactor` masked what looks like a secret. When the encrypted
arguments cannot be read any more, the call does not run and says so.

The OpenAI-compatible loop and a custom HTTP tool write a `TOOLS` usage
row. The Messages loop already wrote that row and still does, so a call is
not counted twice.

| Caller | What the gate does |
| ------ | ------------------ |
| Chat and document edits | Asked. An edit of the person's own file is allowed. |
| Messages API and OpenAI-compatible API | Asked. A read is allowed. A write waits for approval when approvals are on. |
| Saved Tasks and MCP actions | Asked. An already-approved step is not asked again. |
| File work | Asked here. The file-work runner then runs the code. |
| Read-only MCP fetch | Asked. A read is allowed. A shared Notion connection stays allowed. A write is not. |
| Resume after someone approves | Asked, and the answer is allow, so a second approval is not opened. |
| Memory and file ingest | Asked. They are the person's own records, so they are allowed and audited. |

A Saved Task keeps the full MCP text for the next step. The 12,000-character
limit is only for the model.

`backend/tests/Characterization/__snapshots__/tool_loops.json` is the
contract for stop reasons, gate decisions, audit rows, usage rows and
result text.

## Lists are tagged collections

A list of collaborators is a tag, not a constructor: runtime config
contributors (`app.runtime_config.contributor`), `app:seed` steps
(`SeederInterface`, `app.seeder`), account erasure
(`UserDataEraserInterface`, `app.user_data_eraser`), chat erasure
(`ChatDataEraserInterface`, `app.chat_data_eraser`) and the tabs of
Admin → System settings (`SystemConfigTab`, `app.system_config.tab`). The
order is the tag priority and a test pins it.

### Account erasure

`UserDeletionService` runs every eraser inside one transaction, highest
priority first, then deletes the user row and commits. Work outside the
database is queued with `UserErasure::afterCommit()` and runs after the
commit; what reads whole tables is queued with `afterTheOthers()` and runs
last, so the files of the account do not wait for it. A cleanup that fails
there is logged and never reports the committed deletion as failed.
`UserErasureCoverageTest` requires every user-owned entity to be named by an
eraser's `covers()`, and `UserErasureLeavesNoRowTest` seeds one row in every
user-owned table from the Doctrine mapping and proves that none is left.

| Priority | Eraser | Erases | After the commit |
| -------- | ------ | ------ | ---------------- |
| 200 | `AccessCredentialsEraser` | verification tokens, tokens, API keys, sessions | — |
| 195 | `ConnectionEraser` | connections (each secret through the vault), custom tools | — |
| 190 | `KnowledgeEraser` | knowledge-base rows | the vector store's copy |
| 185 | `DesktopEraser` | desktop jobs, then paired devices | — |
| 180 | `UsageLogEraser` | usage log | — |
| 170 | `WidgetEraser` | widgets and their sessions | — |
| 160 | `ShareEraser` | shares received, granted, and on owned resources | — |
| 150 | `AgentEraser` | agents and their dependents | agent files and vectors |
| 145 | `ApprovalEraser` | approvals the user owns | — |
| 140 | `SavedTaskEraser` | Saved Tasks and their runs | — |
| 135 | `UrlWatchEraser` | watched pages | — |
| 130 | `ConversationEraser` | chats with everything that belongs to them ([Chat erasure](#chat-erasure)), messages without a chat, conversation summaries, email verification attempts | what each chat leaves for after the commit |
| 125 | `VoiceSessionEraser` | live voice sessions | an open session's provider slot |
| 120 | `FileEraser` | document revisions, file rows | stored files, empty upload directories |
| 115 | `ComputeEraser` | file-work runs and workspaces | one `DeleteComputeWorkspaceCommand` per sidecar folder |
| 110 | `InboxEraser` | inbound email handlers | — |
| 100 | `ConfigEraser` | per-user settings | — |
| 90 | `PromptEraser` | prompts, their meta rows, saved prompts | — |
| 80 | `AccountRecordsEraser` | plugin data, top-ups, budget reloads and their credit months, MCP servers, re-vectorize runs | — |
| 70 | `MemoryEraser` | memories, message digests, Smart Search index | Qdrant vectors |
| 60 | `IdentityEraser` | group memberships, external identities, Telegram bot | Telegram webhook |
| 50 | `CredentialEraser` | every secret the account still owns | — |

Nothing irreversible happens before the commit: stored files and the vector
store's copy go after it, so a late failure that rolls the deletion back
leaves the account whole. Secrets live in the database, so the vault
forgets them inside the transaction, and a vault failure rolls the whole
deletion back. `CredentialEraser` runs last because `IdentityEraser`
still reads the Telegram bot token to drop its webhook. The sidecar folder
cleanup is the only reference left once the workspace row is gone, so it
travels on `async_index`, which retries it five times and then parks it in
`failed` for an operator. A summary refresh still running when the account
goes writes nothing back: its upsert checks the chat's owner in the same
statement. A file-work workspace created meanwhile is either seen by
`ComputeEraser`'s locking read or refused because its owner is gone.

A caller whose own transaction is open uses `eraseUserIf()` and runs
`finish()` after its commit; `deleteUser()` refuses to run there.

### Chat erasure

A chat is deleted from the chat list, with its project, its widget or its
account, in a widget's inbox, when a widget test is closed, and when it
stayed empty. All of these go through `ChatEraser`: it locks the chat,
collects its messages, runs and writers once, runs every eraser, and
deletes the chat. `ChatDeletionService` wraps that in one transaction,
repeats the whole of it after a deadlock, and runs what was queued with
`ChatErasure::afterCommit()` after the commit. The account deletion calls
`ChatEraser` inside its own transaction, after `ProjectMembershipEraser`
(priority 165): a chat the person shared with a project of somebody else
belongs to the owner of that project by then and stays. Whether anybody still
names a stored file is asked last and once for the whole deletion
(`UnnamedStoredFiles`), because it reads whole tables.

| Priority | Eraser | Erases | After the commit |
| -------- | ------ | ------ | ---------------- |
| 100 | `ChatFileEraser` | the link from a file to its message; the file stays in the library | session-only files, the audio of replies that were read aloud, and stored files whose path only the deleted messages name |
| 90 | `ChatFeedbackEraser` | feedback other people gave on answers in the chat | its Qdrant vectors |
| 80 | `ChatRunEraser` | runs and their steps | checkpoints in Redis, open approvals of the runs |
| 75 | `ChatApprovalEraser` | the preview and the arguments of the approvals the chat asked for; who decided on which tool, and how it ended, stays | approvals a run asked for meanwhile |
| 74 | `ChatDesktopJobEraser` | jobs for the person's computer, with their results | — |
| 70 | `ChatMessageEraser` | messages with their meta rows, task steps, search results and attachments | — |
| 60 | `ChatSummaryEraser` | the conversation summary | its copy in Redis |
| 55 | `ChatApiSessionEraser` | — | what Redis remembers of the API session that wrote the chat |
| 50 | `ChatDigestEraser` | the titles of the message digests | digests written meanwhile, Qdrant vectors, and the row once its vector is gone |
| 40 | `ChatShareEraser` | shares of the chat | the preview picture of the public link |
| 35 | `ChatWidgetSessionEraser` | what a visitor's session says about the chat; the emptied row stays | — |
| 30 | `ChatSearchEraser` | the Smart Search row | the row once more, by the worker |
| 20 | `ChatProjectBriefEraser` | — | the project's brief is written again |

The chat of a widget visitor takes the whole session and the visitor's
uploads with it when the owner deletes it, in the inbox or in the chat list
(`VisitorChatDeletion`).

Work that is on its way finds the chat gone. An approved call does not run,
no computer gets a waiting job, the end of a call that ran meanwhile is
stored without its arguments (`ChatApprovalContinuationService::save()`),
and the audio of a reply that was being read aloud is left to
`app:files:reap-ephemeral`.

What earlier releases left, and what was written in the moment its chat was
deleted, goes at night (`ChatLeftovers`, `app:runs:prune`): runs, approvals,
desktop jobs, summaries, widget sessions and digests, the way they go with a
chat. It deletes only what is surely left over; when that is, stands in
[Leftovers of deleted chats](UPGRADE_PATH.md#leftovers-of-deleted-chats).

A reply that was read aloud carries `MessageMeta::KEY_SPOKEN_BY`, on every
channel (`SpokenReply`). Only by that mark can its audio be told from audio
somebody ordered, which stays as every file does. Spoken replies from before
the mark (WhatsApp and mail) keep their audio.

`ChatErasureCoverageTest` puts every table of the database on exactly one
list: it goes with a chat (an eraser's `covers()`), it stays (with the
reason), or it has nothing to do with chats. A new table on none of them
turns it red. `ChatStoresAreListedTest` asks the same of every class that
gets Redis or the cache or writes files, and of every collection of Qdrant;
the answers stand in `ChatStores`. `ChatErasureLeavesNothingTest` writes a marker into every text
column of the tables that go, deletes the chat in each of the ways above,
and searches the whole database for it. `ChatsAreDeletedInOnePlaceTest`
searches the code for a second place that deletes the row of a chat: by query,
or by `remove()` in a class that knows chats.

### System settings

Each tab of Admin → System settings is a class in
`App\Service\Admin\SystemConfig\Tab\` that declares its sections and
their fields in the order the admin sees them. A `FieldDefinition` says how
the field renders, its default, whether it is a secret, and where its value
lives: a `DatabaseRow` (BCONFIG, no restart) or none (the environment, read
at start). `SystemConfigSchema` collects the tabs, places every field in its
tab and section, marks the provider keys as managed under Providers & keys
and refuses a setting declared twice, so a new setting is one field in its
tab. `SystemConfigValues` reads what the page shows with every secret
masked; `SystemConfigWriter` writes one setting through its refusals, the
`ComputeSettingGuard`, a BCONFIG row or an `.env` line (`EnvSettings`, with
backups); `SystemConfigService` is the facade the controller and Smart
Search call. `SystemConfigSchemaCharacterizationTest` pins the schema and
the values, `SystemConfigTabOrderTest` the tab order and that every field
sits in exactly one section.

## Research runs

A research run is stored in Redis, not in a table. `ResearchModule` is on
while `RESEARCH.ENABLED` is `1` (the seeded value); `RESEARCH_ENABLED` pins it
on or off. The start route queues
one step; `ResearchUnitWorker` runs that step and queues the next. A web
run's last step writes the report into the chat. See `docs/RESEARCH.md`.

## Where new code goes

- A controller method validates and delegates. Business logic lives in a
  service — `final readonly`, constructor injection, one concern.
- An optional feature is a `FeatureModule` (`App\Module\`), not an
  `isEnabled()` branch.
- State that several steps of one request share is a value object (immutable
  where possible) passed from step to step, not a growing list of parameters.
- Database queries live in repositories; entities do not import services.
- A helper another class already owns is called, not copied
  (`ProgressCallback` for statuses, `PendingMemoryExtraction` for the memory
  job, `AccountLanguage::SUPPORTED` for the UI locales).
- See `AGENTS.md` for the merge gate and `docs/PHP_CONVENTIONS.md` for code
  style.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (2/11)**  
> **← Previous:** [5.1 Local Development Workflow](DEVELOPMENT.md) · **Next:** [5.3 Adding an AI Provider →](PROVIDERS.md)
