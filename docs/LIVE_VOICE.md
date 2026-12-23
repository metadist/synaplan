> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (9/11)**  
> **← Previous:** [4.8 Email Channel & Smart Addressing](EMAIL.md) · **Next:** [4.10 Self-Hosted Live Voice Endpoints →](LIVE_VOICE_SELF_HOSTED.md)

# Live Voice (Full-Duplex Speech)

> **In this guide:** How Synaplan's full-duplex speech-to-speech layer works across Web, iOS, Android, and CarPlay—covering the `voice` sidecar (`LIVE_VOICE_GATEWAY_URL`), WebSocket PCM16 relay vs. OpenAI WebRTC transport, factual question delegation back into Synaplan's chat/media/document pipeline, HMAC gateway callbacks, and concurrency limits.

```
Relay mode (default — OpenAI, Gemini, xAI, CarPlay, Compatible WS):
  Browser / Mobile / CarPlay ◄──WebSocket (PCM16 audio + control)──► Voice Sidecar (voice:8096) ◄──Provider WS──► Provider

Direct WebRTC mode (opt-in LIVE_VOICE.WEBRTC_OPENAI=1, OpenAI only):
  Browser / Mobile ◄───────────WebRTC peer connection (Opus audio)──────────────────────────────────────────────► OpenAI
  Browser / Mobile ◄──WebSocket (SDP signaling + captions/control)──► Voice Sidecar (voice:8096) ◄──Sideband WS──► OpenAI

Delegation (both modes):
  Voice Sidecar ──POST /internal/voice/sessions/{id}/delegate──► Synaplan PHP Backend (Sorter, RAG, Media, Docs)
```

Full-duplex speech. The browser, the app, or CarPlay opens one WebSocket to Synaplan. A sidecar holds the provider socket. Synaplan's own chat model answers factual questions. The voice model only speaks that answer.

The feature stays off until both `LIVE_VOICE_GATEWAY_URL` and `LIVE_VOICE_GATEWAY_SECRET` are set and at least one active `voice2voice` model has a provider key. The secret is at least 32 characters. Runtime config then reports `voiceLive.enabled: true`.

## Start

`POST /api/v1/voice/live/sessions` with a signed-in cookie or bearer token.

The body may include `modelId`, `chatId`, `client` (`web`, `ios`, `android`, `carplay`) and `incognito`. Consent must already be stored with `PUT /api/v1/voice/live/consent` and `{ "given": true }`.

The response carries `ticket`, `wsUrl`, `transport` (`relay` or `webrtc`), `audio` (`format`, `inRate`, `outRate`), `allowedSeconds` and `warnAtSeconds`. The ticket is a 30-second single-use JWT. It does not contain a provider key. `transport` is `relay` unless an admin has turned on the direct OpenAI connection and the chosen model is GPT-Live or GPT-Realtime. Google and xAI stay on `relay`. `client: carplay` is always `relay`: the car has no WebRTC stack.

`wsUrl` is `wss://` when the request is secure, or when `APP_URL` is HTTPS on the host the request came in on. The second rule covers a TLS-terminating proxy (Cloudflare, a load balancer) that hands the request on as plain HTTP. A native client such as CarPlay opens `wsUrl` as given and refuses `ws://` on a public host.

A second open conversation for the same user is `409` with `code: VOICE_BUSY`. A used-up monthly budget is `429` with `code: COST_BUDGET_EXCEEDED`, the same payload as a typed message. Provider capacity is `503` with `code: VOICE_CAPACITY`. The live service being down is `503` with `code: VOICE_UNAVAILABLE`. Missing consent is `403` with `code: VOICE_CONSENT_REQUIRED`.

`POST /api/v1/voice/live/sessions/{id}/ticket` mints a fresh ticket for a CarPlay session that is still open. It does not open a second session. CarPlay uses it after a short network drop. The socket URL carries the new ticket. Any other client gets `404`, and it counts against the same start rate as a new conversation.

The sidecar holds one provider socket per session. A second socket for a session that is still connected closes with `4409`; only a parked CarPlay session is taken over by the reconnect.

## Socket

Connect to `wsUrl`. Send PCM16 mono as binary frames at `audio.inRate`. Send text frames for control:

