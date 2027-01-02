> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
> **See also:** [Installation & Deployment](INSTALLATION.md) · [Configuration — Office conversion](CONFIGURATION.md#office-conversion-collabora-code) · [Settings of a Self-Hosted Install](CONFIGURATION_SELFHOST.md)

# Edit Office Files in the Browser (Collabora)

> **In this guide:** How to switch on **Edit document** for Word, Excel and PowerPoint files, whichever way you run Synaplan: the standard checkout (already on), the small stack (three lines), a Collabora you already run beside Nextcloud, OpenCloud or openDesk (two lines), Kubernetes (two values) and a self-hosted server. With the settings on Collabora's side, the checks, and what to look at when the editor does not open.

## What you get

A person opens a Word, Excel, PowerPoint, OpenDocument or RTF file and picks
**Edit document**: in the Library, or in the menu of a file in a chat. The file
opens in [Collabora Online](https://www.collaboraonline.com/) inside Synaplan,
and saving writes it back to the same file.

**New document** in the Library makes an empty Word, Excel or PowerPoint file
in the folder uploads go to and opens it in the editor right away. The file
counts towards the storage like an upload. Once something is written in it
and the editor is closed, the search and the chats know its text; until then
the Library lists it as empty.

**Both buttons follow the configuration by themselves.** They are there when
the editor is configured and gone when it is not; nothing is switched in the
admin pages. The app reads this from the server at run time
(`features.officeEditorEnabled` in `GET /api/v1/config/runtime`), so no
rebuild is needed. Admin **Settings → Features** shows whether the editor
answers. Only the owner of a file can edit it. The mobile apps do not offer
the editor.

The editor is optional. Chat, search, previews and PDF export work without it.

## Pick your case

| You run | What to do | Section |
| ------- | ---------- | ------- |
| The standard checkout (`make up`, `docker compose up -d`) | Nothing. Collabora starts with the stack and the editor is on. | [Standard checkout](#standard-checkout) |
| The small stack (`docker-compose-minimal.yml`) | Three lines in `.env`. | [Small stack](#small-stack) |
| A Collabora you already run (Nextcloud, OpenCloud, openDesk, your own server) | Two lines in Synaplan, one allow rule in Collabora. | [A Collabora you already run](#a-collabora-you-already-run) |
| Kubernetes with the Helm chart | Two values. | [Kubernetes](#kubernetes) |
| A self-hosted server (`deploy/compose.yaml`) | Two lines in `deploy/.env` and a Collabora with a public `https` name. | [Self-hosted server](#self-hosted-server) |
| No editor | Leave `OFFICE_PUBLIC_URL` empty. | [Switch it off](#switch-it-off) |

## The settings

The editor is two addresses. Everything else on this page is about choosing
them.

| Variable | Who uses it | What it is |
| -------- | ----------- | ---------- |
| `OFFICE_PUBLIC_URL` | The person's browser | Where the browser loads the editor from. `https` whenever Synaplan is served over `https`. |
| `OFFICE_WOPI_URL` | Collabora | Where Collabora fetches the file from Synaplan and sends the saved file back. An address **Collabora** can reach; inside one network this can be a private address. |
| `OFFICE_DISCOVERY_URL` | The backend | Optional. Where the backend reads the editor's description (`/hosting/discovery`). Set it only when the backend cannot reach `OFFICE_PUBLIC_URL`. |

```
  browser ──────────────▶ Synaplan
     │                       ▲
     │ loads the editor      │ fetches the file, sends the saved file
     │ OFFICE_PUBLIC_URL     │ OFFICE_WOPI_URL
     ▼                       │
  Collabora ─────────────────┘
```

Both of the first two set: the editor is on. Either one empty or `disabled`:
the button is hidden. The environment is the only place for them, so a
Kubernetes or Compose install is configured without a click.

Converting files (previews, thumbnails, PDF export) is a third, separate
address, `OFFICE_CONVERT_URL`. It may point at the same Collabora or at
another one. See [Office conversion](CONFIGURATION.md#office-conversion-collabora-code).

## Standard checkout

```bash
git clone https://github.com/metadist/synaplan.git && cd synaplan
make up          # or: docker compose up -d
```

Open `http://localhost:5173`, upload a `.docx` in the Library and pick
**Edit document**. Nothing to configure: `docker-compose.yml` starts Collabora
(about 2 GB of memory), publishes the editor on `127.0.0.1:9981` and sets

```bash
OFFICE_PUBLIC_URL=http://localhost:9981
OFFICE_WOPI_URL=http://backend:80
```

Open the app as `http://localhost:<port>`, not as `http://127.0.0.1:<port>`:
the bundled Collabora allows one page address to show it in a frame.

## Small stack

`docker-compose-minimal.yml` keeps Collabora behind the `office` profile. Put
three lines into `.env` next to the compose file, then start as usual:

```bash
COMPOSE_PROFILES=office
OFFICE_PUBLIC_URL=http://localhost:9981
OFFICE_WOPI_URL=http://backend:80
```

```bash
./scripts/compose-up.sh -f docker-compose-minimal.yml
```

The profile alone (without the two URLs) gives previews, thumbnails and PDF
export, and no editor.

## A Collabora you already run

Many installs have one already: beside Nextcloud or OpenCloud, inside
openDesk, or on a server of its own. Synaplan can use it as it is. Nothing is
installed on it, and it needs no Synaplan accounts.

**1. In Synaplan**, two lines (in `.env` next to the compose file, in
`deploy/.env`, or as chart values):

```bash
# The address people's browsers already use for this Collabora
OFFICE_PUBLIC_URL=https://office.example.com
# An address of Synaplan that this Collabora can reach
OFFICE_WOPI_URL=https://synaplan.example.com
```

A Collabora that answers under a path works the same way: give the address
with the path (`OFFICE_PUBLIC_URL=https://cloud.example.com/collabora`).

In the standard checkout the bundled Collabora keeps converting files
(`OFFICE_CONVERT_URL`); only the editor moves to yours. To free its memory,
point `OFFICE_CONVERT_URL` at your server as well, or set it to `disabled`,
and run `docker compose stop collabora`.

**2. In Collabora**, allow Synaplan as a place documents may come from.
Collabora calls this a WOPI host; it is the scheme, host and port of
`OFFICE_WOPI_URL`. With the `collabora/code` image it is one more
`aliasgroup` variable next to the one your cloud already has:

```yaml
environment:
  aliasgroup1: https://cloud.example.com:443       # already there
  aliasgroup2: https://synaplan.example.com:443    # new: Synaplan
```

With a packaged Collabora the same list is `storage.wopi.alias_groups` in
`coolwsd.xml` (`mode="groups"`, one `<group>` with one `<host>` per
application). Restart Collabora after the change.

**3. The frame.** The browser shows the editor inside Synaplan's page, and
Collabora decides which pages may do that. It allows the host of
`OFFICE_WOPI_URL` by itself. So when `OFFICE_WOPI_URL` is the address people
open Synaplan at, step 3 is done. When it is an internal address (as in
`http://synaplan:80` inside a cluster), name the public address in
Collabora's `net.frame_ancestors`:

```yaml
environment:
  extra_params: --o:net.frame_ancestors=https://synaplan.example.com
```

That option takes one address; the image splits `extra_params` at blanks and
drops a second one without a word. For several names of one domain use a
pattern: `https://*.example.com`.

**Check it**, from the machines named:

```bash
# from the Synaplan backend container: the editor describes itself
curl -s https://office.example.com/hosting/discovery | head -3

# from the Collabora machine: Synaplan answers (401 is right: no token)
curl -s -o /dev/null -w '%{http_code}\n' https://synaplan.example.com/api/v1/wopi/files/1
```

Then upload a `.docx`, open it with **Edit document**, change a word, close
the editor and download the file.

## Kubernetes

The chart ([synaplan-charts](https://github.com/metadist/synaplan-charts))
does not install Collabora. It points Synaplan at the one in your cluster:

```yaml
office:
  convertUrl: http://collabora.office.svc.cluster.local:9980   # previews and PDF export
  publicUrl: https://office.example.com                        # the editor, as browsers reach it
  wopiUrl: http://synaplan.synaplan.svc.cluster.local          # Synaplan, as Collabora reaches it
  discoveryUrl: ""                                             # only if the pods cannot reach publicUrl
```

`publicUrl` and `wopiUrl` go together; one without the other fails the
render. They become `OFFICE_PUBLIC_URL`, `OFFICE_WOPI_URL` and
`OFFICE_DISCOVERY_URL` on the web, worker and scheduler pods. Then do steps 2
and 3 of [A Collabora you already run](#a-collabora-you-already-run) on the
cluster's Collabora; with an internal `wopiUrl`, step 3 is needed.

A cluster whose pods cannot call their own public address (no hairpin route)
sets `discoveryUrl` to Collabora's Service, for example
`http://collabora.office.svc.cluster.local:9980`.

## Self-hosted server

`deploy/compose.yaml` passes the three variables on from `deploy/.env`. Its
`office` profile starts a Collabora for conversion only: that container has
no public address, and an editor needs one that browsers reach over `https`.
So the editor of a self-hosted server is a Collabora behind your reverse
proxy, under a name of its own:

```bash
# deploy/.env
OFFICE_PUBLIC_URL=https://office.example.com
OFFICE_WOPI_URL=https://synaplan.example.com
```

The Collabora container for it, behind a proxy that holds the certificate:

```yaml
collabora:
  image: collabora/code:<version>
  environment:
    server_name: office.example.com
    aliasgroup1: https://synaplan.example.com:443
    extra_params: >-
      --o:ssl.enable=false
      --o:ssl.termination=true
      --o:welcome.enable=false
```

The proxy passes WebSockets on and sends everything for
`office.example.com` to port 9980 of that container.

**Close what the internet does not need.** Behind a proxy every request
reaches Collabora from the proxy's address, which Collabora counts as local.
Its file converter would then work for anybody. Let the proxy answer 403 for
these paths (matched without regard to case):

```
/cool/convert-to            /cool/adminws                 /cool/getMetrics
/cool/get-thumbnail         /cool/render-search-result    /cool/mcp
/cool/extract-link-targets  /cool/extract-document-structure
/cool/transform-document-structure                        /browser/dist/admin
```

and the same under `/lool/`. Keep converting on the Collabora of the `office`
profile, which has no public port. Synaplan's own cloud is built this way:
a public editor behind Traefik, and conversion on a private Collabora of
another version.

## The AI sidebar (optional)

Collabora 26.04 has an AI sidebar that answers questions about the open
document, rewrites text, fills cells and adds slides. It can work with the
person's own Synaplan models, without an address or a key to enter. It is
off until both sides are switched on:

```bash
# Synaplan: deploy/.env on a self-hosted server, backend/.env in a checkout
FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED=true
```

```text
# Collabora, added to its extra_params; the address is your OFFICE_WOPI_URL
--o:ai.enabled=true --o:ai.api_url=http://backend:80
```

The sidebar works while the document is open. Switching the assistant off
stops it in editors that are open already, at the next question.

Which model it uses, the key it gets and what is counted are in
[Configuration](CONFIGURATION.md#ai-in-the-editor).

## Switch it off

```bash
OFFICE_PUBLIC_URL=
```

An empty value (or `disabled`) hides **Edit document**; previews keep working.
`docker compose stop collabora` also ends conversion and frees the memory.

## How the backend finds the editor

The backend reads `/hosting/discovery` to learn the address of the editor
page and the file types it opens, and keeps the answer for ten minutes. It
asks, in this order:

1. `OFFICE_DISCOVERY_URL`, when it is set;
2. `OFFICE_CONVERT_URL`, when `OFFICE_PUBLIC_URL` is on this machine
   (`localhost`, `127.x.x.x`): inside a container `localhost` is the container
   itself, so the backend asks the Collabora service of the compose network;
3. `OFFICE_PUBLIC_URL` itself.

The editor and the converter may therefore be two Collabora servers of
different versions. Each is asked for itself.

## When the editor does not open

| What you see | Look at |
| ------------ | ------- |
| No **Edit document** button | `OFFICE_PUBLIC_URL` or `OFFICE_WOPI_URL` is empty in the **container** (`docker compose exec backend printenv \| grep OFFICE`). A line in `.env` reaches it only when the compose file passes the name on. The file type is not one the editor saves (PDF, images). You are in the mobile app. |
| The frame stays empty; the browser console says the page may not be framed | Step 3 above: `net.frame_ancestors` must be the address in the address bar, with its scheme. In the standard checkout: open `http://localhost:5173`, not `127.0.0.1`. |
| "Opening the editor…" does not end | Synaplan is open over `http` while Collabora is told that `https` ends at a proxy (`ssl.termination=true`), or the other way round. Both use the same scheme. Or the proxy does not pass WebSockets on. |
| The editor opens, then says the document cannot be loaded | Collabora cannot reach `OFFICE_WOPI_URL`, or does not allow it. Collabora's log says `Unauthorized WOPI host`: step 2. Otherwise run the second check above from the Collabora machine. |
| Admin **Settings → Features**: the editor is not reachable | The backend cannot reach the address of [How the backend finds the editor](#how-the-backend-finds-the-editor). Set `OFFICE_DISCOVERY_URL` to an address it can reach. |

## What Collabora sees

Collabora gets one file at a time, with a token that is valid for that file
and that person. It never sees a Synaplan password or session, it has no
Synaplan accounts, and it cannot list files. Synaplan checks the token and
the ownership on every load and every save.
