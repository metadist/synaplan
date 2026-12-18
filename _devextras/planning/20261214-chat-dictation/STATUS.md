# Chat dictation — STATUS

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk or a run
is an entry here, not a chat message.

| Step | State | PR | Notes |
| ---- | ----- | -- | ----- |
| DI0 | not started | — | waits for the owner's recordings |
| DI1 | merged 2026-12-16 | [#3827](https://github.com/metadist/synaplan/pull/3827) | D1, D2, D7 approved 2026-12-16; J-DI-1, J-DI-2, J-DI-4 walked |
| DI2 | not started | — | waits for §0 D3 |
| DI3 | not started | — | waits for §0 D4 and DI0 |
| DI4 | not started | — | waits for §0 D5 (Docker: ask first) |
| DI5 | not started | — | waits for §0 D6, after DI1–DI3 |
| DI6 | not started | — | waits for DI5 and the owner's go |

Journeys J-DI-1, J-DI-2 and J-DI-4 are walked (DI1 below). J-DI-3 waits for DI2,
J-DI-5 for an app build.

## Plan written, 2026-12-14

Written from a read of `main` at `90917e429` and public sources read the
same day (master plan §2). Nothing was run against production. On the dev
stack the backend container holds only `ggml-tiny.bin` and runs with
`WHISPER_DEFAULT_MODEL=tiny`. The owner's report that started the plan:
UI in English, German speech, a browser prompt to download about 800 MB,
four unrelated English words as the result. Which browser it was is not
recorded.

## DI1 built and walked, 2026-12-16

The owner approved D1, D2 and D7 as proposed. The dictation code left
`ChatInput.vue` (2542 → 2147 lines; the size ledger is lowered to match)
for `frontend/src/composables/useDictation.ts` (engine choice, state,
the iOS shortcut seam) and `dictationEngines.ts` (the browser engine and
the recorder). The microphone records for the server whenever
`speech.speechToTextAvailable` is true; the browser engine runs only
where the server cannot transcribe and `WEB_SPEECH_ENABLED` allows it.
The 4 s silence timer and the automatic send are gone. The button title
says what happens instead of naming an engine (`chatInput.voiceDictate`,
`chatInput.voiceDictateBrowser`, five locales).

Walked on the dev stack (`main` at `e10b52e42` plus this branch) in
headless Chromium, signed in as `demo`, interface in English. The
microphone was a fake capture device playing a file: two German
sentences from the stack's own TTS service (`de_DE-kerstin-low`) with
8 s of silence between them. No person's voice was recorded.

| Journey | Result |
| ------- | ------ |
| J-DI-1 | Title "Dictate. Press again to stop; the text goes into the field." The strip said "Recording...", then "Transcribing..." after stop. The field held "Bitte fasse mir die wichtigsten Punkte des Vertrags zusammen und schreibe die Antwort auf Deutsch.", in German, with the textarea focused |
| J-DI-2 | The 8 s pause inside the recording sent nothing. 8 s after the transcript the field was unchanged and no new message existed (the chat showed only the day-old messages it opened with) |
| J-DI-4 | Runtime config answered with `speechToTextAvailable: false` (Playwright route): with `webSpeechEnabled: true` the microphone shows with the browser title "Dictate with your browser's speech recognition, in the interface language only. Press again to stop."; with `false` it is hidden |
| U9 | 320 px wide, light and dark: the strip and the control bar fit, no horizontal overflow |

**Found in the walk, fixed in the same step (F13).** A send during a
server recording used to drop the recording (the old code discarded it on
send, which only mattered on the fallback path then). Now Enter or Send
while recording stops it, the transcript lands in the field, and nothing
is sent; walked: "Kurze Frage:" typed, German spoken, Enter → field
"Kurze Frage: Bitte fasse mir die wichtigsten Punkte des Vertrags
zusammen.", no message; a second Enter sent it. The same walk first
returned "Please summarize the most important points of the contract for
me.": the account's only known language was English, so the server's
retry forced `language=en` on German speech detected correctly, and
Whisper translated. A direct Groq call on the clip gave German unhinted
and English with `language=en`. English alone is no retry hint any more;
after the change both clips came back German in all three calls.

A guest cannot upload a recording, so a guest keeps the browser engine
where the browser has one and gets no microphone where it has none
(review of #3827). Walked as a guest on `/`: the microphone shows with
the browser title. `submitText()` now answers false while a recording
holds the send, so the search page's "not sent" notice still shows.

Not walked: the browser engine's recognition itself (headless Chromium
has no recognition service; the unit tests cover its snapshots and that
it never sends), the native app (J-DI-5), and the owner's own voice.
