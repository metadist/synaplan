# Chat dictation that works

Make the microphone in the chat input behave like dictation in ChatGPT,
Claude and Cursor: press, speak in any language, see the right words in the
text field, decide yourself when to send. No browser download prompt, no
surprise send, no quota that runs out after ten recordings.

The owner tried it on 2026-12-14 with the UI in English and spoke German.
Chrome offered to download a speech package of about 800 MB; after a long
dictation four unrelated English words arrived. The code explains the result
(F1, F2). The download prompt does not come from Synaplan code (F4).

Paths are relative to the repository root. Line numbers are from `main` at
`90917e429` (2026-12-14) and will drift.

## Start here

1. Read §0 and tick the decisions. DI1 needs D1 and D7, DI2 needs D3, DI3
   needs D4 and the DI0 numbers.
2. DI1 is the step that fixes what the owner saw. It is small and
   frontend-only. Do it first. Built on 2026-12-16 (`STATUS.md`).
3. Everything after DI3 is optional and costs more than it looks (§5).

## 0. Decisions for the owner

D1, D2 and D7 were approved by the owner on 2026-12-16, as proposed. The others are open.

| # | Question | Proposal |
| - | -------- | -------- |
| D1 | Which engine does the chat microphone use? | **Approved 2026-12-16.** Server transcription whenever the instance has one (`speech.speechToTextAvailable`). The browser's Web Speech API only when the server has none and `WEB_SPEECH_ENABLED` allows it. Today it is the other way round. |
| D2 | Default of `WEB_SPEECH_ENABLED` | **Approved 2026-12-16.** Keep `true`. After DI1 it only runs on instances without server transcription, where the alternative is no microphone at all. `docs/CONFIGURATION.md` already says the audio goes to Google or Apple. A data-residency install keeps setting it to `false`. |
| D3 | Does chat dictation count against the `TRANSCRIPTION` quota? | No. Dictation is recorded under its own usage action `DICTATION`: the provider cost stays in `BUSELOG` and in the cost budget, the `TRANSCRIPTION_*` count quotas no longer apply to it. File, meeting and API transcription keep the count quota. Every product compared in §2.1 offers dictation without a separate charge or cap. |
| D4 | Default SOUND2TEXT model for new and untouched installs | Mistral Voxtral Mini Transcribe 3, if DI0 confirms it on German. Fallback choice: Google Gemini 3.5 Transcribe. Both are in the catalog already. No new provider. |
| D5 | Local whisper.cpp model in the image | Leave as is (`tiny` in `docker-compose.yml`, `base` in `.env.example`) and stop presenting local Whisper as a quality option in the copy. A bigger model (`large-v3-turbo`) is a Docker and build change, so it is asked separately. |
| D6 | Live text while speaking | Not now. Decide after DI1–DI3 have run for a while and after the DI5 spike. |
| D7 | Auto-send after a pause | **Approved 2026-12-16.** Remove it from dictation. The text waits in the field; the person sends. Live voice keeps its own turn-taking and is not touched. |

## 1. Findings

