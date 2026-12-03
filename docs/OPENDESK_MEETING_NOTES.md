> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (12/12)**
> **← Previous:** [4.10 Self-Hosted Live Voice Endpoints](LIVE_VOICE_SELF_HOSTED.md) · **Next:** [4.12 OpenTalk subtitles →](OPENTALK_MEETING_NOTES.md)

# Meeting subtitles in Jitsi

Synaplan writes subtitles for **Jitsi** and **OpenTalk** today. **Nextcloud Talk** and **BigBlueButton** follow. Each meeting app needs its own small service. Speech is set once.

| Meeting app | Now |
| --- | --- |
| Jitsi | This page |
| OpenTalk | [Meeting subtitles in OpenTalk](OPENTALK_MEETING_NOTES.md) |
| Nextcloud Talk | Follows |
| BigBlueButton | Follows |

In Synaplan, open **Admin → Meeting notes**. The page is four parts: **Speech**, **Jitsi**, **OpenTalk**, **Next**.

Synaplan writes what people say in a Jitsi meeting. People see the lines in the meeting. When the notes stop, each signed-in person gets a text file in Synaplan under **Sources → Generated**.

You already have Jitsi. You start Synaplan's subtitles service and you tell Jitsi where it is. OpenTalk is a different install: [OpenTalk subtitles](OPENTALK_MEETING_NOTES.md). Do not point both at the same service.

