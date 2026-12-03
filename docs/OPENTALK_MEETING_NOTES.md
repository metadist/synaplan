> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (12/12)**
> **← Previous:** [4.11 Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) · **Next:** [5.1 Local Development Workflow →](DEVELOPMENT.md)

# Meeting subtitles in OpenTalk

Synaplan writes subtitles for **Jitsi** and **OpenTalk** today. **Nextcloud Talk** and **BigBlueButton** follow. Each meeting app needs its own small service. Speech is set once, on the same page.

| Meeting app | Now |
| --- | --- |
| Jitsi | [Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) |
| OpenTalk | This page |
| Nextcloud Talk | Follows |
| BigBlueButton | Follows |

In Synaplan, open **Admin → Meeting notes**. The page is four parts: **Speech**, **Jitsi**, **OpenTalk**, **Next**.

Synaplan writes the subtitles in an OpenTalk meeting, and saves the transcript when they stop. People read the lines in the meeting. Each person with a Synaplan account finds the text afterwards. Audio is not kept.

You already have OpenTalk 26.3 or newer. You start Synaplan's subtitles service and you tell OpenTalk where it is. Jitsi is a different install: [Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md). If that service is already running, leave it alone and start a second one.

The same steps are on [docs.synaplan.com/meeting-notes](https://docs.synaplan.com/meeting-notes).

**1. In Synaplan**, as an administrator. If **Admin → Meeting notes** is missing:

```bash
php bin/console app:plugin:install-verified-users synascriber
```

Open **Admin → Meeting notes**.

Under **Speech**, set **Speech-to-text server**. Type a password into **Shared secret with the transcriber**. The field starts empty: type the password once, and leave it blank on a later save so the stored password stays.

Under **OpenTalk**, turn on **OpenTalk meetings: Synaplan writes the subtitles**. Save.

**OpenTalk subtitles** says OK when the speech server answers and the secret is set. That line does not contact OpenTalk. OpenTalk calls the service you start next. **Jitsi** stays off until you turn that part on.

**2. Start the service** on a machine that can reach OpenTalk's LiveKit, including its UDP media ports, as OpenTalk's own services do. The LiveKit address is the one this machine reaches: `http://127.0.0.1:7880` when LiveKit runs on the same machine, else the controller's `[livekit] service_url`.

You need one of the controller's service API keys, from `[http] service_api_keys` in `controller.toml`. It looks like `controller:a-long-secret`. If you do not have it, ask the person who installed OpenTalk. Invent a second password; you paste it into OpenTalk in the next step.

Pick the way that fits your OpenTalk:

- **Docker.** Copy [`install/opentalk-docker/`](../sidecars/synaplan-transcriber/install/opentalk-docker/), copy `synaplan.env.example` to `synaplan.env`, fill it in, and run:

  ```bash
  docker compose -f compose.yml --env-file synaplan.env up -d
  ```

- **Without Docker (systemd).** Node.js 22 or newer. In the `sidecars/synaplan-transcriber` folder:

  ```bash
  sudo SYNAPLAN_URL=https://your-synaplan.example \
       SYNAPLAN_TRANSCRIBER_SECRET='the password from the plugin page' \
       install/systemd/install.sh opentalk
  ```

  Fill in the OpenTalk lines in `/etc/synaplan-transcriber/opentalk.env`. The script already made up `OPENTALK_INIT_KEY`. Then run `sudo systemctl enable --now synaplan-transcriber@opentalk`.

- **Kubernetes.** Install the `synaplan-transcriber` chart from [synaplan-charts](https://github.com/metadist/synaplan-charts/tree/main/charts/synaplan-transcriber) with `mode=opentalk`. Its README has the command.

The service does not start if the LiveKit address is empty.

**3. In OpenTalk.** Add this to the controller's `controller.toml` and restart the controller. The address is the service from step 2, as the RoomServer reaches it. The id and secret are the two halves of `OPENTALK_INIT_KEY`. If the section is already there, replace it: one RoomServer has one transcription service.

```toml
[roomserver.modules.transcription]
url = "http://the-subtitles-service:8095"
api_key = { id = "transcription", secret = "password-you-invent" }
```

**4. In a meeting.** A moderator opens **More options → Enable subtitles**, turns the switch on, picks a language, and saves. Everyone else presses **Show**. Turning the switch off stops the lines.

When the lines stop, Synaplan saves the transcript. Each person in the meeting who has a Synaplan account gets a copy under **Sources → Generated**. When nobody in the meeting matches an account, every administrator gets the copy, so the meeting is not lost. Audio is not kept. OpenTalk itself only says that subtitles are on, so tell people that a transcript is kept.

On **Meeting notes**, the introduction names OpenTalk, and each saved row says OpenTalk. **Open file** opens that copy. The same file is under **Sources → Generated**.

**Check.** On the machine or pod where the service runs:

```bash
curl -s http://127.0.0.1:8095/check
```

`"ok": true` means Synaplan accepted the service and OpenTalk is on in Synaplan. Otherwise each problem is one sentence under `problems`. Example: when OpenTalk calls with a key the service does not accept, it says so, and you compare `api_key` with `OPENTALK_INIT_KEY`. `/health` only says that the service runs.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (12/12)**
> **← Previous:** [4.11 Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) · **Next:** [5.1 Local Development Workflow →](DEVELOPMENT.md)