Severity: **H** high, **M** medium, **L** low.

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F1 | H | The browser engine is the primary path. When `SpeechRecognition` exists (Chrome, Edge, Safari) and `WEB_SPEECH_ENABLED` is on (default), the chat never uses the server transcription the instance has configured. The comment says "Web Speech API FIRST". | `frontend/src/components/ChatInput.vue:1148-1168` |
| F2 | H | Web Speech recognizes exactly one language, taken from the UI locale (`en` → `en-US`). It has no detection. German speech in an English UI is decoded as English. The server path detects the language and retries with a hint (`TranscriptionLanguageDecider`, #2323). | `ChatInput.vue:1102-1121`, `backend/src/Service/Stt/TranscriptionLanguageDecider.php` |
| F3 | H | On the Web Speech path the message is sent 4 s after the last final phrase (`SILENCE_TIMEOUT_MS = 4000`). A person who pauses to think has sent a half sentence. The recorder path does not auto-send. | `ChatInput.vue:807`, `:2068-2075` |
| F4 | M | Synaplan never asks the browser to install anything: no `processLocally`, no `SpeechRecognition.install()` (grep over `frontend/src`). The prompt the owner saw comes from the browser's own on-device recognition. Chrome documents about 60 MB per language pack; where 800 MB came from is not known (which browser was used is not recorded). Either way, a core feature depends on UI that Synaplan neither controls nor explains. | `frontend/src/services/webSpeechService.ts` |
| F5 | M | Privacy: on the Web Speech path the audio goes to Google (Chrome) or Apple (Safari), whatever providers the administrator allowed. This contradicts the product's own-server promise for every install that leaves `WEB_SPEECH_ENABLED` at its default. | `backend/src/Service/Stt/WebSpeechConfig.php`, `docs/CONFIGURATION.md:51` |
| F6 | H | A cloud dictation counts against `TRANSCRIPTION_*`: `NEW` has 10 in total, `PRO` 200 a month, `TEAM` 1000, `BUSINESS` 5000. After DI1 every dictation is a server transcription, so a new account cannot dictate after its tenth recording. (Installs made through the setup wizard store `0` for `RATELIMITS_NEW.*`.) | `backend/src/Controller/MessageController.php:674`, `backend/src/Seed/RateLimitConfigSeeder.php:75`, `:90`, `:105`, `:120`, `docs/CONFIGURATION.md:242` |
| F7 | M | Local whisper.cpp usage is not counted at all: `TranscriptionUsageRecorder` runs only inside `AiFacade::transcribe()`, which the local path bypasses. The gate in F6 is checked, the count never grows. Consistent with "local is free", but it means the quota means different things per engine. | `backend/src/Service/Usage/TranscriptionUsageRecorder.php`, `backend/src/Service/File/FileProcessor.php:1303-1335` |
| F8 | M | The shipped default model is the weakest cloud model in the catalog. `DEFAULTMODEL.SOUND2TEXT` seeds `groq:whisper-large-v3`, and the Groq provider recommends it. Artificial Analysis lists it at 4.49 % WER; Voxtral Mini Transcribe 3 2.22 %, Gemini 3.5 Transcribe 2.60 %, GPT Transcribe 3.31 % (§2.2). | `backend/src/Seed/DefaultModelConfigSeeder.php:78`, `backend/src/AI/Provider/GroqProvider.php:176` |
| F9 | L | Which version `voxtral-mini-latest` resolves to is not verified. Mistral marks Mini Transcribe 2 deprecated since 2026-06-09 and names Transcribe 3 as its replacement, but no Mistral page found says where the alias points. The catalog price ($0.003/min) differs from Artificial Analysis ($3.50 per 1000 min). | `backend/src/Model/ModelCatalog.php:5505`, `:5517` |
| F10 | L | Local whisper.cpp ships `tiny` (dev compose, the only file in the running dev container is `ggml-tiny.bin`) or `base` (`.env.example`). These are the smallest Whisper variants and clearly weaker than large-v3, worst on non-English speech. "Self-hosted and free" is the lowest quality in the stack. | `docker-compose.yml:459`, `:645`, `backend/.env.example:795` |
| F11 | L | The speech sessions under `/v1/audio/transcriptions/sessions` are not ready-made live dictation for the chat. They are scoped to an API key (`$apiKeyId` on every method), and each commit window is transcribed on its own through `AiFacade`, so words can be cut at window edges. A browser session cannot use them as they are. | `backend/src/Service/Stt/SttSessionService.php`, `backend/src/Controller/AudioTranscriptionController.php` |
| F12 | L | `ChatInput.vue` has 2541 lines (house limit 300). The dictation code (two engines, silence timer, unmount guards) sits inside it. | `frontend/src/components/ChatInput.vue` |
| F13 | H | Found in the DI1 walk (2026-12-16). When the only known language of an account is English, the retry hint was `en`: German speech detected correctly as German went to a second pass with `language=en`, and Whisper returned an English translation. Measured with Groq Whisper large-v3 on a 4 s German clip: unhinted German, hinted English. Fixed in DI1: English alone is no retry hint; an explicit API language still is. | `backend/src/Service/Stt/SpeechLanguageContext.php` |

### 1.1 What is already right (keep it)

- The recorder path: `AudioRecorder` with echo cancellation, noise
  suppression and the right MIME per browser; upload with
  `purpose=dictation`; the recording is discarded after transcription and
  never becomes a Source (#1909).
- Language handling on the server: unhinted first pass, second pass with a
  hint only when the detected language is outside the person's expected set
  (UI, profile, recent messages, always `en`) (#2323).
- External STT first, local whisper.cpp as fallback when the external call
  returns nothing (#983); no cloud call when no cloud model is configured.
- Cost metering of every external transcription (#1314), the 25 MB upload
  cap and validated language codes (row 54, PA4 part 3).
- The native app already skips Web Speech (iOS WKWebView exposes the
  constructor without a working service) and always records.
- Error codes that name the recovery (`speech_off`, `binary_missing`,
  `model_missing`, `transcription_failed`, #2213).

## 2. Research (2026-12-14)

Every number below comes from a public page read on 2026-12-14. Benchmarks
disagree by 1–2 points between sources, most of them average several
languages or measure English, and some are run by vendors. None gives a
trustworthy German-only ranking. That is why DI0 exists.

### 2.1 How others offer dictation

| Product | Engine | Cost to the person |
| ------- | ------ | ------------------ |
| Cursor | "Built-in speech-to-text" in the agent chat input (changelog 2.0). No page names the vendor or says on-device or cloud; the subprocessor list has no speech entry. cursor.com now redirects to Grok Build docs. | No dictation charge or cap documented. The separate voice chat (Grok Voice) has a daily call limit without a number. |
| VS Code / Copilot | Desktop: on-device model `nemotron-3.5-asr-streaming-0.6b`, downloaded on first use. Web: Microsoft AI voice service. Optional LLM clean-up of punctuation sends the text, not the audio. Sessions stop at 20 min. | Free. |
| ChatGPT | Server transcription; live text while speaking since November 2026; 10-minute limit removed. | All plans, including Free (press reports of the release notes). |
| Claude apps | Dictation in the apps; audio deleted after conversion; 12 languages, German included. | Free plan included. |

Two lessons: nobody charges for dictation, and nobody leaves the engine to
the browser. VS Code shows that a download is acceptable when the product
owns it and explains it.

### 2.2 Speech-to-text models

Artificial Analysis AA-WER (multilingual, mostly English) and list price.
Hourly prices converted from per-1000-minute prices.

| Model | In our catalog | AA-WER | $/hour | Live variant |
| ----- | -------------- | ------ | ------ | ------------ |
| Groq Whisper large-v3 (today's default) | yes | 4.49 % | 0.11 | no |
| Groq Whisper large-v3 Turbo | yes | 4.62 % | 0.04 | no |
| OpenAI GPT Transcribe | yes | 3.31 % | 0.27 | separate product, about 4 %, 1.02 |
| Google Gemini 3.5 Transcribe | yes | 2.60 % | 0.30 | Live 2.9 %, 0.54, 10-minute sessions |
| Mistral Voxtral Mini Transcribe 3 | yes (if `-latest` is v3, F9) | 2.22 % | 0.21 | Realtime 3: 3.6 %, 0.48 |
| Mistral Voxtral Small Transcribe 3 | no | 2.09 % | 0.24 | — |
| xAI Grok Voice Transcribe 2.0 | no (old `grok-stt` retired) | 2.29 % | 0.10 | 2.8 %, 0.20 |
| Meta Muse Voice Transcribe | yes | no independent number found | 0.18 (catalog) | — |
| ElevenLabs Scribe v3 | no (new provider) | 1.95 % | 0.20 | Scribe v3 Live |
| Microsoft MAI-Transcribe-2.5 | no (new provider) | 1.95 % | 0.10 (launch price; one source budgets 0.54 after 2026-12-31, not checked) | MAI-Transcribe-2-Streaming |

German-specific numbers found: Scribe v2 3.1 % and AssemblyAI Universal v3
3.5 % on Multilingual LibriSpeech German (audiobooks, Gladia, vendor-run);
MAI-Transcribe-2 3.47 %, Scribe v2 3.57 %, GPT Transcribe 4.36 % on a
seven-language board that includes German.

Cost per dictation is negligible with any model: 30 seconds cost about
0.2 cents with Voxtral Mini 3, one hour of dictation a month about $0.21.

### 2.3 Sources

- [Artificial Analysis – Speech to Text](https://artificialanalysis.ai/speech-to-text)
- [Aight – Best speech to text API (Nov 2026)](https://getaight.ai/blog/best-speech-to-text-api/)
- [Coval – Best STT providers 2026](https://www.coval.ai/blog/best-speech-to-text-providers-in-2026-independent-benchmarks-and-how-to-choose/)
- [Gladia – STT benchmarks](https://www.gladia.io/competitors/benchmarks)
- [Mistral – Voxtral Transcribe](https://mistral.ai/news/voxtral-transcribe-2/), [Mistral docs – Voxtral Mini Transcribe 2](https://docs.mistral.ai/models/voxtral-mini-transcribe-2)
- [ElevenLabs – API pricing](https://elevenlabs.io/pricing/api)
- [Cursor changelog 2.0](https://cursor.com/changelog/2-0), [Grok Build docs – Prompting](https://docs.grok.com/build/agents-window/agent/prompting), [Grok Build docs – Voice chat](https://docs.grok.com/build/agents-window/agent/voice-chat), [Cursor subprocessors](https://trust.cursor.com/subprocessors)
- [VS Code – Voice](https://code.visualstudio.com/docs/configure/accessibility/voice), [VS Code Speech extension](https://marketplace.visualstudio.com/items?itemName=ms-vscode.vscode-speech)
- [Notebookcheck – ChatGPT Live Dictation](https://notebookcheck.net/ChatGPT-Live-Dictation-removes-the-10-minute-limit-for-all-plans.1455249.0.html)
- [Claude support – Dictation](https://support.claude.com/en/articles/10065434-use-dictation-on-claude-mobile)
- [W3C explainer – On-device speech recognition](https://github.com/WebAudio/web-speech-api/blob/main/explainers/on-device-speech-recognition.md), [blink-dev – Intent to ship on-device Web Speech](https://groups.google.com/a/chromium.org/g/blink-dev/c/VNOok2dbmHM)

## 3. Assessment

The microphone is bad because of one design choice, not because of a
weak model. "Browser first" saves one or two seconds of server latency
and pays for it with accuracy, every language but the UI language,
privacy and the same result in every browser. The code around it is
careful (Android duplicate handling, unmount guards, error codes), but
that care went into patching an API that should not be the main path.

The second problem is commercial, not technical: dictation is metered
like file transcription. Each dictation costs a fraction of a cent, and
every product people compare us with gives it away.

The model is the third lever, and the smallest. Swapping Whisper
large-v3 for Voxtral or Gemini roughly halves the error rate on paper,
but nobody has measured it on German speech, so we measure first.

Live text while speaking is what makes ChatGPT feel fast. It is also
the most expensive piece here, and the existing session API is not a
shortcut (F11). It comes last, after a spike.

## 4. Journeys

| # | Journey | Steps |
| - | ------- | ----- |
| J-DI-1 | Dictate in another language than the UI | UI in English. Press the microphone, speak two German sentences with a pause between them, press stop. The German text is in the field, nothing was sent, the field has focus. |
| J-DI-2 | Pause without sending | Start dictation, say one sentence, wait 10 s, say another, stop. Both sentences are in the field; no message was sent. |
| J-DI-3 | New account dictates more than ten times | Account on level `NEW` with the seeded quota. Dictate eleven short phrases. All eleven are transcribed; the usage page shows the cost; the `TRANSCRIPTION` count did not move. |
| J-DI-4 | Instance without server transcription | No SOUND2TEXT model usable, local Whisper off. With `WEB_SPEECH_ENABLED=true` the browser engine is used (today's behaviour); with `false` the microphone explains itself (existing copy). |
| J-DI-5 | Native app | The app records and transcribes on the server as today; the text arrives in the field. |

A walk is a dated entry in `STATUS.md`. The owner speaks in every walk
that needs a voice; the agent prepares the sentences and waits.

## 5. Steps

| Step | Title | Findings | Needs | Class |
| ---- | ----- | -------- | ----- | ----- |
| DI0 | German measurement set | F8, F9 | owner records the clips | no-app-impact |
| DI1 | Server first, no auto-send | F1, F2, F3, F4, F5, F12 | D1, D2, D7 | ota-candidate |
| DI2 | Dictation outside the count quota | F6, F7 | D3 | backend-only |
| DI3 | A better default model | F8, F9 | D4, DI0 | backend-only, migration |
| DI4 | Honest local Whisper | F10 | D5 (Docker: ask first) | backend-only |
| DI5 | Spike: live text while speaking | F11 | D6, after DI1–DI3 | no-app-impact |
| DI6 | Live text while speaking | F11 | DI5 result, owner go | ota-candidate, backend |

### DI0 German measurement set

Goal: one number per catalog model for German dictation, measured the same
way, before the default changes.

- The owner records 15–20 short dictations (5–40 s): German, a few
  English, a few mixed with English technical words, one noisy room. The
  agent writes the sentences; the owner reads them. The reference text is
  the sentence as written.
- A script under `_devextras/stt-eval/` (no app code) sends every clip to
  `POST /v1/audio/transcriptions` with `model` set, once per active
  SOUND2TEXT row on a stack that has the keys, and writes WER, detected
  language and duration per model to a Markdown table.
- Clips and keys stay out of git (`.gitignore` the clip folder; keys only
  from the environment). The result table goes into `STATUS.md`.
- Also record which model `voxtral-mini-latest` answers with (F9) and
  check the Mistral and Google prices against their pages.

### DI1 Server first, no auto-send

Goal: J-DI-1, J-DI-2, J-DI-4 and J-DI-5 pass.

- Move the dictation logic out of `ChatInput.vue` into a composable
  (`frontend/src/composables/useDictation.ts`): engine choice, recorder,
  Web Speech, state for the activity strip. `ChatInput.vue` shrinks; the
  composable stays under 300 lines.
- Engine choice (D1): recorder and server transcription when
  `configStore.speech.speechToTextAvailable`; Web Speech only when that is
  false, the API exists, the app is not native and `webSpeechEnabled` is
  true; otherwise the existing "no transcription path" message.
- Remove the silence timer and `autoSendPending` from dictation (D7). Keep
  the Web Speech fallback assigning snapshots (#898).
- The activity strip ("recording", "transcribing") now shows for most
  people; check it on mobile width and in dark mode.
- Copy: `chatInput.voiceRealtime` ("Real-time speech recognition (Web
  Speech API)") and `chatInput.voiceWhisper` ("Record and transcribe with
  Whisper") name engines the person does not choose; reword to what
  happens, in all five locales. `listeningStarted` keeps its meaning.
- `docs/CONFIGURATION.md`: `WEB_SPEECH_ENABLED` now means "fallback when
  the server cannot transcribe".
- Tests: `frontend/tests/unit/components/ChatInputDictation.spec.ts`,
  `ChatInputVoiceActivity.spec.ts`, `ChatInputDictationUnmount.spec.ts`,
  `ChatInputLiveCall.spec.ts` and `services/webSpeechService.spec.ts`
  stub Web Speech today; each gets the server-first case, and a test that
  no send happens after a pause. Grep the E2E specs for the microphone
  test ids before pushing.
- UX exit (`docs/UX_CONTRACT.md` §6): J-DI-1, J-DI-2, J-DI-4 walked in the
  browser (U10); the result is in the field, visible at once (U2); copy in
  all five locales (U3); empty, error and flag-off states (U5, U8, U11);
  dark, V2 and 320 px (U9).

### DI2 Dictation outside the count quota

Goal: J-DI-3 passes.

- New usage action `DICTATION` (constant next to
  `TranscriptionUsageRecorder::ACTION`). `AiFacade::transcribe()` takes the
  action from its caller; the chat dictation upload passes `DICTATION`,
  every other caller keeps `TRANSCRIPTION`.
- `MessageController::uploadFileForChat` with `purpose=dictation`: check the cost
  budget (`checkCostBudget`), not `checkLimit('TRANSCRIPTION')`. Over
  budget answers the existing budget error.
- `frontend/src/components/config/UsageStatistics.vue` knows the
  `TRANSCRIPTION` action; it shows `DICTATION` with its own label in all
  five locales.
- Operator control: whether dictation counts against `TRANSCRIPTION` is a
  `BCONFIG` row in an overridable group (`CHAT.DICTATION_COUNTS_AS_TRANSCRIPTION`,
  default off, `CONFIG_CHAT_DICTATION_COUNTS_AS_TRANSCRIPTION`), shown
  locked on the admin page when set from the environment. New boolean:
  member probe in `AdminSwitchReachesMembersTest`. Line in
  `docs/CONFIGURATION.md`; the PR body tells the chart.
- Tests: controller test (eleventh dictation on `NEW` passes, cost row
  written with `DICTATION`), budget-exhausted test, a test that file
  transcription still counts.

### DI3 A better default model

Goal: new and untouched installs dictate with the model D4 picks.

- Only after DI0 shows the pick is at least as good on German as Whisper
  large-v3.
- Seeder: `DEFAULTMODEL.SOUND2TEXT` → the picked catalog key.
- Migration (raw idempotent SQL): `UPDATE` the global
  `DEFAULTMODEL.SOUND2TEXT` row only where it still holds the Groq Whisper
  large-v3 id and the picked provider is configured. A binding an
  administrator chose stays. Release-note line.
- Provider recommendations: check `ProviderDefaultsService` and
  `app:provider:apply-defaults --auto`, so the old recommendation is not
  written back on the next start (the xAI migration
  `Version20260820120000` documents the same trap).
- If F9 shows `-latest` is not v3: pin the versioned model id in the
  catalog and fix the price in the same PR.

### DI4 Honest local Whisper

Goal: nobody picks local Whisper expecting cloud quality without knowing.

- Admin copy for the local Whisper row names the model file in use and
  says that `tiny` and `base` are meant for testing and air-gapped
  installs.
- If D5 says yes: ship `large-v3-turbo` (or a quantized variant) as an
  optional download with a CPU/RAM note. Docker and build change: ask
  first, separate PR.

### DI5 Spike: live text while speaking

Goal: a one-page answer with numbers, no product code.

- Option A: chunked upload from the browser to a session-authenticated
  variant of the STT session API (F11). Measure word cuts at window edges
  and latency with Voxtral and Gemini.
- Option B: provider streaming (Voxtral Mini Transcribe Realtime 3,
  Gemini Live, or another realtime STT) relayed by the backend or the
  voice sidecar, which already carries realtime audio for live voice.
- Report latency to first word, German WER against DI0, cost per hour,
  what breaks behind proxies, and the work per option.

### DI6 Live text while speaking

Planned only after DI5 and the owner's go. Its own step file with the UX
contract block.

## 6. Gates

- Every step: `make format`, the touched Vitest and PHPUnit filters,
  `vue-tsc`, `make -C backend phpstan`; `All Checks Passed` green;
  Copilot review answered.
- Locale parity: new keys in all five locales, placeholders as in English.
- Size: the dictation code leaves `ChatInput.vue`; no new file over the
  limits.
- New boolean admin setting (DI2): member probe.
- Migration (DI3): raw idempotent SQL, `docs/MIGRATIONS.md`, no change to
  a binding an administrator set.
- No step plays or records audio on its own; voice walks wait for the
  owner.

## 7. Risks

- Server transcription adds a second or two after "stop" where Web Speech
  showed words while speaking. Mitigation: the activity strip says
  "transcribing"; DI5/DI6 address it properly.
- An instance whose SOUND2TEXT binding is broken now fails where Web
  Speech used to hide it. Mitigation: the existing error codes name the
  recovery; the walk in DI1 includes a broken binding.
- DI3's migration on installs whose administrator never looked at speech
  changes their provider and their cost. Mitigation: only the untouched
  seeded value, release note, price stays below a cent per dictation.

## 8. Not in scope

- Live voice conversations (`sidecars/synaplan-voice`): own turn-taking,
  own engine.
- Meeting notes (`plugins/synascriber`) and its whisper server.
- New providers (ElevenLabs, Microsoft, AssemblyAI). They lead the
  benchmarks by a few tenths of a point; a provider is an ask-first change
  and is not needed to fix what the owner saw.
- The widget and the OpenAI-compatible `/v1/audio/*` API; row 54 owns the
  API.

## 9. Change log

- 2026-12-14: plan written from a read of `main` at `90917e429` and the
  research in §2. Nothing was run against production; the running dev
  stack was checked for the Whisper model file and the env (no values
  printed).