| Client | Meaning |
| --- | --- |
| `{ "type": "mute" }` | Stop listening. What was said before it is still answered: the provider gets two seconds of silence first, so the open turn closes |
| `{ "type": "unmute" }` | Send audio again |
| `{ "type": "interrupt" }` | Barge in. GPT-Realtime cancels its response. GPT-Live has no such command and ignores the frame: it is full duplex and yields by itself when the caller talks over it |
| `{ "type": "artifact_shown", "messageId" }` | The result of a render is on the screen; the voice may say it is ready |
| `{ "type": "text", "id", "text", "fileIds", "quote", "folder" }` | A message the person typed into the call, with the ids of files they uploaded first. `quote` (`text`, `messageId`) and `folder` are optional. See "Typing in a call" |
| `{ "type": "end" }` | The person hung up |
| `{ "type": "ping" }` | Asks whether the sidecar is still there. Sent only after `ready` carried `heartbeat: true` |

The server sends:

| Server | Meaning |
| --- | --- |
| `{ "type": "ready", "audio", "allowedSeconds", "heartbeat" }` | The provider session is up. `heartbeat: true` means the sidecar answers `ping` |
| `{ "type": "pong" }` | The answer to `ping`, at most one per 500 ms |
| `{ "type": "transcript", "role", "text", "final" }` | What was said. It becomes the chat messages; the call screen shows no caption line. Everything the caller says is one message until the assistant answers: pauses do not split it, and `final` comes when the reply starts, ends, or Synaplan is asked. An assistant frame with an empty `text` and `final: true` takes back the assistant's open message. An assistant frame with `answer: true` holds what Synaplan answered; a reply the voice gave on its own carries no such field |
| binary | PCM16 from the provider at `audio.outRate` |
| `{ "type": "interrupted" }` | The caller talked over a reply that was still being played. The page empties its player. GPT-Realtime, Grok and compatible endpoints send a reply many times faster than it is spoken, so the sidecar keeps a playback clock, sends this frame when the caller speaks before the audio was heard to the end, drops what the provider still sends of that reply, and truncates the item to what was heard (`conversation.item.truncate`). Gemini reports the interruption itself. GPT-Live never sends it |
| `{ "type": "usage", "seconds", "secondsLeft" }` | Cumulative time |
| `{ "type": "warn", "secondsLeft" }` | About a minute of budget left |
| `{ "type": "wrap_up" }` | One goodbye sentence, then the socket closes |
| `{ "type": "artifact", "artifact": { "type", "state", "messageId" } }` | Synaplan made a picture, video, audio or document. `messageId` is the chat row to show; an incognito call sends `row` instead |
| `{ "type": "text_result", "id", "accepted", "reason" }` | Whether the sidecar took a typed message. `reason` is `invalid`, `too_long` or `busy` |
| `{ "type": "text_stored", "id", "messageId" }` | The chat row a typed message became. Not sent in an incognito call |
| `{ "type": "text_done", "id" }` | The answer to that typed message is on its way; the next one can be sent |
| `{ "type": "ended", "reason" }`                                        | The conversation is over. A dropped tab may close before this frame arrives                                                   |

Closing the socket without `end` is a dropped tab. The sidecar closes the provider and posts `network_lost`. A CarPlay client is the exception: the sidecar keeps the provider session for 20 seconds and the app reconnects with a fresh ticket for the same session. After 20 seconds it posts `network_lost`. A web or phone tab still ends immediately. Reasons are `user_end`, `idle`, `max_duration`, `limit_budget`, `provider_error`, `network_lost`, `capacity`, `admin_disabled`.

A socket can stay open on both ends after the network under it is gone, for example after a switch from Wi-Fi to mobile data. Three checks end such a call instead of leaving it listening to nobody. The browser sends `ping` every 5 seconds and treats three unanswered pings in a row as a dropped connection (`network_lost`); any frame from the sidecar counts as an answer. The sidecar sends a protocol ping to the browser and to the provider every 15 seconds. A peer that answered once and then misses a whole interval is closed: the browser side ends as `network_lost`, the provider side as `provider_error`. A peer that never answers a protocol ping is left alone.

