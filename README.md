<div align="center">

<a href="https://www.synaplan.com"><img src="docs/images/hero.svg" alt="Synaplan. Own the flow. Your knowledge, your models, your channels." width="100%"></a>

**Own the flow.** Ask your own documents, and get the answer wherever work happens.

[**Run it**](#quickstart) &nbsp;·&nbsp; [**Try the chat, no account**](https://www.synaplan.com/try-chat) &nbsp;·&nbsp; [**Docs**](https://docs.synaplan.com/) &nbsp;·&nbsp; [**Discord**](https://discord.com/invite/kQB3eDjWfF)

[![Latest release](https://img.shields.io/github/v/release/metadist/synaplan)](https://github.com/metadist/synaplan/releases)
[![GitHub stars](https://img.shields.io/github/stars/metadist/synaplan?style=flat&logo=github)](https://github.com/metadist/synaplan/stargazers)
[![Discord](https://img.shields.io/badge/Discord-join%20us-5865F2?logo=discord&logoColor=white)](https://discord.com/invite/kQB3eDjWfF)
[![metadist/synaplan MCP server](https://glama.ai/mcp/servers/metadist/synaplan/badges/score.svg)](https://glama.ai/mcp/servers/metadist/synaplan)
[![Synaplan MCP connector](https://glama.ai/mcp/connectors/io.github.metadist/synaplan/badges/score.svg)](https://glama.ai/mcp/connectors/io.github.metadist/synaplan)

<p align="center">
  <img src="docs/images/readme/hero.webp" alt="A question about an uploaded team handbook. The answer names the file it came from, then a panel shows the model, the tokens and the cost." width="100%">
</p>

<p align="center"><a href="https://www.youtube.com/watch?v=WjO9mE43uec">▶ Watch the full demo on YouTube</a></p>

<sub>Self-hosting is free, and the <a href="https://www.synaplan.com/try-chat">chat on our site</a> needs no account. The <a href="https://web.synaplan.com/">hosted workspace</a> opens with a paid plan or an invitation code – ask us at <a href="mailto:team@synaplan.com">team@synaplan.com</a>.</sub>

</div>

---

## Own the flow

<p align="center"><img src="docs/images/readme/flow.svg" alt="Your documents flow into Synaplan. It answers with a local or a cloud model, shows the source and the cost, waits for a person to approve, and replies on the website, WhatsApp, Telegram, email, Outlook and the API." width="100%"></p>

One assistant, your documents, every channel. Sensitive work stays on Ollama. Everything else goes to the cloud model you choose, and a mail or a ticket goes out only after a person approves it.

> In production at a yoga studio ([Megaherz Yoga](https://megaherz-yoga.com)), a care service (SANI Pflegedienst), a public-sector cloud (National Secure Cloud) and an ecommerce solution for custom-made kitchen panels.

## See it work

### Start from a ready-made agent

A morning briefing from your mailbox, a contract summary, a helpdesk that answers from your articles. Each one says what it creates and what it needs.

<p align="center"><img src="docs/images/readme/agents.webp" alt="Scrolling through the gallery of ready-made agents: a morning briefing, a contract summary, answers from your own documents, a handbook, an IT helpdesk, meeting notes and an offer from a price list" width="100%"></p>

### Pick the model for each job

A cheap model can sort the question, a strong one answer it, and a local one read what must not leave the house. Every model carries a cost badge, and every answer shows its price.

<p align="center"><img src="docs/images/readme/models.webp" alt="The default model for each kind of work. The chat model list opens and shows each model with a low or high cost badge." width="100%"></p>

### Answer where the question arrives

A widget on your site, WhatsApp, Telegram, a mailbox, Outlook. The files stay in Nextcloud, OpenCloud, or Dropbox.

<p align="center"><img src="docs/images/readme/apps.webp" alt="Scrolling through the Apps page: chat widgets, email, Outlook, cloud folders, Nextcloud, ownCloud, tool servers, the hub and the desktop app" width="100%"></p>

---

## Quickstart

**You need:** Docker with Compose v2 and 8 GB of RAM.

```bash
git clone https://github.com/metadist/synaplan.git
cd synaplan
make up
```

Open **<http://localhost:5173>**, log in as `admin@synaplan.com` / `admin123` and say hello. Your first message starts the **Synaplan Demo – no API key needed** (40 messages a day for 14 days, [how it works](https://docs.synaplan.com/demo)). When you're ready, add [your own key](https://docs.synaplan.com/own-ai-keys) (free: [Groq](https://console.groq.com)) or run [local models with Ollama](https://docs.synaplan.com/modules/local-ai).

The first start downloads everything and takes 5–15 minutes. After that, Synaplan starts in seconds.

> [!IMPORTANT]
> These logins are for trying Synaplan on your own machine. On a server, use the [installer](#install-it-your-way) – it creates its own admin password.

<p align="center"><b>It runs?</b> A <a href="https://github.com/metadist/synaplan/stargazers">⭐ on GitHub</a> is how the next team finds Synaplan.<br><a href="https://github.com/metadist/synaplan/discussions/4026">Show us your setup</a> – we read every post.</p>

---

## Install it your way

| Where | How | Guide |
| --- | --- | --- |
| **Published image, no git** | One `compose.yaml`, then `docker compose up -d` | [Published image](docs/PLATFORM_REFERENCE.md#published-image-no-git-checkout) |
| **Docker GUI** | Portainer, Dockge, Synology: paste the compose file as a stack | [Docker GUI](docs/PLATFORM_REFERENCE.md#published-image-no-git-checkout) |
| **Closed network** | No route to the internet, HTTPS on your LAN address | [Closed network](docs/PLATFORM_REFERENCE.md#closed-network) |
| **Linux server** | The installer pins a release, generates secrets and runs a smoke test | [On a server](docs/PLATFORM_REFERENCE.md#on-a-server) · [all settings](docs/CONFIGURATION_SELFHOST.md) |
| **Kubernetes** | Free Helm charts, Apache-2.0. Every setting comes from the values file | [synaplan-charts](https://github.com/metadist/synaplan-charts) · [all variables](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md) |
| **Coolify** | Paste the service file, then Deploy. Not in the Coolify catalog yet | [On Coolify](deploy/coolify/README.md) |
| **One click** | [RepoCloud](https://repocloud.io/details/Synaplan/) · [Elestio](https://elest.io/open-source/synaplan) | – |
| **Railway** | Optional one-click template for the published image | [Deploy on Railway](https://railway.com/deploy/synaplan) |
| **Managed VPS** | The published image behind HTTPS, step by step | [Simafri](https://www.simafri.com/en/guides/self-host-synaplan/) |
| **Public sector (EU/CH)** | openDesk, Nextcloud and OpenCloud, on-premises or in an EU cloud | [synaplan.eu](https://www.synaplan.eu/) |

A Linux server in one line:

```bash
curl -fsSL https://raw.githubusercontent.com/metadist/synaplan/main/install.sh | \
  bash -s -- --mode server --domain https://ai.example.com
```

**Configure it from one file.** A server install keeps its settings in `deploy/.env`: who can sign up, single sign-on, the limits, provider keys, feature switches, and Claude Code and other coding clients on your own backend. [Every variable and what it does.](docs/CONFIGURATION_SELFHOST.md)

**Sell plans with a usage budget.** With your Stripe keys set, the plans EDU, CORE and PRO include a monthly usage budget. A person reloads it by hand, or switches the automated reload on and chooses at how much budget left it reloads, how much is added, and how often in a billing month. The automated reload is off until you switch it on.

<details>
<summary>The variables of the budget reload</summary>

| Variable | Default | What it does |
| --- | --- | --- |
| `CONFIG_BILLING_AUTO_RELOAD` | `false` | `true`: a person may let their budget reload by itself. Off: nobody is charged without a click |
| `CONFIG_BILLING_RELOAD_MIN_EUR` | `10` | The smallest reload a person can choose, in whole euros |
| `CONFIG_BILLING_RELOAD_MAX_EUR` | `200` | The largest reload a person can choose, in whole euros |
| `CONFIG_BILLING_RELOAD_DEFAULT_EUR` | `{"EDU":10,"CORE":30,"PRO":50}` | The reload amount of a person who chose none, for each plan |
| `CONFIG_BILLING_RELOAD_TRIGGER_EUR` | `1.00` | The budget left, in euros, at which an automated reload starts, until the person chooses their own number |
| `CONFIG_BILLING_RELOAD_MAX_PER_PERIOD` | `5` | The most automated reloads of one account in one billing month. A person can choose fewer. `0`: none |
| `CONFIG_BILLING_RELOAD_TAX_BEHAVIOR` | `exclusive` | `exclusive`: tax comes on top of the reload amount. `inclusive`: tax is part of it |

Where to set them: in `backend/.env` on a git checkout (the commented lines in `backend/.env.example` show each one), in the `env:` list of the Helm values, or as a stored `BILLING` setting. A variable wins over the stored setting. The automated reload also needs the budget gate (`COST_BUDGET_GATE_ENABLED=true`). [Seats and billing](docs/CONFIGURATION.md#seats-and-billing-billing) has every rule, and [Self-hosted billing](docs/BILLING_SELFHOST.md) the Stripe setup.

</details>

**Own the stack.** On-prem, EU cloud, Kubernetes, or fully air-gapped. No training on your data, no forced telemetry, no feature paywall: self-hosted Synaplan is the same software as our cloud, under Apache-2.0. The Helm charts in [synaplan-charts](https://github.com/metadist/synaplan-charts) are free under that same license. They deploy this image, the Nextcloud and OpenCloud apps, optional speech-to-text, and Jitsi meeting notes.

**Upgrade on your schedule.** Set a newer release and start it. The data migrates itself, to the next release or from 4.2.8 straight to 6.1.0. A model its provider has retired is replaced by its successor, and chats, files, and settings are kept. We maintain the code to that rule and will keep to it in the coming years, so a hoster or a company with many installations can plan with it. [How upgrades work.](docs/UPGRADE_PATH.md)

---

## How it compares

People usually arrive comparing Synaplan with a chat window or an app builder. This is what each project is for. It is not a scoreboard.

| | Synaplan | Open WebUI | LibreChat | Dify |
| --- | --- | --- | --- | --- |
| What it is | A team platform: chat, your files as knowledge, a site widget, and the same AI on WhatsApp and email | A chat interface for local and cloud models | A chat app for many providers | A builder for AI apps and workflows |
| First run | Several containers, 8 GB of RAM | One container | A Compose stack | A Compose stack, and a hosted cloud |
| Cost of an answer | Shown on the answer | Not on the answer | Not on the answer | In the builder's usage logs, not on the chat answer |
| Same AI on your site, WhatsApp and email | Yes | No | No | Site widget yes. WhatsApp and email are not built in |

If you only want a chat window, Open WebUI or LibreChat gets you there faster.

---

## Where the AI shows up

The web app in this repo is the full chat, in five languages, light and dark. The same account is on the [App Store](https://apps.apple.com/app/id6784278288?ct=github-readme) and [Google Play](https://play.google.com/store/apps/details?id=com.synaplan.app&referrer=utm_source%3Dgithub-readme). Mail stays inside Outlook with the [Synamail](https://github.com/metadist/Synamail) add-in.

One snippet puts a [chat widget](https://docs.synaplan.com/widget) on a website, and a person can take the conversation over. [WhatsApp](docs/WHATSAPP.md) and [email](docs/EMAIL.md) answer on the channel the question came in on.

[Synaplan Desktop](https://github.com/metadist/synaplan-desktop) pairs a computer and runs skills on it. There is no installer yet, so you build it from source. The same account also reaches Microsoft 365, Dropbox, WebDAV, CalDAV, and IMAP. [How to connect.](docs/CONNECTIONS.md)

## Files stay in your cloud

[OpenCloud](https://github.com/metadist/synaplan-opencloud), [Nextcloud](https://github.com/metadist/synaplan-nextcloud), and [ownCloud.online](https://github.com/metadist/synaplan-owncloud-online) are file providers. From a file you summarize, translate, or ask a question. Add it to a knowledge folder and chat can find it (RAG). The file stays in the cloud that already stores it.

**Watch** a folder or a file and Synaplan keeps that knowledge folder current. New and changed files become searchable there, sent by the app as they change. The same watch can run one of your tasks on new files. [How the apps and a plain WebDAV folder differ.](docs/CONNECTIONS.md#file-apps-opencloud-nextcloud-owncloudonline)

## Meeting subtitles

<details>
<summary>Live subtitles for Jitsi and OpenTalk</summary>

Synaplan writes live subtitles for [Jitsi](docs/OPENDESK_MEETING_NOTES.md) and [OpenTalk](docs/OPENTALK_MEETING_NOTES.md) today. You set the speech service once, under **Admin → Meeting notes**, and each meeting app gets its own small service. When the notes stop, the transcript is saved in Synaplan. Nextcloud Talk and BigBlueButton are next.

</details>

## Programs run in a sidecar

<details>
<summary>How an agent runs a short Python or Node program, safely</summary>

An agent, a chat, or a saved task can ask for a short program: a chart, a cleaned spreadsheet, a change to files the person already picked. PHP hands that run to the [compute sidecar](docs/COMPUTE.md). The sidecar is the process that starts one container and removes it when the run ends.

The container has a read-only root filesystem, no network on a default install, no Linux capabilities, and a non-root user. It works on copies of the chosen files, and result files come back on the chat card. Runtimes, limits, and the workspace folder are in [COMPUTE.md](docs/COMPUTE.md).

An agent uses this when its tools include `code_run`.

</details>

## MCP: use it, offer it, bridge it

<details>
<summary>Consume MCP servers, be one, and bridge them</summary>

Synaplan consumes MCP, provides an MCP server, and bridges the servers you connect into one place you call.

- **Consume.** Connect the MCP servers you already run: a wiki, a ticket system, OpenCloud, your own. Chat, saved tasks, and agents call their tools. Whether a tool runs immediately or asks first follows the permission on that connection. A tool the server does not mark read-only or non-destructive asks before it runs. Reads, and writes the server marks non-destructive, run immediately until you set them to ask or block. [Connections.](docs/CONNECTIONS.md)
- **Provide.** Synaplan is an MCP server at `POST /mcp`. Claude Code, Cursor, and any other client reach your knowledge, your chats, and your memories with your key. [MCP.](https://docs.synaplan.com/mcp)
- **Bridge.** Call your own Synaplan and you reach every MCP service you connected. One key, one address: Synaplan's MCP server, or `POST /api/v1/hub/call`. Synaplan calls each service as you, with the permission you set on that tool, and writes the call to the audit log. Service credentials stay in Synaplan. [Hub.](docs/HUB.md)

</details>

---

## Troubleshooting

<details>
<summary>Port conflicts, RAM, no answers, a slow first start</summary>

| Problem | What to do |
| --- | --- |
| "Port already in use" on start | A port Synaplan needs is taken – see [Port conflicts](docs/INSTALLATION.md#port-conflicts) |
| Containers stop right after start | Give Docker at least 8 GB of RAM, then check `docker compose logs -f backend` |
| Chat gives no answers | Use the Synaplan Demo, paste one provider key, or add the `local-ai` profile – see the [quickstart](#quickstart) |
| First start seems stuck | The first start downloads all images and takes 5–15 minutes. `docker compose logs -f startup-notes` shows where it is |
| Anything else | Ask in [Discord](https://discord.com/invite/kQB3eDjWfF) or open a [GitHub issue](https://github.com/metadist/synaplan/issues) |

</details>

---

## Under the hood

Symfony and Vue, MariaDB VECTOR or Qdrant, Redis, Docker. The core is the app, the database and Redis. Local AI, office files, web search and voice are blocks you switch on. The API is OpenAPI. Synaplan consumes MCP servers, serves `POST /mcp`, and bridges the servers you connect so one call to your Synaplan reaches them. An Anthropic-compatible `/v1/messages` endpoint and a plugin system let you extend it without forking it. The compute sidecar starts a Python or Node container for each program an agent runs.

[Docs](https://docs.synaplan.com/) · [Technical manual](docs/README.md) · [Platform reference](docs/PLATFORM_REFERENCE.md) · [Discussions](https://github.com/metadist/synaplan/discussions) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Discord](https://discord.com/invite/kQB3eDjWfF)

Changing the code? Start with [adding an AI provider](docs/PROVIDERS.md) or [following a tool call](docs/ARCHITECTURE.md#tool-path). [AGENTS.md](AGENTS.md) is the guide for coding agents.

---

## License

[Apache-2.0](LICENSE) · Built in Düsseldorf by [metadist](https://www.synaplan.com) · Member of the Open Source Business Alliance

<p align="center">
  <a href="https://osb-alliance.de/" target="_blank" rel="noopener noreferrer"><img src="docs/images/osba-member.png" alt="OSBA member" width="180" height="90"></a>
</p>

## Tell us how it went

Synaplan is found through the people who use it. Each of these takes a minute:

- **Star the repo.** [⭐ metadist/synaplan](https://github.com/metadist/synaplan/stargazers) is how the next team finds it.
- **Show your setup.** Post it in [Show and tell](https://github.com/metadist/synaplan/discussions/categories/show-and-tell): what you connected, which models, what it answers.
- **Rate the app.** On the [App Store](https://apps.apple.com/app/id6784278288?ct=github-readme) or [Google Play](https://play.google.com/store/apps/details?id=com.synaplan.app&referrer=utm_source%3Dgithub-readme).
- **Something missing or broken?** An [idea](https://github.com/metadist/synaplan/discussions/categories/ideas) or an [issue](https://github.com/metadist/synaplan/issues) helps us more than a silent uninstall.
- **Follow the releases.** **Watch → Custom → Releases** at the top of this page, or join [Discord](https://discord.com/invite/kQB3eDjWfF).
