# Kilo Code with Synaplan

Kilo Code is a coding agent for the terminal, the desktop app, VS Code and
JetBrains. Synaplan is the backend behind it: one address, one account, and
every model the installation is allowed to use.

That is a good fit for coding. A session talks to the model many times a
minute. Synaplan keeps the keys of the providers, picks a model per request,
applies the budget of the person, and records the usage. The same GLM 5.3
can come from TensorX, Scaleway, TrustedTokens or another service the
operator has set up. Kilo sees each of those as its own model, with the
provider in the name, so a person can choose the price, the context window
and the place where the code is processed.

The first choice for coding is **GLM 5.3**. On a fresh login Kilo starts
with that model when the account may use it.

These scripts are for a developer machine. They are not part of the
Synaplan image. The product guide is [`docs/KILO_CODE.md`](../../docs/KILO_CODE.md).

## What you need

- A running Synaplan. The backend address is `APP_URL`, for example
  `http://localhost:8000` on the development stack or
  `https://web.synaplan.com` on the hosted service.
- An account that may use API keys. On an installation that sells plans,
  that is a paid plan.
- `curl`. It comes with macOS, most Linux systems, and Windows 10 and later.
- For the Windows script, Node.js if the Kilo CLI is not installed yet.
  macOS and Linux use the official Kilo installer and do not need Node.js.

The reverse proxy of Synaplan has to pass `/.well-known/opencode`,
`/oauth/cli/*` and `/v1/*` to the backend. The proxy inside the Synaplan
image does that. After a change to `_docker/backend/Caddyfile`, restart the
backend so the running proxy reads the new file.

## Install

From this directory:

```bash
# macOS
./install-mac.sh http://localhost:8000

# Linux
./install-linux.sh http://localhost:8000
```

```powershell
# Windows
powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 http://localhost:8000
```

Leave the address out to use `SYNAPLAN_URL`, or `http://localhost:8000` when
that variable is unset.

The script:

1. Finds `kilo`, or installs the CLI.
2. Checks that `/.well-known/opencode` returns the login document.
3. Runs `kilo auth login` with the address you gave.
4. Prints the Synaplan models Kilo can see.

When the terminal prints an address, open it, check that the code on the
page is the code at the end of the address, and press **Allow**. There is
no key to copy. Kilo then has every coding model of the account, with its
context window, output limit and price.

Kilo Desktop, the VS Code extension and the JetBrains plugin use the same
login. After the script finishes, restart Desktop, or type `/reload` in the
editor.

## VS Code, and Grok Build

Kilo Code is a VS Code extension, id `kilocode.kilo-code`. The same
extension runs in Grok Build, which installs editor plugins from Open VSX.

In VS Code:

1. Open Extensions (`Cmd+Shift+X` on macOS, `Ctrl+Shift+X` on Windows and
   Linux).
2. Search for **Kilo Code**.
3. Open the menu next to Install and choose **Install Pre-Release Version**.
   That channel is the current extension; the label is only how the
   Marketplace ships it.

In Grok Build:

1. Open Extensions the same way.
2. Search for **Kilo Code** and install `kilocode.kilo-code`.
3. Reload the window if the editor asks.

The extension brings its own Kilo runtime. A separate CLI install is not
required. Sign-in still happens in a terminal of that window:

```bash
npx -y @kilocode/cli auth login http://localhost:8000
```

Or run the install script for your OS from this directory. Then open the
Kilo Code icon in the side bar and type `/reload`. The model list is the
same one the desktop app and the CLI use.

Grok Build keeps its own agent. Kilo Code is a second agent in the same
window, with Synaplan as its backend.

## Start coding

```bash
cd your-project
kilo
```

If the script found a Kilo Desktop copy that is not on `PATH`, start that
copy with the command the script printed at the end.

`/models` opens the list. Type `synaplan` and a part of the name, for
example `synaplan glm`. Choose the entry under **Synaplan**. A model of
Kilo's own service can have the same name and will ask you to sign in with
Kilo.

A session starts with GLM 5.3 unless the administrator named another coding
model, or you chose one yourself.

## If the dropdown still shows only a few models

Kilo reads `~/.config/kilo/kilo.jsonc` (on Windows the same path under the
user folder) and merges it on top of what Synaplan sends. A hand-written
model list in that file hides every model that is not named there.

Keep permissions and a model you chose yourself. Remove a leftover
`provider.synaplan.models` block if you want the live list from Synaplan.
Then start Kilo again.

`kilo auth list` should show the Synaplan address. If it shows no
credential, run the install script again.

## Multi-routing

Synaplan does not bind Kilo to one vendor. The operator sets the provider
keys. The catalog can offer the same family of models from more than one
service:

| Model | Example ids |
| ----- | ----------- |
| GLM 5.3 (TensorX) | `z-ai/glm-5.3` |
| GLM 5.3 (Scaleway) | `glm-5.3` |
| GLM 5.3 Flash (TensorX) | `z-ai/glm-5.3-flash` |
| Other coding models the account may use | as `GET /v1/models` lists them |

Price, context window and jurisdiction differ. An id always stands for one
provider. The page **Apps → Kilo Code** in Synaplan lists the models of the
signed-in account.

Without a TensorX key, a session starts with the person's default chat
model, or else with the best model marked for code.

## See also

- [`docs/KILO_CODE.md`](../../docs/KILO_CODE.md) — the full guide
- [Kilo Code](https://kilo.ai) — Desktop, CLI, VS Code, JetBrains
- [`docs/OPENAI_COMPATIBLE_API.md`](../../docs/OPENAI_COMPATIBLE_API.md) — the API Kilo uses