The page also watches its own microphone. A phone call, Siri, a headset that disconnects or a trip to another app can stop the audio context or the microphone track while the socket stays up. The page then shows "Microphone interrupted" and recovers without a click: it resumes the context when the page is visible again and takes the microphone again when its track has ended or stays silent. A failed attempt is repeated with a pause that doubles up to 30 seconds, and only while the page is visible. Every stream the page took is stopped when the call ends. It holds a screen wake lock for the length of the call where the browser offers one.

A call that was up and then loses its socket is dialed again by the page, also without a click. The page shows "Reconnecting…", ends the old session, and starts a new one in the same chat after 0.5, 2 and 5 seconds. Three attempts in a row without a turn in between end the call as `network_lost`. A call that never reached `ready` is not dialed again. A call the sidecar ends as `provider_error` after it was up is dialed again the same way, at most three times per conversation; turns in between do not refill that count. Every other end reason stays final.

No provider says when the voice has finished a sentence, and GPT-Live keeps sending zeroed audio between its turns. The page therefore decides "Speaking…" from sound, not from arriving frames: the line shows it while audible audio plays and returns to "Listening…" after 0.8 seconds of silence, or 0.3 seconds after the audio stops arriving. A pause inside a sentence is shorter and keeps the line. On the relay the playback worklet reports this (`active`, `idle`); on a direct connection the level of the remote track does.

OpenAI drops an audio append that arrives faster than real time and reports `input_audio_rate_limit_exceeded`. The sidecar logs `provider_notice` once per call and keeps the call: only that chunk is lost.

Inside the mobile app the page also tells the shell when a call runs: `window.SynaplanLiveVoice.setCallActive(true)` once the call is up and `false` when it has ended. A redial in between sends nothing. The shell uses it to keep the call alive while the app is not in front. A browser, or a shell without the hook, ignores it.

GPT-Live uses client delegation. Gemini Live uses the tool `consult_synaplan`. Both come back through `POST /internal/voice/sessions/{id}/delegate`. The answer is spoken. It is not a separate `MESSAGES` usage row. Its cost is added to the one `VOICE_LIVE` row. It is computed from the token counts the provider reports, at the price the typed chat pays for them, cached input at the cached price included. A document, a file analysis or a planned step already has its own usage row, so it is not added to the `VOICE_LIVE` row again.

The delegated question takes the same routes as a typed one, so "draw a fox" reaches the media generator and "write a report" reaches the document writer. The caller waits in silence, so a voice turn skips the separate sorting call where it can: the answering model gets the hand-off tools of native tool routing and either answers at once or hands the turn to the media or document handler. This needs a chat model whose provider hands its tool calls back (Anthropic, Groq, OpenAI, Google); any other model, a question that may need the web (a year, "today", "weather", "price") and a request to make something (it names a picture, a video, audio or a file type, or asks to write a document) keep the sorter, so making something never depends on the answering model choosing to hand off.

Two things keep the wait short, because every second of it is silence on the phone:

- "Can you …" opens most spoken questions. In typed chat those words send the turn to the sorter, which decides whether the person asks about Synaplan itself. A voice turn is not sent there for those words.
- When the sorter did run and the planner returns a single `rag_query` step, the chat turn answers it. That turn already searches the person's own knowledge on every voice question, and it carries the spoken-reply rule; the graph step does not and wrote a long markdown answer in 30–40 s.

What remains is the answering model's own time to the first word. The reasoning level stays the one the person set for their chat model; a faster model or a lower level there shortens every voice answer.

No sorter means nobody picks the document route, so a voice turn searches the user's own library on every real question (not on a greeting), the way an assistant with knowledge does. Source markers such as `[1]` are part of the written answer and are not spoken. A call that skips saved context searches nothing.

A plain answer is spoken while it is written. The sidecar posts `stream: true` for a provider that takes a reply in parts (GPT-Live). The response is then `application/x-ndjson`: one `{"type":"say","text":"…"}` line per finished sentence, then one `{"type":"done","text":"…","facts":[],"artifact":null}` line whose `text` is only what is left to say. Without `stream` the response is the single JSON body, which is what the tool providers (GPT-Realtime, xAI, Gemini Live) get, because a tool call takes one output. Their tool description asks the model to say one short sentence before it calls Synaplan; GPT-Live gets "One moment." from the sidecar.

