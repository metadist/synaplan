> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (1/11)**  
> **← Previous:** [3.6 Secure Compute (File Work)](COMPUTE.md) · **Next:** [4.2 Saved Tasks & n8n Webhooks →](N8N.md)

# External Connections

> **In this guide:** The file apps for OpenCloud, Nextcloud, and ownCloud.online (watches and RAG), and how to connect calendars, mailboxes, and issue trackers so the planner and Saved Tasks can read live data (`email_search`, `mcp_fetch`) and deliver generated files, emails, and calendar events (`nextcloud`, `folder`, `calendar`, `dropbox`, `outlook`, `mcp_action`).

Connections let Synaplan reach systems you own — to read from them (Microsoft 365
mail, IMAP mailboxes, MCP servers) or to deliver results into them (a cloud
folder, a calendar). You set a connection up once under **Manage → Connections**;
chat plans, saved tasks, and file delivery then use it.

Credentials are stored in Synaplan's encrypted credential vault (`BCREDENTIALS`) and are never
returned by the API. Deleting a connection also deletes its credential.

Your MCP connections and custom tools can also be reached from your own apps
and AI clients, through Synaplan and as you: see [Hub](HUB.md).

| Connection | Auth Mechanism | Channel Word / Tool | Direction |
| ---------- | -------------- | ------------------- | --------- |
| **[File apps](#file-apps-opencloud-nextcloud-owncloudonline)** | A Synaplan account per person. One shared key does not include watches | watches, knowledge folders | Read files into RAG; optional task on new files |
| **[Nextcloud / ownCloud / WebDAV](#nextcloud--owncloud--generic-webdav-folder-delivery)** | App password | `nextcloud` / `opencloud` / `folder` | Write (deliver generated files), read in chat |
| **[CalDAV Calendar](#caldav-calendar-event-delivery)** | App password | `calendar` | Write (idempotent `.ics` event delivery) |
| **[Dropbox](#dropbox-folder-delivery)** | OAuth 2.0 (offline refresh) | `dropbox` | Write (deliver generated files) |
| **[Microsoft 365](#microsoft-365)** | OAuth 2.0 (Microsoft Graph) | `email_search`, `outlook`, `Mail.Send` | Read mail + Write calendar events + Send mail |
| **[Jira & Confluence](#jira--confluence-via-mcp)** | Atlassian OAuth (hosted MCP) | `mcp_fetch`, `mcp_action` | Read pages/tickets + Opt-in write |
| **[Paired cloud (OpenCloud)](#the-paired-cloud-built-in-mcp-connection)** | Your Synaplan sign-in (shared identity provider), set up by the administrator | `mcp_fetch`, `mcp_action` | Read spaces/files + Opt-in write |

---

## File apps (OpenCloud, Nextcloud, ownCloud.online)

These three apps are how Synaplan works inside the file store. The files
stay there. Synaplan receives a copy when the person asks, and keeps a
knowledge folder searchable (RAG) when they watch a folder or a file.

| App | Where it runs | Repository |
| --- | ------------- | ---------- |
| OpenCloud | OpenCloud 8.1 or newer (shared login, or one API key) | [synaplan-opencloud](https://github.com/metadist/synaplan-opencloud) |
| Nextcloud | Nextcloud 33–35 | [synaplan-nextcloud](https://github.com/metadist/synaplan-nextcloud) |
| ownCloud.online | ownCloud.online 11.0 | [synaplan-owncloud-online](https://github.com/metadist/synaplan-owncloud-online) |

From a file, a person can summarize, translate, or ask a question. Adding
the file to a knowledge folder (Nextcloud: **Add to Knowledge**; OpenCloud
and ownCloud.online: **Make searchable by AI**) is what makes chat able to find
it. Chat in Synaplan, and chat inside the file app, search that folder.
Extraction, embeddings, and search are the pipeline in [RAG.md](RAG.md).

**Watch** a folder or a file and the app keeps that knowledge up to date.
New and changed files become searchable in the knowledge folder the person
picked. The same dialog can instead run one of their saved tasks on new
files, with the new file attached. Synaplan stores the watch
(`cloud:watch`). The app notices changes and uploads what Synaplan asks for.
A file is handled once it has been quiet for a minute; the scheduler hands it
to the worker, so a watch needs both running. A cloud file is one file in
Synaplan: its new version replaces the one before, and a file the person had
made searchable by hand moves to the folder of the watch. A file that could not
be read because a service was down is tried again for about an hour. A watch
with a task takes 100 files an hour, one that keeps files searchable 500, and
all watches of one cloud together 1,000; the rest follows in the hours after.
The files of one task run one after the other. A file read for a watch, with or
without a task, counts once against the person's limit for reading files, and
waits when that limit is used up. The copy a task works on is deleted a week
after its run. Each person also chooses a read ceiling:
only what they watch, also folders they allow, or all of their files.

A watch belongs to one Synaplan person. OpenCloud refuses the watch routes
when the installation uses one shared key (`403`, `watch_shared_key`):
watching needs each person signed in to Synaplan. Nextcloud and
ownCloud.online hide watches in that mode as well. Summarize, translate,
and chat can still use the shared key.

The WebDAV connection in the next section delivers a file Synaplan generated
into a folder. Watches and search live in these apps.

## Nextcloud / ownCloud / generic WebDAV (folder delivery)

Delivers a generated file into a folder on your own cloud. One adapter covers Nextcloud,
ownCloud and any WebDAV server — Nextcloud is a preset, not a separate
integration. Search and watches are the [file apps](#file-apps-opencloud-nextcloud-owncloudonline) above.

**Setup (Nextcloud preset):**

1. In Nextcloud, create an **app password**: *Settings → Security → Devices &
   sessions → Create new app password*. Your account password is never stored.
2. In Synaplan, open *Settings → Connections → Nextcloud folder & calendar* and
   enter the server address (`https://cloud.example.com`), your username, and
   the app password. The DAV path
   (`/remote.php/dav/files/<username>`) is derived automatically; for other
   WebDAV servers, paste the full DAV collection URL instead.
3. The connection is tested immediately (a `PROPFIND` on the collection).

**Channel name (what the planner uses):** every connection gets a short,
prompt-safe name stored as `config.channel`. Nextcloud folders are `nextcloud`,
generic WebDAV folders are `folder`, CalDAV is `calendar`. That name is the
only identifier the planner may put in `params.channel` — never a numeric id
and never the display label (`nextcloud-Ordner (admin)`). In chat, say
*nextcloud*; the Connections page shows the name as a pill so you can see
exactly what to ask for.

**In chat:** after the connection tests successfully, you can ask Synaplan to
generate something and file it there — for example *“create a picture of a cat
and put it in nextcloud”*. The image still appears in chat; a copy is
uploaded to the connected folder.

You can also ask about what is already there — *“which files are in the folder
Invoices of my Nextcloud?”* or *“summarize offer.pdf from the folder Offers of
my OpenCloud”*. Name the connection by its channel name, its product or its own
name; the question right after it needs no name. Without a folder in the
question, Synaplan looks in the folder set in the connection. It does not look
in subfolders. Dropbox only takes files. A cloud linked through its app has its
own setting for what Synaplan may read. With *Only what I watch*, Synaplan knows
the folders you watch by name. With *Also folders I allow*, Synaplan
looks in the folder you allowed; when you allowed several, it names them and asks
for one. With *All my files*, name a folder in the question.

**Behaviour:**

- Files land in the configured folder (default `Synaplan`); missing folders are
  created.
- A file may have up to 100 MB. Its upload may take up to 150 seconds, or 80
  seconds when you save it with the button in the browser. Several files share
  one limit: 15 minutes when a task runs in the background, otherwise at most four.
  A server that stays silent for 20 seconds (Dropbox: 30) ends the upload
  earlier.
- Name conflicts are resolved by renaming (`report (2).docx`) by default;
  `overwrite` can be set in the connection config.
- HTTPS is required, redirects are not followed, and private/reserved network
  addresses are blocked (SSRF guard).
- **Local development only:** a Nextcloud on the Synaplan Docker network
  (`synaplan-nextcloud/docker-compose.dev.yml`, [http://localhost:8081](http://localhost:8081))
  is reached from the backend as `http://nextcloud`. Set
  `DAV_ALLOW_INSECURE_LOCAL=1` (already on in the local compose) while
  `APP_ENV=dev`. Production ignores that flag. Server address in the form:
  `http://nextcloud` — not `http://localhost:8081` (that is the host browser
  URL; inside the backend container `localhost` is the backend itself).
- Failure modes map to the shared vocabulary: a revoked app password reports
  *unauthorized* (and sets the connection to needs-reattention), a full server
  *quota exceeded*, a deleted folder *not found*, a server that does not answer
  or an upload that takes too long *unreachable*. After that, the remaining
  files are not tried (Dropbox: they are, while time is left), and the answer
  says how many were saved.

## CalDAV calendar (event delivery)

Puts the events of a generated `.ics` file into a calendar on your own cloud.
Nextcloud/ownCloud serve CalDAV under the same `remote.php/dav` endpoint and
accept the **same app password** as WebDAV — the Nextcloud preset can create
both connections in one step.

**Idempotency (why re-runs never duplicate events):** every event is written
with a deterministic UID derived from the delivering file and source message.
Before writing, the calendar is queried for that UID (`REPORT`
calendar-query), and the write itself is create-only (`If-None-Match: *`) — an
event that already exists is counted as delivered, never created twice.

The `.ics` download always remains available as the no-connection fallback.

### Calendar entries from a file or an earlier step

A calendar request does not have to name the time itself. *"Put the three
flights of this booking into my calendar"* with a picture of the booking, or
*"add the meeting from Tom's mail to my calendar"*, works in one turn:

- The plan reads first (`file_analysis` for a picture or a document,
  `email_search`, `url_fetch`), and one `calendar_event` step takes every
  entry from that text. Without a reading step it uses the text of the files
  attached to the message, else of the files attached earlier in the chat, so
  a follow-up such as *"it is all in the picture"* works too.
- All entries land in one `.ics` and, with a calendar connected, in that
  calendar. The reply lists each entry with its date and times.
- No hour is invented. An entry is written only when the text that was read
  names its start time. A start the planner wrote is used only when the person
  named it: any clock time in the latest message, or that very hour and minute
  earlier in the chat.
- When neither the message nor anything that was read holds a time, the reply
  asks for it. When no calendar is connected, the reply says so once and the
  `.ics` is attached in the same turn.
- Times are the wall-clock times on the page, placed in the person's time
  zone. A flight that lands in another time zone keeps the arrival time as
  printed.

The reading is one call on the Text Analytics model (the Chat model when none
is set). Its instructions are the internal prompt `tools:calendar_entries`.

## Dropbox (folder delivery)

OAuth2 consent flow, the same framework as Microsoft 365 (no password stored;
Dropbox issues a revocable token). Files delivered through this connection are
stored on a US-hosted cloud — the connection UI labels it accordingly.

**Operator setup (once per installation):** create a Dropbox app (scoped
access, permissions `account_info.read` + `files.content.write`), register the
redirect URI, switch on *Allow public clients (Implicit Grant & PKCE)* —
the connect flow always sends PKCE and Dropbox refuses it otherwise — and
enter the app key/secret under *Admin → Configuration →
Channels → Dropbox*. The in-app setup guide shows the exact redirect URI and
permission list as copyable text.

**User setup:** *Settings → Connections → Connect Dropbox* → sign in and
consent. The connection is named after the Dropbox account and can be
disconnected at any time (Dropbox side: dropbox.com → Settings → Connected
apps).

**Channel name:** `dropbox`. In chat: *“create a marketing plan document and
put it into my Dropbox”* — the file still appears in chat; a copy is uploaded
to the connected Dropbox.

**Behaviour:**

- Files land in the `Synaplan` folder (created implicitly by the upload); a
  different `folder` can be set in the connection config.
- Name conflicts are resolved by Dropbox's native autorename
  (`report (2).docx`) by default; `overwrite` can be set in the connection
  config.
- Access tokens are short-lived and refreshed unattended (the consent
  requests `token_access_type=offline`), so scheduled tasks keep working. A
  revoked consent flips the connection to `reauth_required` and pauses
  dependent tasks until the user reconnects.
- Failure modes map to the shared vocabulary: a full Dropbox reports *quota
  exceeded*, a revoked grant *unauthorized*, throttling *rate limited* (with
  bounded, `Retry-After`-honoring retries).

## Microsoft 365

OAuth2 consent flow (no password stored; Microsoft issues a revocable token).
See the in-app setup guide under *Admin → Configuration → Channels → Microsoft
365*. Content read through this connection comes from a US-hosted cloud —
the connection UI labels it accordingly.

**What a connected account unlocks in chat:**

- **Mail search** (`email_search`): "What is the latest mail of X regarding
  Y, summarize that for me" searches the connected mailbox live via Microsoft
  Graph (delegated `Mail.Read`, read-only). Search results carry short
  previews; only the newest matching mail's full body is fetched so a
  summarize step has real content. Nothing is stored on the server — mail
  content exists only inside that one answer. IMAP accounts (Channels →
  Email Automation) are searched the same way; a user can have both, and the
  results are merged newest-first.
- **Outlook calendar** (channel `outlook`): "Create a meeting reminder for
  tomorrow at 10am and put it into my Outlook" creates the event directly in
  the connected calendar via Microsoft Graph (delegated
  `Calendars.ReadWrite`). Every event is created with a deterministic Graph
  `transactionId` derived from the delivering file and source message, so a
  re-run never duplicates an event (Graph answers 409 for a repeated
  transaction, which counts as already delivered). The `.ics` download stays
  attached to the reply as the no-connection fallback. The times can also
  come from an attached file or an earlier step, and several entries are
  created in one turn: see
  [Calendar entries from a file or an earlier step](#calendar-entries-from-a-file-or-an-earlier-step).
- **Mail from your own mailbox** (`Mail.Send`): "mail it to me" results are
  sent from the connected account itself (they appear in the Outlook Sent
  items) instead of the platform's system mailbox. If the Graph send fails or
  an attachment exceeds Graph's ~3 MB simple-attachment limit, delivery falls
  back to the system mailbox — the mail always arrives.

**Reconnect after a scope change:** accounts connected before the calendar and
send scopes were added carry only the old grant. They keep working for mail
search; the calendar channel is simply not offered and sends fall back to the
system mailbox. Reconnect the account once (*Settings → Connections →
Reconnect*) to grant the new permissions.

## Jira & Confluence (via MCP)

Jira and Confluence connect through **Manage → Connections → MCP Servers**.
Choose the **Jira & Confluence** card, save the
connection, then sign in with your Atlassian account. Synaplan uses Atlassian's
hosted server (`https://mcp.atlassian.com/v2/mcp`). No API token is needed —
Atlassian refuses API tokens unless an organization admin allows them. You can
revoke access in your Atlassian account at any time.

A Confluence page pasted into chat is read through that signed-in connection
when the task has **MCP data sources** turned on. For normal chat questions
that is General Chat. A task that turns it off, or that limits which
connections it may use, does not call Atlassian.

- **Read** (`mcp_fetch`): "search Confluence for the onboarding page and
  summarize it", "list my open Jira tickets" — read-only tools feed the
  answer.
- **Write** (`mcp_action`): "create a Confluence page about X", "open a Jira
  ticket for this bug" — governed by the tool permissions of the connection
  (below).

## The paired cloud (built-in MCP connection)

When your administrator runs a cloud (OpenCloud) on the same sign-in as
Synaplan and has set its MCP address, the cloud is already there under
**Manage → Connections → MCP Servers**: marked as set up by your administrator,
with no address, key or sign-in to enter. Synaplan calls it with your own
sign-in, so you see exactly what you may see in the cloud.

- Ask in chat: "list my OpenCloud spaces", "what is in the Marketing space?".
- You can turn the connection off and on and set its tool permissions (below).
  You cannot edit or delete it.
- It works while you are signed in in the browser. A Saved Task on a schedule,
  an API key or a messaging channel does not carry your sign-in: the cloud is
  not offered there. If chat says to sign in again, do that and repeat the
  request.
- A tool set to **Approve** does not run on this connection yet: the approved
  call is carried out outside your browser session. Set a tool you trust to
  **Auto**, or leave it blocked.

Operators set the address with `PLATFORM_LINKS_OIDC_CLOUD_MCP_URL`, or,
when that variable is empty, on **Manage → Connections → MCP Servers** (and
under Admin → System settings → Inbound Channels → MCP servers). A saved
address is used on the next call, with no restart. When the variable is set,
the page shows that address and does not offer another. See
[Administration](ADMIN.md) ("A cloud that shares Synaplan's identity
provider").

## How chat calls a connection's tools (every MCP connection)

- The planner reads each tool as the server describes it: every argument with
  its type, and the full input schema (nested fields, allowed values) for the
  connection your message names and for tools with nested arguments.
- When the server refuses a call because of its arguments, Synaplan reads the
  server's error, corrects the arguments once with the model for tool work
  (default model **TOOLS**, else **PLAN**) and asks again. The step's card
  shows "Searching again…"; its details show the call that ran. A write
  (`mcp_action`) is never repeated.
- The same happens when a server answers but ignores fields its schema does
  not have, since that answer may not be the one you asked for.
- When a server sends structured data with its answer, the answer step reads
  it too, not only the server's text summary.
- A follow-up in the same chat ("and sorted by playing time?") is planned
  with the connection the turn before used, and the planner sees the calls
  that answered it.

## Tool permissions (every MCP connection)

Open a connection's **Permissions** (Notion: **Apps → Notion → Permissions**;
other connections: **Manage → Connections → MCP Servers →** the row's
**Permissions** button) to see every tool the server offers, with its
description. Each tool has one choice:

| Choice | What happens |
| ------ | ------------ |
| **Auto** | The AI uses the tool without asking |
| **Approve** | The chat shows an approval card first. Nothing runs until you approve. Decline and nothing runs |
| **Block** | The tool is never offered to the AI and is refused on the server |

Tools are grouped as **read**, **write** and **destructive**; a category's
choice sets all its tools at once. Defaults: read and write **Auto**,
destructive **Approve**, nothing **Block**. A change shows a toast with
**Undo**, and a tool set away from its default has **Reset to default**. Auto on
a destructive tool asks for a confirmation first.

The category comes from what the server declares about each tool. A tool is
**read** only when the server marks it read-only, and **write** only when the
server marks it as not destructive. Everything else is **destructive**,
including every tool of a server that declares nothing: it asks first until
you set it to Auto. Connections that existed before this rule keep the choices
you made; tools you had left untouched on such a server now ask.

- **Always allow** on an approval card sets that tool to Auto on your
  connection. It is offered for write tools only, never for destructive ones,
  and never lifts a Block. A tool that is on Auto already does not offer it:
  something else asked, such as a saved task, and the click would change
  nothing.
- **Saved tasks and unattended runs** keep asking before they write, even for
  an Auto tool, unless the step explicitly allows it. Auto set in chat does
  not unlock them.
- With tool approvals switched off instance-wide (`TOOLS.APPROVALS_ENABLED`),
  **Block** still holds, **Approve** tools are refused with a message, and
  **Auto** runs.
- Arguments that delete page content escalate to **Approve** for that call,
  whatever the tool is set to.
- An approval does not outlast a **Block**: if the tool is blocked (on the
  connection, by a group policy or by the instance default) by the time the
  approved call runs, it does not run.
- A **Save to Notion** step follows the permission of Notion's `create-pages`
  tool: Block refuses it before any file is uploaded, Approve makes a saved
  task wait for approval (even when the step allows unattended runs) and
  refuses the step in a chat reply, which cannot ask yet. "Save to Notion"
  set to Off on the **Skills** page refuses the save everywhere, whatever
  the connection allows.
- The step editor of a saved task offers **Save to Notion** only while the
  account has an active Notion connection and may act through connected tools
  (`MULTITASK.MCP_ACTION_ENABLED`). A task that already holds the step keeps
  it, and the editor says which of the two is missing. A Block permission and
  the **Skills** page are not checked there; the run names them.
- A person using a connection shared by an organisation can read its tools but
  cannot change them.
- Connections that existed before this feature let the AI write without
  asking (the old "allow write" switch is gone). A one-time notice on the
  connection says so; destructive tools still ask.

**Connection choice vs. group policy.** The choice on the connection replaces
the instance default for its tools. A group policy and an agent policy can
only tighten it: a tool a group blocks shows as locked in the list and cannot
be raised there.

## Use a connection from other apps (Hub)

Your own MCP connections and custom tools can also be used from your scripts
and AI clients, through Synaplan: open **Apps → Hub**, choose **Read only** or
**Read and write** for a service, and create a key with a hub choice under
**Apps → API & developers**. Synaplan then calls the service as you, with the
permissions above: Block never runs, Approve waits for you under
**Approvals**. Connections someone shares with you and the paired cloud are
not shared this way. The whole flow, the REST and MCP addresses and the
limits are in [Hub](HUB.md).

## Status of a connection

| Status | Meaning |
| ------ | ------- |
| `connected` | The last test reached the system with the stored credential |
| `reauth_required` | The credential was rejected (revoked app password / expired consent) — reconnect; dependent scheduled tasks pause |
| `error` | The system could not be reached, or it answered but something is wrong (e.g. the folder or calendar no longer exists) |
| `never_tested` | Created but not yet verified |

Use the **Test** button on any connection to re-verify it; the result and
timestamp are stored.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (1/11)**  
> **← Previous:** [3.6 Secure Compute (File Work)](COMPUTE.md) · **Next:** [4.2 Saved Tasks & n8n Webhooks →](N8N.md)
