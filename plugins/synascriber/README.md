# Meeting subtitles

This plugin is Synaplan's side of subtitles for **Jitsi** and for **OpenTalk**. **Nextcloud Talk** and **BigBlueButton** follow. An administrator opens **Admin → Meeting notes**. The page is **Speech**, then **Jitsi**, then **OpenTalk**, then **Next**. Everyone finds their own notes under **Apps → Plugins → Meeting notes**; that page holds no settings.

An administrator installs it by starting one small program and telling the meeting app where that program is. Jitsi and OpenTalk each need their own program. The admin of the meeting app does that with a kit from [sidecars/synaplan-transcriber/install](../../sidecars/synaplan-transcriber/install/). There are kits for docker-jitsi-meet, the Jitsi Debian packages, OpenTalk with Docker, systemd, and a Helm chart in synaplan-charts.

The plugin page hands the other admin what they need. **Generate a secret** fills the transcriber secret. **Setup for your Jitsi administrator** and **Setup for your OpenTalk administrator** hold one text to copy and send: the guide, the kit of this release, Synaplan's address, the secret, and for Jitsi the sign-in client. Every kit reads that text from a file. Each section then says when its subtitles service last reported in.

- Install: [docs.synaplan.com/meeting-notes](https://docs.synaplan.com/meeting-notes)
- Jitsi, in this repository: [docs/OPENDESK_MEETING_NOTES.md](../../docs/OPENDESK_MEETING_NOTES.md)
- OpenTalk, in this repository: [docs/OPENTALK_MEETING_NOTES.md](../../docs/OPENTALK_MEETING_NOTES.md)

Jitsi on openDesk, with the Helm charts: add the block in the Jitsi page and apply. The **Meeting notes** button appears. You do not edit Jitsi by hand.

OpenTalk: turn on **OpenTalk meetings: Synaplan writes the subtitles** on this plugin's page, set the speech server and the transcriber secret, start a second program, and paste its address into the OpenTalk controller. The page lists each saved meeting as OpenTalk. A moderator then uses **More options → Enable subtitles**. When the lines stop, the transcript is saved the same way as a Jitsi meeting.

## Speech settings

Under **Speech** on **Admin → Meeting notes**:

| Setting | What it does |
|---------|--------------|
| **Speech-to-text server** | The speech server's address. |
| **Server type** | **whisper.cpp** (the openDesk speech server) or **OpenAI-compatible API** (vLLM or a cloud service). An install from before plugin 0.5.0 keeps working: a model name other than `whisper` counts as an API. |
| **Model name** | For an API only. whisper.cpp loads its model when it starts. |
| **Quality** | For whisper.cpp only: **Fast**, **Balanced** or **Accurate**. Accurate is about twice the work, so on a server without a graphics card, captions can lag. On an API, the model sets the quality. |
| **Words to recognise** | Names, products and terms, separated by commas, at most 600 characters, so the server spells them right. Whisper sometimes leaves out speech that repeats these words. When an answer comes back empty, with a part that is only these words, or much shorter than the speech, Synaplan asks once more without them and keeps the longer answer. |
| **Offered languages** | Any of Whisper's 100 languages, found by name, and **Detect automatically**. How well a language works depends on the model. The openDesk model is tuned for German. |
| **Default language** | One of the offered languages. |
| **Try it** | Records 10 seconds or takes an audio file. It sends the recording with the values on the page, saved or not, in the default language, to the server address on the page. It shows the text, how long the answer took, and the language the server heard. It saves nothing. The saved API key goes only to the saved server, not to a new address you have typed. |

**Detect automatically** lets the server pick the language for every short window. That is less reliable than a set language, so offer it for meetings in more than one language. whisper.cpp gets `language=auto`. Without it, the openDesk server would assume German. An API gets no language and detects one itself.

On openDesk, every apply of the charts writes the speech server, the languages and the default language again. The server type, the quality and the words stay as set on this page.

## For people changing this plugin

How a Jitsi meeting moves from the button to the saved file: [ARCHITECTURE.md](ARCHITECTURE.md).

| Part | Where | Runs in |
|------|-------|---------|
| `backend/` | this plugin | Synaplan |
| `frontend/jitsi/loader.js` | served by Synaplan, loaded by Jitsi | the browser: button and subtitles |
| `frontend/index.js` | this plugin | the plugin page in Synaplan: the notes under Apps, the settings under Admin |
| `frontend/setup.js` | this plugin | the setup text for the other admin, and the last-contact line |
| `mod_synascriber.lua` | [the subtitles image](../../sidecars/synaplan-transcriber/prosody/) | Jitsi's Prosody |
| subtitles service | [sidecars/synaplan-transcriber](../../sidecars/synaplan-transcriber/) | its own container or systemd service |
| `TranscriberCheckController` | this plugin, `GET …/public/transcriber/check?app=` | Synaplan: answers the service's `/check` (needs the transcriber secret) and notes the app's last contact (`ServiceContacts`) |
| `PartnerSetup` | this plugin | Synaplan: the sign-in issuer, audience, and release for the setup text |

Deployment: [synaplan-charts](https://github.com/metadist/synaplan-charts), `technical.synaplan.synascriber`. The chart starts the OpenTalk service when `synascriber.opentalk.enabled` is true. The openDesk Jitsi snippet on the Jitsi page does not turn that on. Jitsi and OpenTalk stay two services.

Tests: `backend/tests/Plugin/SynaScriber/`.

### Upgrading from 0.3.0

Up to 0.3.0 the first account that installed the plugin was its owner: the
transcriber used that account's API key and the sessions were stored under
it. Plugin 0.4.0 refuses that path on both ends, so a deployment moves in
lockstep: set `transcriber_secret` and give the transcriber
`SYNAPLAN_TRANSCRIBER_SECRET` in the same rollout, or meeting notes answer
`not_configured` until both are there. `migrations/002_store_without_owner.sql`
moves the stored sessions to the installation and deletes `owner_user_id`;
plugin migrations run on every install for every user, so the file is
idempotent and a rerun changes nothing. The owner's API key row in
`BAPIKEYS` stays; it authorises nothing on the plugin routes any more and
can be deleted from the API keys page.