The voice says more than the answer: a sentence to bridge the wait ("One moment.") and, for a picture, video or document, the sentence that it is being made. Those are heard but not written into the chat. The sidecar (`spokenReply.js`) passes no assistant transcript between the moment Synaplan is asked and the moment its answer goes to the voice, cuts that part off the turn the answer continues, and passes nothing of a reply that only announces something Synaplan made, which the chat shows as its own row. A sentence the voice started just before it asked is taken back with the empty frame; a finished assistant turn waits one second for that reason before it is stored. A turn the caller has spoken after is an earlier reply and is always kept, so a wrong guess leaves a bridge sentence in the chat and never drops an answer.

The voice answers small talk on its own ("Hello, how are you?") and asks Synaplan for everything else. Both are stored in the chat. On a phone the call screen opens the chat under the circle only for what Synaplan answered: the sidecar marks those transcript frames with `answer: true`, from the moment the answer goes to the voice until the caller speaks again. A reply without the mark leaves the circle alone on the screen, and the chat that is already open keeps showing the last answer from Synaplan.

The chat title is written by the transcript callback, not while the caller waits for the answer.

GPT-Live is full duplex and is asked for listening sounds ("mm-hm") while the caller talks; every other model takes turns and is told to stay silent. The provider transcribes such a sound like any other word and does not mark it. The turn assembler (`turns.js`, `backchannels`) therefore holds back assistant text of at most two words that starts within 1.2 seconds of the caller's last word. It is dropped when the caller goes on talking, and written as a reply when the voice goes on or the caller stays quiet for 1.2 seconds. The sounds are heard and never stored.

Provider differences the adapters cover: Grok repeats the caller's finished transcript for one item with the growing sentence, so the turn ends when the reply starts; its transcription model is `grok-transcribe`. `gemini-3.8-live-extended-thinking` refuses a setup without `thinkingConfig.thinkingLevel` (sent as `LOW`, the shortest wait) and takes no `scheduling` on a tool answer. Gemini thinking tokens (`thoughtsTokenCount`) are billed as text output. A tool call Gemini cancels (`toolCallCancellation`) gets no answer.

A picture, video or document cannot be spoken. Synaplan stores it as the same reply the typed chat shows (file, background-job banner, prompt, models and cost) and returns a short English sentence instead of the storage marker, for example "I am creating the image now. It will appear in the chat in a moment." The voice model says it in the language being spoken. The delegate response carries `artifact` (`type`, `state`, `messageId`); the sidecar forwards it as the `artifact` frame and the browser inserts that row after the question. A background render is moved to that row, so its banner resolves and the jobs tray shows it. The render is billed like a typed one (`IMAGES`, `VIDEOS`, `AUDIOS`), not on the `VOICE_LIVE` row. An incognito call stores nothing and sends the row itself. While a render started in the call is still running, the sidecar asks `POST /internal/voice/sessions/{id}/artifacts/{messageId}` every three seconds (at most four renders per call, at most 15 minutes each). The answer is `running`, `completed`, `failed`, or `unknown` for a row the session did not make. The browser reports `artifact_shown` once the result is on its screen (a picture after it has loaded), and the sidecar then asks at once instead of at the next poll. On `failed` the voice says so on its own. On `completed` it says so when the browser has reported the result, or after four seconds for a client that never reports: GPT-Live gets `session.commentary.append` with `delegation_id: null`, GPT-Realtime gets a system item and `response.create` once no reply is in progress and the person is not speaking. A provider that refuses the announcement loses only that sentence, not the call. Gemini Live, xAI and compatible endpoints do not announce yet. The browser cannot trigger an announcement. With background jobs turned off, a render can outlast Gemini's 20-second tool timeout; the message still appears, only the spoken sentence may be generic.

On a phone the call screen shows what was made. A picture or a video fills the stage. Anything else — a document, an audio file, several results, or a render that failed — is the chat row under the circle, with the same buttons as in the chat: open, preview, download, play.

Playing an audio file or a video during a call closes the microphone until it stops, so the speaker does not feed the file back into the call as speech. The page sends `mute` and, when the playback ends, `unmute`; a mute the person set before, or took off while it played, stays as they left it. The sidecar still ends a call after 120 seconds without audio (`idle`), so a file longer than that ends the call while it plays.

## Typing in a call