The same steps are on [docs.synaplan.com/meeting-notes](https://docs.synaplan.com/meeting-notes).

You need a speech service (Whisper, or one you already use). On openDesk the steps below turn Whisper on.

## OpenDesk, with the Helm charts

Add this and apply. You do not edit Jitsi by hand. The charts put the **Meeting notes** button into Jitsi and start the service.

```yaml
apps:
  synaplanStt:
    enabled: true
technical:
  synaplan:
    synascriber:
      enabled: true
      jitsiRelease: jitsi
customization:
  release:
    jitsi:
      synascriber: "<synaplan-charts>/helmfile/opendesk/synascriber-jitsi.yaml.gotmpl"
```

`<synaplan-charts>` is your checkout of [synaplan-charts](https://github.com/metadist/synaplan-charts). That file is the Jitsi install.

Also put `helmfile/opendesk/synascriber-client.yaml.gotmpl` into the openDesk environment folder, next to `synaplan-client.yaml.gotmpl`. That lets the button sign people in.

Apply the Synaplan release and the Jitsi release. In a meeting, click **Meeting notes**, pick a language, and speak.

## Your own Jitsi

Synaplan adds four things to Jitsi:

- a Prosody module that lets Synaplan switch the subtitles on and off
- a Jicofo setting that sends the speakers' audio to the subtitles service
- the **Meeting notes** button, loaded in Jitsi's `config.js`
- the address `https://<your-jitsi>/synascriber/`, where Synaplan reaches the module

There is a kit for each way of installing Jitsi. It writes all four and starts the subtitles service. Every line a kit adds to a Jitsi file says `synaplan meeting notes`. The rest of your config stays as it is.

| Jitsi installed with | Kit |
| --- | --- |
| [docker-jitsi-meet](https://github.com/jitsi/docker-jitsi-meet) | [`install/docker-jitsi-meet/`](../sidecars/synaplan-transcriber/install/docker-jitsi-meet/synaplan/) |
| The Debian or Ubuntu packages | [`install/debian-jitsi-meet/install.sh`](../sidecars/synaplan-transcriber/install/debian-jitsi-meet/install.sh) |
| Kubernetes, [jitsi-helm](https://github.com/jitsi-contrib/jitsi-helm) 3.14 or newer | the `synaplan-transcriber` chart in [synaplan-charts](https://github.com/metadist/synaplan-charts/tree/main/charts/synaplan-transcriber) |

Take the kit from the same Synaplan version as your Synaplan: the `sidecars/synaplan-transcriber` folder of that release.

### 1. In Synaplan

As an administrator. If **Admin → Meeting notes** is missing:

```bash
php bin/console app:plugin:install-verified-users synascriber
```

Open **Admin → Meeting notes**. Under **Speech**:

| Field | What to put |
| --- | --- |
| Speech-to-text server | The address of Whisper, or of your speech service |
| Shared secret with the transcriber | A long password you invent. The kit needs it too. The field starts empty. Type it once. Leave it blank on a later save, and the stored password stays. |

Under **Jitsi**, turn on **Show the Meeting notes button in Jitsi**. Fill in the other Jitsi fields in step 4.

### 2. The sign-in client

The button signs people in with the identity provider Synaplan trusts. Create a public client there. In Keycloak, use these settings:

| Setting | Value |
| --- | --- |
| Client ID | `synascriber` |
| Client authentication | Off (public client), PKCE `S256` |
| Valid redirect URI | `https://your-synaplan.example/api/v1/plugins/synascriber/jitsi/silent` |
| Web origins | `https://meet.example`, the address people use to join |
| Audience | An audience mapper that adds Synaplan's client to the access token: Synaplan's `OIDC_BEARER_AUDIENCE`, else its `OIDC_CLIENT_ID` |

Without the audience, Synaplan refuses the button's sign-in.

### 3a. docker-jitsi-meet

In the folder with your `docker-compose.yml` and `.env`:

```bash
cp -r <synaplan>/sidecars/synaplan-transcriber/install/docker-jitsi-meet/synaplan .
cat synaplan/env.example >> .env
./synaplan/gen-secrets.sh
```

In `.env`, fill in `SYNAPLAN_URL`, `SYNAPLAN_TRANSCRIBER_SECRET` (from step 1) and `SYNAPLAN_OIDC_ISSUER`. If `.env` already had an `XMPP_MODULES` line, add `synascriber` to it and delete the second one. Then start Jitsi with the kit:

```bash
docker compose -f docker-compose.yml -f synaplan/compose.yml up -d
```

On every start, a short job copies the Prosody module out of the subtitles image and writes the Jicofo, web, and nginx parts. Keep the two `-f` files on every `docker compose` command.

To update, set `SYNAPLAN_TRANSCRIBER_IMAGE` in `.env` to your Synaplan version, for example `ghcr.io/metadist/synaplan-transcriber:6.1.0`, and run the same `up -d`. A changed image or `SYNAPLAN_` setting restarts Prosody or web by itself, and meetings running on them end. The moving tag `:6` keeps its name when `docker compose pull` fetches a new image, so restart Prosody yourself after that:

```bash
docker compose -f docker-compose.yml -f synaplan/compose.yml up -d --force-recreate prosody
```

`SYNAPLAN_ALLOW_FROM` (optional) limits `/synascriber/` to Synaplan's outgoing address.

### 3b. The Debian or Ubuntu packages

You need Node.js 22 or newer. In the `sidecars/synaplan-transcriber` folder:

```bash
sudo SYNAPLAN_URL=https://your-synaplan.example \
     SYNAPLAN_TRANSCRIBER_SECRET='the password from step 1' \
     SYNAPLAN_OIDC_ISSUER=https://your-keycloak.example/realms/your-realm \
     install/debian-jitsi-meet/install.sh
```

It finds the Jitsi site in `/etc/jitsi/meet/`. It then does the following:

- installs the subtitles service as `synaplan-transcriber@jitsi`, with its settings in `/etc/synaplan-transcriber/jitsi.env`
- loads the module in Prosody
- adds the transcription block to `jicofo.conf`
- adds the button to `/etc/jitsi/meet/<domain>-config.js`
- adds `/synascriber/` to nginx

It checks Prosody's and nginx's config. If a check fails, it puts every file back. If the checks pass, it restarts only what changed. Restarting Prosody ends the meetings that are running. At the end it prints what to type into Synaplan.

Run it again after an update. It keeps your settings, which are stored in `/etc/synaplan-transcriber/jitsi-meet.conf`. `install/debian-jitsi-meet/install.sh remove` takes Synaplan out of Jitsi again. The script's header lists the optional settings, for example `SYNAPLAN_ALLOW_FROM`, or a subtitles service on another machine.

### 3c. Kubernetes (jitsi-helm)

Install the subtitles service into Jitsi's namespace:

```bash
helm install synaplan-transcriber oci://ghcr.io/metadist/synaplan-charts/synaplan-transcriber \
  -n jitsi \
  --set synaplan.url=https://your-synaplan.example \
  --set secrets.transcriberSecret='the password from step 1'
```

Add the chart's `examples/jitsi-helm-values.yaml` to Jitsi's release, after you replace its example addresses. The [chart README](https://github.com/metadist/synaplan-charts/tree/main/charts/synaplan-transcriber) explains each part.

### 4. Back in Synaplan

Under **Jitsi**:

| Field | What to put |
| --- | --- |
| Jitsi address (where the button runs) | The address people use to join, such as `https://meet.example` |
| Jitsi connection (Prosody) | `https://meet.example`, through the kit's `/synascriber/` route. When Synaplan runs next to Prosody, Prosody's own address, such as `http://prosody:5280` |
| Shared secret with Jitsi | docker-jitsi-meet: `SYNASCRIBER_SECRET` in `.env`. Debian: the command the script printed. Kubernetes: `kubectl -n jitsi get secret synaplan-transcriber -o jsonpath='{.data.prosody-secret}' \| base64 -d` |

Save.

## Check

The subtitles service checks the whole path:

```bash
curl -s http://127.0.0.1:8095/check
```

Use the machine or pod where the service runs; the docker-jitsi-meet kit publishes it on `127.0.0.1:8095`. `"ok": true` means Synaplan accepted the service, Jitsi is on in Synaplan, and Synaplan reaches Prosody with its secret. Otherwise, each problem is one sentence under `problems`:

| The problem starts with | What is wrong |
| --- | --- |
| Synaplan refused the secret | `SYNAPLAN_TRANSCRIBER_SECRET` and **Shared secret with the transcriber** differ |
| In Synaplan the Jitsi part is off | **Show the Meeting notes button in Jitsi** is off |
| Synaplan has no speech server yet | **Speech-to-text server** under **Speech** is empty |
| Synaplan cannot use Jitsi's Prosody | **Jitsi connection (Prosody)** or **Shared secret with Jitsi** is wrong, or that address does not reach `/synascriber/` |
| Jitsi's bridge called at … with a token this service refused | Jicofo's token and `TRANSCRIBER_AUTH_TOKEN` differ |

Synaplan's answer is kept for 10 seconds, so a fix shows on a check a few seconds later. `/health` only says that the service runs.

In a meeting, click **Meeting notes** and say a sentence. The line shows the speaker's name. When you stop, the text file is under **Sources → Generated**.

## Without a kit

Each part is a file you can write yourself. The kits show the exact text.

- **Service.** Run `ghcr.io/metadist/synaplan-transcriber:6` with `TRANSCRIBER_MODE=jitsi`, `SYNAPLAN_URL`, `SYNAPLAN_TRANSCRIBER_SECRET`, and `TRANSCRIBER_AUTH_TOKEN` (a second password you invent).
- **Prosody.** Copy `/app/prosody/mod_synascriber.lua` from the image into Prosody's plugin folder and load `synascriber` on the meeting host. Pass the **Shared secret with Jitsi** as `SYNASCRIBER_SECRET` or `synascriber_secret`. On the Debian packages, also set `synascriber_muc = "conference.<domain>"`.
- **Jicofo.**

  ```
  jicofo {
    transcription {
      url-template = "ws://the-service:8095/transcribe?sessionId={{MEETING_ID}}"
      http-headers {
        "Authorization" = "Bearer the-second-password"
      }
    }
  }
  ```

- **Button.** Add a script that loads `https://your-synaplan.example/api/v1/plugins/synascriber/assets/jitsi/loader.js` with `data-synaplan`, `data-issuer`, and `data-client-id`. Put it in `config.js`, as the kits do, or in `head.html`.
- **Route.** Proxy `https://<your-jitsi>/synascriber/` to Prosody's HTTP port, `5280`.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (12/12)**
> **← Previous:** [4.10 Self-Hosted Live Voice Endpoints](LIVE_VOICE_SELF_HOSTED.md) · **Next:** [4.12 OpenTalk subtitles →](OPENTALK_MEETING_NOTES.md)
