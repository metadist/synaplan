# Subtitles service

This program sits next to Jitsi, or next to OpenTalk. It listens to the meeting and sends the sound to Synaplan. Synaplan sends text back. The sound is not kept.

One container does one meeting app. Jitsi and OpenTalk need two containers.

The guides, including what goes into Jitsi or OpenTalk:

- [docs.synaplan.com/meeting-notes](https://docs.synaplan.com/meeting-notes)
- Jitsi in this repository: [docs/OPENDESK_MEETING_NOTES.md](../../docs/OPENDESK_MEETING_NOTES.md)
- OpenTalk in this repository: [docs/OPENTALK_MEETING_NOTES.md](../../docs/OPENTALK_MEETING_NOTES.md)

## Install kits

The admin of the meeting app installs this service and Synaplan's part of the meeting app from [`install/`](install/). Synaplan itself can run anywhere this service reaches.

Synaplan's admin page (**Admin → Meeting notes**, "Setup for your Jitsi administrator" or "… OpenTalk administrator") copies a setup text with Synaplan's address, the transcriber secret, the sign-in values for Jitsi, and the kit of the same release. Every kit reads its `SYNAPLAN_` values from that text, saved as a file; the same names in the environment win.

| Meeting app installed with | Kit | What it does |
| --- | --- | --- |
| docker-jitsi-meet | [`install/docker-jitsi-meet/synaplan/`](install/docker-jitsi-meet/synaplan/) | `setup.sh synaplan-setup.txt` fills docker-jitsi-meet's `.env`. The compose overlay starts this service and, on every start, writes the Prosody module, the Jicofo block, the button in `custom-config.js`, and the nginx route. |
| Jitsi from the Debian or Ubuntu packages | [`install/debian-jitsi-meet/install.sh`](install/debian-jitsi-meet/install.sh) `--from synaplan-setup.txt` | Installs this service under systemd. It edits Prosody, Jicofo, `config.js`, and nginx between marked lines, checks them, and restarts what changed. `remove` undoes it. |
| OpenTalk with Docker | [`install/opentalk-docker/`](install/opentalk-docker/) | `setup.sh synaplan-setup.txt` writes `synaplan.env` and `controller-section.toml`, the section for OpenTalk's `controller.toml`. The service runs on the host network. |
| Jitsi or OpenTalk without Docker | [`install/systemd/install.sh`](install/systemd/install.sh) `jitsi` or `opentalk`, `--from synaplan-setup.txt` | This service as `synaplan-transcriber@<app>`, with its settings in `/etc/synaplan-transcriber/<app>.env`, started once every value is there. An update is built next to the running version and replaces it only when complete; running services restart only when the program or their settings changed. For OpenTalk it also writes `/etc/synaplan-transcriber/opentalk-controller.toml`. |
| Kubernetes | the `synaplan-transcriber` chart in [synaplan-charts](https://github.com/metadist/synaplan-charts/tree/main/charts/synaplan-transcriber) | This service, the Secrets for Jitsi's Prosody and Jicofo, and example values for jitsi-helm. |

When it starts and every 10 minutes after, this service asks Synaplan the same as `/check` and logs the result when it changes, in lines that start with `Synaplan check:`. Synaplan notes each accepted check as the meeting app's last contact and shows it on the admin page.

`GET /check` asks Synaplan whether it accepts this service, whether a speech server is set, whether the meeting app's part is on, and (for Jitsi) whether Synaplan reaches Prosody. It also reports when Jicofo or OpenTalk called with a key this service refused. It answers `200` with `"ok": true`, or `503` with one sentence per problem. No secret appears in the answer. `/check` needs no sign-in, so Synaplan's answer is kept for 10 seconds and concurrent requests share one call. `GET /health` only says that the service runs.

The Prosody module is in this image at `/app/prosody/mod_synascriber.lua`, so the kits always copy the version that matches the image.

## Settings

| Variable | Meeting app | Meaning |
| --- | --- | --- |
| `TRANSCRIBER_MODE` | all | `jitsi` or `opentalk` |
| `SYNAPLAN_URL` | all | Synaplan's address, as this service reaches it |
| `SYNAPLAN_TRANSCRIBER_SECRET` | all | **Shared secret with the transcriber** on Synaplan's **Admin → Meeting notes** page |
| `TRANSCRIBER_HOST`, `TRANSCRIBER_PORT` | all | Where it listens. Default `0.0.0.0:8095` |
| `TRANSCRIBER_LANGUAGE` | all | Language until a meeting says otherwise: `auto` or a Whisper language code such as `de`, `en` or `yue`. Default `auto` |
| `TRANSCRIBER_AUTH_TOKEN` | Jitsi | What Jicofo sends as `Authorization: Bearer …` |
| `OPENTALK_CONTROLLER_URL`, `OPENTALK_SERVICE_KEY` | OpenTalk | The controller, and one of its service API keys as `id:secret` |
| `OPENTALK_INIT_KEY` | OpenTalk | The key OpenTalk calls `/v1/init` with, as `id:secret` |
| `OPENTALK_LIVEKIT_URL` | OpenTalk | LiveKit, as this service reaches it |

## Image

The image is `ghcr.io/metadist/synaplan-transcriber`. CI publishes `ci-<sha>-amd64` from the tested tar and `ci-<sha>-arm64` from a native build, then a manifest under `latest` on `main` or `<version>`, `<major>.<minor>` and `<major>` on a release tag. A promote tag moves those aliases onto the already published digests. There is no short-commit tag. The image is Debian, not Alpine.

```bash
npm test
npm start
```