The composer stays usable while a call runs. Its action slot holds one button: it ends the call (red, `PhoneXMarkIcon`) while the field is empty and sends once something is typed or attached. With a draft the end button moves next to the microphone as a quiet red icon, so the two never stand side by side as equal buttons. A message typed there, with or without files, is answered by Synaplan like a spoken question and the voice says the answer. The page uploads a file the usual way first and sends only its id.

The page sends `text` with a handle of its own (`id`, up to 64 letters, digits, `-` or `_`). The sidecar answers `text_result` at once. It refuses a frame it cannot use (`invalid`: no text and no file, an id that is not a positive whole number, more than 10 files), a text over 32,000 characters (`too_long`), and a second message while the first one is still being answered (`busy`). The page clears the composer and draws the person's bubble only after `accepted: true`; a refused message stays in the field and a notice says why.

An accepted message goes to `POST /internal/voice/sessions/{id}/delegate` with `typed: true` and `fileIds`. Synaplan stores it as its own `MESSAGES` row (meta `voice_typed`), never folded into a spoken turn, and attaches only files the caller owns; any other id is dropped and logged as a count. File ids are read from a typed request only. The response carries `messageId`, which the sidecar forwards as `text_stored` so the buttons under the bubble work. An incognito call stores no row and leaves a staged file staged.

The answer is handed to the voice to say: GPT-Live gets `session.commentary.append` with `delegation_id: null`, GPT-Realtime a system item and `response.create`. Grok gets a user item and `response.create`, because it ignores a system item. Gemini Live gets a `clientContent` user turn; that turn would stop a reply in progress, so it waits until the model is idle and no tool call is open. A compatible endpoint cannot be handed a sentence, so the sidecar writes the answer into the chat as an assistant transcript (`answer: true`) and the call keeps listening. A typed message does not interrupt a reply that is being spoken.

From the send until `text_done` the page shows that the message is worked on: the line under the circle reads "Working on your message…" and the circle thinks. Audio that still arrives in that time does not change the line; an interrupted microphone, a connecting call and an ending call keep their own.

Three choices of the composer travel with a typed message:

- A tool badge (web search, picture, video) is sent as the command in front of the text (`/search`, `/pic`, `/vid`), the way the chat sends it.
- A quoted passage is sent as `quote` with up to 1,000 characters and the id of the message it is from. Synaplan keeps the id only when that message is the caller's and in the chat of the call; otherwise the passage is used as text alone.
- The knowledge folder is sent as `folder` (up to 128 characters). The search stays inside the caller's own files. A chat that belongs to a project keeps the project's folder, and the choice is ignored.

The sidecar refuses a message whose quote or folder is malformed (`invalid`). A spoken question carries none of the three. The model and the reasoning level are not carried: a typed message in a call uses the person's defaults, like a spoken one, so the composer hides both choices while a call runs.

On a phone the call screen shows the typed message as soon as the sidecar took it, then together with its answer, until a newer answer replaces both.

## Direct connection

`BCONFIG` group `LIVE_VOICE`, setting `WEBRTC_OPENAI`, default `0`. An admin turns it on from the live-conversations section. The next OpenAI conversation then uses WebRTC. A conversation already running stays on the transport it started with. Turning the switch off does not move it.

The browser still opens `wsUrl`. The sidecar asks for an SDP offer (`offer_required`). The browser creates the peer connection, sends `{ "type": "offer", "sdp" }`, and applies the `{ "type": "answer", "sdp" }` frame. Audio is Opus on that peer connection. PCM is not sent on the socket. Captions, mute, interrupt, end, usage, warn, wrap-up and ended stay on the socket.

The sidecar exchanges the SDP with the provider key. GPT-Live is `POST /v1/live/sessions` with `session.client.data_channel.allowed_client_events` set to an empty list, so the browser data channel cannot change instructions, tools or context. The session is created with `wake_policy: speech` and `idle_timeout_s: 30`, so it pauses after 30 s without a transcript and wakes when the person speaks; the paused seconds are billed on top of OpenAI's active seconds at the lower standby rate. The sidecar then opens the Live attach socket (`/v1/live/sessions/{id}/attach`) for delegation, usage, standby and kill. GPT-Realtime is `POST /v1/realtime/calls`. That API has no client-event allow-list. The app does not send control events on the data channel; the sideband is `wss://api.openai.com/v1/realtime?call_id=…`. The provider key never goes to the browser.

