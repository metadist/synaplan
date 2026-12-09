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

Two people set this up, often in two organisations. Synaplan hands the OpenTalk side one text with everything it needs from Synaplan.

| Who | Does |
| --- | --- |
| Synaplan's administrator | Turns OpenTalk subtitles on, copies the setup text from Synaplan, and sends it (step 1). |
| OpenTalk's administrator | Starts the subtitles service with that text (step 2) and adds one section to the controller's config (step 3). Nothing goes back: the service reports in to Synaplan by itself. |

The kits need Synaplan 6.1 or newer. Take the kit from the same release as your Synaplan; the setup text names it.

**1. Synaplan's administrator: turn it on and send the setup.** If **Admin → Meeting notes** is missing:

```bash
php bin/console app:plugin:install-verified-users synascriber
```

Open **Admin → Meeting notes**.

1. Under **Speech**, set **Speech-to-text server**. Check **Server type**, pick the languages, and press **Try it** to hear what the server makes of you. The other settings there are explained in the [plugin's README](../plugins/synascriber/README.md#speech-settings).
2. Press **Generate a secret** under **Shared secret with the transcriber**. You can also type a long password of your own.
3. Under **OpenTalk**, turn on **OpenTalk meetings: Synaplan writes the subtitles**. Save.
4. Under **Setup for your OpenTalk administrator**, press **Copy the setup** and send the text.

The text holds the secret, so send it the way you send passwords. After this visit, Synaplan shows only that a secret is set. To send it again, generate a new secret and save. Jitsi and OpenTalk share this secret: from that save on, Synaplan refuses every subtitles service that still has the old one. Send the new text to the administrator of each meeting app you use, and they run their kit again with it.

**OpenTalk subtitles** says OK when the speech server answers and the secret is set. That line does not contact OpenTalk. Once the service from step 2 runs, the section also says when it last reported in. **Jitsi** stays off until you turn that part on.

**2. OpenTalk's administrator: start the service.** Save the text from Synaplan's administrator as `synaplan-setup.txt`, and get the kit with the `curl` line in it. That gives you a folder `synaplan-transcriber`.

Run the service on a machine that can reach OpenTalk's LiveKit, including its UDP media ports, as OpenTalk's own services do. You need two values of your own:

| Setting | Value |
| --- | --- |
| `OPENTALK_CONTROLLER_URL` | The controller's address, such as `https://controller.opentalk.example.com` |
| `OPENTALK_SERVICE_KEY` | One of the controller's service API keys, from `[http] service_api_keys` in `controller.toml`, as `id:secret`, such as `controller:a-long-secret` |
| `OPENTALK_LIVEKIT_URL` (optional) | LiveKit as this machine reaches it. The default `http://127.0.0.1:7880` fits LiveKit on the same machine; else the controller's `[livekit] service_url` |

Pick the way that fits your OpenTalk:

- **Docker.**

  ```bash
  cd synaplan-transcriber/install/opentalk-docker
  OPENTALK_CONTROLLER_URL=https://controller.opentalk.example.com \
  OPENTALK_SERVICE_KEY='controller:a-long-secret' \
    ./setup.sh ~/synaplan-setup.txt
  docker compose -f compose.yml --env-file synaplan.env up -d
  ```

  `setup.sh` writes `synaplan.env` and `controller-section.toml`. Run it again whenever you get a new text or a value changes. The service runs on the host network and listens on port `8095`. When something on this machine already uses that port (the docker-jitsi-meet kit, for one), `setup.sh` takes the next free one and says so. To pick one yourself, set `SYNAPLAN_TRANSCRIBER_PORT` when you run it.

- **Without Docker (systemd).** Node.js 22 or newer.

  ```bash
  sudo OPENTALK_CONTROLLER_URL=https://controller.opentalk.example.com \
       OPENTALK_SERVICE_KEY='controller:a-long-secret' \
       synaplan-transcriber/install/systemd/install.sh opentalk --from synaplan-setup.txt
  ```

  It installs `synaplan-transcriber@opentalk`, writes its settings to `/etc/synaplan-transcriber/opentalk.env`, and starts it once every value is there. It also writes `/etc/synaplan-transcriber/opentalk-controller.toml`. It listens on port `8095`; when something on this machine already uses that port (the Jitsi service, for one), it takes the next free one and says so.

- **Kubernetes.** Install the `synaplan-transcriber` chart from [synaplan-charts](https://github.com/metadist/synaplan-charts/tree/main/charts/synaplan-transcriber) with `mode=opentalk`. Its README has the command; its install notes print the section for step 3.

The service does not start if the LiveKit address is empty.

**3. OpenTalk's administrator: tell the controller.** Paste the section the kit wrote into the controller's `controller.toml` and restart the controller. It holds the address of the service and the key OpenTalk calls it with:

```toml
[roomserver.modules.transcription]
url = "http://127.0.0.1:8095"
api_key = { id = "transcription", secret = "the key the kit made up" }
```

The kit writes `127.0.0.1` into `url`, with the port the service took. That works only when the RoomServer runs on the service machine's host network: as a program there, or as a container with `network_mode: host`. Otherwise, before you paste, change `127.0.0.1` to an address of the service machine that the RoomServer reaches. That covers another machine, and also a container on a Docker network of the same machine, where `127.0.0.1` is the container itself. If the section is already there, replace it: one RoomServer has one transcription service.

**4. In a meeting.** A moderator opens **More options → Enable subtitles**, turns the switch on, picks a language, and saves. Everyone else presses **Show**. Turning the switch off stops the lines.

When the lines stop, Synaplan saves the transcript. Each person in the meeting who has a Synaplan account gets a copy under **Sources → Generated**. When nobody in the meeting matches an account, every administrator gets the copy, so the meeting is not lost. Audio is not kept. OpenTalk itself only says that subtitles are on, so tell people that a transcript is kept.

On **Meeting notes**, the introduction names OpenTalk, and each saved row says OpenTalk. **Open file** opens that copy. The same file is under **Sources → Generated**.

**Check.** The service checks the path to Synaplan when it starts and every 10 minutes. Its log shows the result in lines that start with `Synaplan check:`. The same check on demand, on the machine or pod where the service runs, with the port the kit printed (`8095` unless that was taken):

```bash
curl -s http://127.0.0.1:8095/check
```

`"ok": true` means Synaplan accepted the service and OpenTalk is on in Synaplan. Otherwise each problem is one sentence under `problems`:

| The problem starts with | What is wrong |
| --- | --- |
| Synaplan refused the secret | `SYNAPLAN_TRANSCRIBER_SECRET` and **Shared secret with the transcriber** differ. Ask for a new setup text. |
| In Synaplan the OpenTalk part is off | **OpenTalk meetings: Synaplan writes the subtitles** is off |
| Synaplan has no speech server yet | **Speech-to-text server** under **Speech** is empty |
| OpenTalk called at … with a key this service refused | The controller's `api_key` differs from `OPENTALK_INIT_KEY`. Paste the kit's section again. |
| Synaplan at … does not answer | `SYNAPLAN_URL` is wrong, or this machine cannot reach it |

`/health` only says that the service runs. On the Synaplan side, the **OpenTalk** section says when the service last reported in. No report means the service has not started, or it cannot reach Synaplan.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (12/12)**
> **← Previous:** [4.11 Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) · **Next:** [5.1 Local Development Workflow →](DEVELOPMENT.md)