Billing uses the same usage mapping as the relay. A stop from the budget or an admin kill closes the sideband, and the browser closes the peer connection when `ended` arrives.

## Gateway callbacks

The sidecar signs every callback. Headers are `X-Voice-Timestamp` (unix seconds) and `X-Voice-Signature` (`hex(hmac_sha256(secret, "v2\n" + timestamp + "\n" + method + "\n" + path + "\n" + rawBody))`). The path is the request path without the query string. Signing it means a callback cannot be sent again to another session's address. A timestamp older than a minute is rejected.

Synaplan still accepts the older form, `hex(hmac_sha256(secret, timestamp + "\n" + rawBody))`, from a sidecar built before the path was signed, and logs a warning each time. Rebuild the voice sidecar to clear it: a callback in the older form can still be sent to another session within that minute. The routes are:

- `POST /internal/voice/tickets/redeem`
- `POST /internal/voice/sessions/{id}/usage`
- `POST /internal/voice/sessions/{id}/delegate`
- `POST /internal/voice/sessions/{id}/artifacts/{messageId}`
- `POST /internal/voice/sessions/{id}/transcript`
- `POST /internal/voice/sessions/{id}/closed`

They are not in the public OpenAPI document. Provider keys stay in the sidecar environment (`OPENAI_API_KEY`, `GOOGLE_GEMINI_API_KEY`). The gateway log line is the session id, the provider, and the end reason. It does not include audio or transcript text.

`OPENAI_LIVE_REGION=eu` points GPT-Live at `eu.api.openai.com`. The measured EU socket returned HTTP 401, so `us` remains the default until residency is confirmed.

## Operations

Start the sidecar with the compose profile `voice` and set:

```
LIVE_VOICE_GATEWAY_URL=http://voice:8096
LIVE_VOICE_GATEWAY_SECRET=<shared secret>
```

Both values go into `backend/.env`. The voice container reads the same file, so the secret, the provider keys and `LIVE_VOICE_ALLOWED_ORIGINS` (comma-separated; empty allows any origin) are set once. The sidecar refuses to start with a secret shorter than 32 characters.

Caddy proxies `/voice/ws` to the sidecar and sends `/internal/voice` to PHP. A missing profile makes the socket path fail, which matches the feature being off. When an admin kill, a REST end or the reaper closes a session, the next usage tick answers `stop` and the sidecar hangs up the provider.

Usage is ticked about every 15 seconds. A session with no tick for 45 seconds is closed by `app:voice:reap-sessions` on the scheduler tick (about once a minute) and billed up to the last tick. Idle silence of two minutes ends the conversation from the sidecar. The admin max length is `BCONFIG` `LIVE_VOICE` / `MAX_SESSION_SECONDS` (default 1800, floor 60).

Per-provider caps default to OpenAI 50, Google 100, xAI 10, and 4 for a compatible endpoint. Override with `LIVE_VOICE` / `CONCURRENCY_OPENAI` (and `CONCURRENCY_GOOGLE`, `CONCURRENCY_XAI`, `CONCURRENCY_COMPATIBLE`). Redis down refuses a new conversation, because a ticket cannot be made single-use without it.

Gemini sessions send `contextWindowCompression` and reconnect with the resumption handle on `GoAway`. That reconnect does not open a second usage row.

## Your own realtime endpoint

`LIVE_VOICE_COMPATIBLE_WS_URL` points the sidecar at one OpenAI-Realtime-compatible websocket. Empty hides the "Compatible realtime" model. The same variables belong on the backend and on the voice container. Details, including Azure, Qwen Cloud, vLLM-Omni, and the Unmute recipe, are in [LIVE_VOICE_SELF_HOSTED.md](LIVE_VOICE_SELF_HOSTED.md).

That model always uses the relay. Synaplan records the talk time and does not add a per-minute price. A spoken reply in the normal chat stops when the person talks over it, if the microphone was already allowed.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (9/11)**  
> **← Previous:** [4.8 Email Channel & Smart Addressing](EMAIL.md) · **Next:** [4.10 Self-Hosted Live Voice Endpoints →](LIVE_VOICE_SELF_HOSTED.md)
