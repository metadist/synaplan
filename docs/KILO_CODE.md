> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations**  
> **Related:** [OpenAI-Compatible API (`/v1`)](OPENAI_COMPATIBLE_API.md) · [Anthropic-Compatible API (Claude Code)](ANTHROPIC_COMPATIBLE_API.md)

# Kilo Code with Synaplan

> **In this guide:** How to write code with [Kilo Code](https://kilo.ai) on the AI models of a Synaplan account: the three commands to start, the VS Code extension, how to choose a model, how the agent works through a task, how it uses the context window and what a step costs, the limits that apply, and what an operator sets up.

Kilo Code is an open-source coding agent for the terminal, VS Code and JetBrains. It reads and changes the files of a project on your computer. Synaplan supplies the AI model, keeps the account and its budget, and records the usage. The first choice for coding is **GLM 5.3**, served by TensorX.

## Start coding

You need a Synaplan account that may use API keys (a paid plan on an installation that sells plans) and [Node.js](https://nodejs.org). These three steps are for the terminal. For the editor, go to [Kilo Code in VS Code](#kilo-code-in-vs-code).

```bash
npm install -g @kilocode/cli                  # 1. install
kilo auth login https://your-synaplan-host    # 2. connect
cd your-project && kilo                       # 3. start coding
```

Step 2 prints an address. Open it, check that the code on the page is the code at the end of the address, and press **Allow**. The terminal goes on by itself. There is no key to copy and no file to edit: Kilo Code now has every coding model of your account, with its context window, output limit and price, and starts with GLM 5.3.

Then type what you want, for example:

> The test suite fails. Find the reason, fix the code, then add a function `discount(items, percent)` with tests, and run the tests.

The page **Apps → Kilo Code** in Synaplan shows the same commands with the address of your installation filled in, and the list of models.

### Commands to know

| In the terminal | What it does |
| --------------- | ------------ |
| `/models` | Choose another [model](#choose-a-model) |
| Tab | Change the agent: `code`, `plan`, `ask`, `debug` |
| `@` and a file name | Point the agent at a file, so it does not have to search |
| `!` at the start of a line | Run a command yourself. The agent sees the output |
| Escape, twice | Stop the agent |
| `/undo` | Take back your last instruction and the changes to files that followed it (in a Git project) |
| `/compact` | [Condense](#condensing) the conversation now |
| `/new`, `/sessions` | Start a new session, go back to an earlier one |
| `/init` | Write an `AGENTS.md` file with the rules of the project |

`kilo --continue` opens the last session again. `kilo run "…"` works off one instruction without the interface, for scripts.

### OpenCode

Kilo Code is built on [OpenCode](https://opencode.ai), which connects the same way:

```bash
opencode auth login https://your-synaplan-host
```

## Kilo Code in VS Code

The extension is the same agent in a side panel, and it uses the same login. Three steps, with nothing else to install but Node.js:

1. Open **Extensions** and install **Kilo Code** (publisher Kilo Code, `kilocode.kilo-code`).
2. Open a terminal in VS Code (**Terminal → New Terminal**), run this command, open the address it prints and press **Allow**:

   ```bash
   npx -y @kilocode/cli auth login https://your-synaplan-host
   ```

3. Click the Kilo Code icon in the side bar and type `/reload` once. The line under the input now says **GLM 5.3 (TensorX)**, and you can start.

If you already connected Kilo Code in a terminal on this computer, leave out step 2. Under **Settings → Providers** in Kilo Code, Synaplan is then listed as a connected provider. You do not have to change anything there: Synaplan sends models, limits and prices at every start.

**Permissions.** At the first start the extension asks how you want to work. **Review first** shows every change as a diff and asks before it edits a file or runs a command. **High autonomy** edits and runs commands in the project without asking. The choice is written to `~/.config/kilo/kilo.jsonc`, so it also holds for Kilo Code in the terminal.

**Model.** Click the name under the input, or type `/models`. Each entry names the service it belongs to, and yours say **Synaplan**. The choice holds for the open session. For new sessions, set the **Default Model** under **Settings → Models**, where you can also give each agent its own model.

**Context window.** The top of the panel shows the cost of the session and the share of the window in use. The icon next to them condenses the conversation. **Settings → Context** has the switch and the limit for [automatic condensing](#condensing).

**Remote work.** With Remote SSH, WSL or a dev container, run step 2 in the terminal of that VS Code window. Kilo Code then works on that computer, and the login has to be there. The page with **Allow** may warn that the terminal is in another network, which is normal in this case.

### Without Node.js

The extension brings its own copy of Kilo Code, which can log in too. On Linux and macOS, run this in the terminal of VS Code:

```bash
"$(ls -d ~/.vscode/extensions/kilocode.kilo-code-*/bin/kilo | tail -1)" auth login https://your-synaplan-host
```

On a remote computer the folder is `~/.vscode-server/extensions`. On Windows the file is `bin\kilo.exe` in the folder of the extension.

### With an API key

Without a terminal, enter the connection in a form:

1. Create a key in Synaplan under **Apps → API & developers**.
2. In Kilo Code, open **Settings → Providers → Custom provider** and press **Connect**. Enter `synaplan` as provider ID, `https://your-synaplan-host/v1` as base URL, and the key.
3. Kilo Code fetches the list of models and ticks all of them, those for images and speech too. Press **Deselect all**, choose the ones you want to code with, and save.
4. The form does not ask for the context window, and [without it a long session is never condensed](#condensing). Open **Global Config** at the top of the settings and add the limits to each model. **Apps → Kilo Code** in Synaplan has the line for the default model ready to copy.

```jsonc
"z-ai/glm-5.3": {
  "name": "GLM 5.3",
  "limit": { "context": 1048576, "input": 256000, "output": 64000 }
}
```

The login saves you steps 3 and 4, and it keeps models and limits up to date.

### JetBrains

The plugin for JetBrains IDEs uses the same login: run step 2 in the terminal of the IDE and restart it.

## Choose a model

A session starts with the coding model of your Synaplan. That is GLM 5.3, unless your administrator named another one or you chose one yourself. `/models` opens the list.

> [!IMPORTANT]
> In the terminal, type `synaplan` and a part of the name, for example `synaplan flash`. The list begins with the models of Kilo's own service, and many have the same names. If you choose one of those, Kilo Code asks you to sign in with Kilo. Your models stand under the heading **Synaplan**.

To see only the models of Synaplan, add this to `~/.config/kilo/kilo.jsonc`:

```jsonc
{ "enabled_providers": ["synaplan"] }
```

| Key or command | What it does |
| -------------- | ------------ |
| `/models`, or Ctrl+X and then M | Opens the list |
| Ctrl+F in the list | Marks a favorite |
| F2, Shift+F2 | Next or previous model you used lately |
| `kilo -m synaplan/z-ai/glm-5.3-flash` | Starts with this model |
| `kilo models synaplan` | Prints the ids of all your models. `--verbose` adds limits and prices |

### Which model for what

| | GLM 5.3 (TensorX) | GLM 5.3 Flash (TensorX) |
| --- | --- | --- |
| Id | `z-ai/glm-5.3` | `z-ai/glm-5.3-flash` |
| Use it for | Everything that needs thought: a new feature, a bug nobody understands, a change across many files | Clear, small work: a rename, a test after a pattern, a text, a question about the code |
| Reads images | No | Yes, for example a screenshot of a faulty page |
| Context window / working window | 1,048,576 / 256,000 | 1,048,576 / 256,000 |
| Price of a million tokens: input / cached input / output | US$1.75 / 0.4375 / 4.50 | US$0.20 / 0.05 / 0.50 |

These are TensorX's list prices on 1 January 2027. Your Synaplan may add a fee and a markup, and Kilo Code shows the price with both.

- **Compare the cached price first.** In a coding session most of the input comes from [the provider's cache](#the-cache). A model with cheap input and no discount for the cache can cost more than GLM 5.3.
- **The same model from several providers** is listed once for each, with the provider in brackets: GLM 5.3 (TensorX), GLM 5.3 (Scaleway). Price and context window differ, and so does the place where your code is processed. An id always stands for one provider.
- **Thinking levels.** Kilo Code offers none for the models of Synaplan. Each thinks as much as its provider has set.
- **A model is missing** when your plan or group does not allow it, when it cannot call tools, or when its context window is unknown or too small. **Apps → Kilo Code** lists those you have, and [the rules](#for-operators) are below.

### Which model a session uses

The first of these that exists wins:

1. The model you chose in this run, with `/models` or `-m`.
2. The model your `kilo.jsonc` names for the agent.
3. The model you last chose for this agent. Kilo Code in the terminal remembers it for each agent, also after a restart.
4. The `model` in your `kilo.jsonc`, or else the one Synaplan names.

So when a session in the terminal no longer starts with GLM 5.3, an earlier choice of yours is the reason: choose GLM 5.3 once more. `kilo run` does not use point 3.

To settle it for good, for yourself in `~/.config/kilo/kilo.jsonc` or for everybody in a project in its `kilo.jsonc`:

```jsonc
{
  "model": "synaplan/z-ai/glm-5.3",
  "agent": {
    "ask": { "model": "synaplan/z-ai/glm-5.3-flash" },
    "explore": { "model": "synaplan/z-ai/glm-5.3-flash" }
  }
}
```

Here questions and searches through the code go to the cheaper model, and the work stays with GLM 5.3. A model id in `kilo.jsonc` is always `synaplan/` and the id from the list. The file of the project wins over your own, and your own over what Synaplan sends.

**Side jobs**, such as the title of a new session, go to the model of the session, and so does the summary in [your session in Synaplan](#your-sessions-in-synaplan). To give titles and the like to a cheaper model, set `"small_model": "synaplan/z-ai/glm-5.3-flash"`.

### Change the model in the middle of a session

You can, and the conversation stays. Two things happen:

- The new model has nothing in its cache, so the next step pays the full input price for the whole conversation. With 100,000 tokens on GLM 5.3 that is US$0.18 instead of US$0.04.
- If the conversation is longer than the working window of the new model, Kilo Code condenses it first.

Change the model between two tasks. In the middle of one, run `/compact` before you change, while the model that can read the whole conversation is still at work.

## How the coding is done

The model does not run on your computer, and your project is not uploaded. The two sides divide the work:

| Kilo Code, on your computer | Synaplan |
| --------------------------- | -------- |
| Reads, searches and changes files | Checks the key, the plan, the group's allowed models and the budget |
| Runs commands, such as your tests | Sends the request to the provider of the model |
| Asks you before it runs a command that is not on its safe list | Streams the answer back, tool calls included |
| Keeps the session and condenses it | Records tokens and cost, and keeps a chat for the session |

Synaplan sees what Kilo Code sends: your instructions, the parts of files the agent read, and the output of commands. It passes them to the provider of the model you chose. It never opens a file or runs a command on your computer. What it keeps is described under [Your sessions in Synaplan](#your-sessions-in-synaplan).

### The agentic loop

One instruction from you is worked off in **steps**. A step is one request to the model:

```mermaid
sequenceDiagram
    participant You
    participant Kilo as Kilo Code (your computer)
    participant Syn as Synaplan
    participant Model as GLM 5.3 (TensorX)
    You->>Kilo: "The tests fail. Fix it."
    loop until the model answers without a tool call
        Kilo->>Syn: whole conversation + list of tools
        Syn->>Model: checked, metered, passed on
        Model-->>Syn: text and tool calls
        Syn-->>Kilo: streamed
        Kilo->>Kilo: runs the tools (read, edit, bash, …)
    end
    Kilo->>You: what was changed
```

1. Kilo Code sends the whole conversation: its own instructions, the list of tools, your message, and everything that happened since.
2. The model answers with text, with **tool calls** (read this file, replace these lines, run this command), or with both.
3. Kilo Code runs the tools on your computer and adds the results to the conversation.
4. It sends the next request. The loop ends when the model answers without a tool call.

The instruction above, on a small Python project, took ten steps and 20 seconds with GLM 5.3:

| Step | What the model asked for |
| ---- | ------------------------ |
| 1 | List the folder |
| 2 | Read `cart.py` and `test_cart.py` |
| 3 | Fix `total()` and add `discount()` |
| 4 | Add tests |
| 5–8 | Run the tests, find the test runner missing, install it |
| 9 | Run the tests again: all pass |
| 10 | Say what was changed |

What keeps the loop in hand:

- **Permissions.** Kilo Code reads and edits files inside the project, and asks before it runs a command that is not on its list of safe ones, leaves the project folder, or reads a `.env` file. In VS Code with **Review first**, and in JetBrains, it also asks before an edit. `kilo --auto` approves everything that is not forbidden: use it in a container or on a machine that can be thrown away, because the agent then also installs packages on its own, as in steps 5 to 8 above.
- **The loop guard.** When the model makes the same tool call with the same input three times in a row, Kilo Code stops and asks you.
- **Agents.** `code` does the work. `plan` designs without changing code, `ask` answers questions, `debug` looks for the cause of a fault. Switch with the Tab key. For a larger change, start with `plan` and hand the plan to `code`.
- **Long tool output** is cut at 2,000 lines or 50 KB, so one noisy command does not fill the conversation.
- **Project rules.** Write down how the project is built and tested in an `AGENTS.md` file in its root. Kilo Code sends it with every step, which saves the steps the agent would need to find out. Keep it short for the same reason.

A model has to be able to call tools to drive this loop. Synaplan offers Kilo Code only models that can.

## The context window

The model has no memory between two steps. Kilo Code sends the whole conversation each time, and the **context window** is the largest conversation the model can read. All sizes are in tokens; a token is about four characters of English text or code.

| | GLM 5.3 (TensorX) |
| --- | --- |
| Context window of the model | 1,048,576 |
| **Working window** in Kilo Code | 256,000 |
| Conversation is condensed at | 236,000 |
| Longest answer of the model | 64,000 |
| Longest answer Kilo Code asks for in one step | 32,000 |

You do not have to set any of this. Synaplan sends the numbers for every model at each start.

### What fills it

| Part | Size |
| ---- | ---- |
| Kilo Code's own instructions and its list of tools | About 15,000 tokens, from the first step on |
| `AGENTS.md` of the project | Its length, in every step |
| MCP servers you connected | The description of each tool, in every step. Switch off those you do not need |
| Files the agent reads | 10,000 to 12,000 tokens for 1,000 lines of code |
| Output of commands | At most 2,000 lines or 50 KB each, about 12,000 tokens |
| Your messages, the answers, the changes | Usually the smallest part |

### Read the display

Kilo Code shows a line such as `17.2K (2%) · $0.05`: 17,200 tokens are in the conversation, 2% of the window is used, and the session has cost 5 cents.

The percentage counts from the **full** window, not from the working window. GLM 5.3 is therefore condensed at about **23%**, and that is as intended.

### Why 256,000 and not a million

Because every step sends the whole conversation again, its size decides what a step costs and how long it takes. With GLM 5.3 a step at 236,000 tokens costs about US$0.10 when the provider has the conversation in its cache, and at a full million about US$0.46. A task has tens of steps. So Synaplan tells Kilo Code the true window of the model and, for every model above 256,000 tokens, a smaller limit to work with.

Some providers charge more for the whole request once it passes a size: Grok above 200,000 tokens, for example. The working window of such a model ends 20,000 tokens before that size, so that a long session does not slide into the higher price.

### The numbers of other models

Synaplan sends up to three numbers for a model: `context` (the full window), `input` (the working window, where it is smaller) and `output` (the longest answer). Kilo Code condenses

- **with a working window:** 20,000 tokens before its end, so that the summary still fits,
- **without one:** when only the length of an answer is left free, 32,000 tokens at most.

| Model | Full window | Working window | Condensed at |
| ----- | ----------- | -------------- | ------------ |
| GLM 5.3, GLM 5.3 Flash (TensorX) | 1,048,576 | 256,000 | 236,000 |
| Claude Opus 5.6, Gemini 4 Carbon | 1,000,000 and more | 256,000 | 236,000 |
| GPT-6.2 Sol | 1,050,000 | 252,000 | 232,000 |
| GLM 5.3 (Scaleway) | 262,144 | 245,760 | 229,376 |
| GLM 5.3 (TrustedTokens) | 230,000 | the full window | 198,000 |
| Grok 4.7 | 500,000 | 180,000 | 160,000 |
| gpt-oss-120b (Groq) | 131,072 | the full window | 114,688 |

GLM 5.3 (Scaleway) writes answers of 16,384 tokens at most, so Kilo Code keeps only that much free. The table shows Synaplan's model catalog on 1 January 2027. The numbers that hold for you are on the page **Apps → Kilo Code** and in `kilo models synaplan --verbose`.

### Condensing

When the conversation reaches the limit, Kilo Code **condenses** it: the model of the session writes a summary with the goal, your constraints, the decisions, the state of the work and the files that matter. The summary replaces the older part. The last two turns stay word for word, up to 15,000 tokens. The session then goes on by itself, also in the middle of a task, and the next summary updates the first one.

To watch it, we set the working window of GLM 5.3 Flash to 45,000 tokens, so that it is condensed at 25,000. The conversation grew from 16,634 to 22,650 and 28,697 tokens. Kilo Code condensed it, went on with 23,329 tokens without a question, condensed once more, and finished the task.

- `/compact` condenses now. Do it when one part of the work is done and the next one begins.
- Details that are not in the summary are gone for the model, though not from your files. The agent reads a file again when it needs it.
- What must not get lost belongs in `AGENTS.md` or in a file with the plan. Kilo Code sends `AGENTS.md` with every step, also after condensing.
- A new task is better off in a **new session** (`/new`) than at the end of a long one: it starts at 15,000 tokens instead of 200,000.
- A model whose window Kilo Code does not know is never condensed. The session then ends with an error of the provider. Synaplan therefore offers Kilo Code only models whose window it knows, of at least 32,000 tokens.

### Change the limits

All of this goes into `~/.config/kilo/kilo.jsonc`, or into `kilo.jsonc` in a project. Your own file wins over what Synaplan sends. This one gives GLM 5.3 twice the working window:

```jsonc
{
  "provider": {
    "synaplan": {
      "models": {
        "z-ai/glm-5.3": { "limit": { "context": 1048576, "input": 500000, "output": 64000 } }
      }
    }
  }
}
```

| Setting | What it does | Without it |
| ------- | ------------ | ---------- |
| `limit.input` of a model | The working window | What Synaplan sends |
| `compaction.threshold_percent` | Condenses earlier, at this percentage of the **full** window. Kilo Code checks it when you send an instruction, not between the steps | Off |
| `compaction.reserved` | Tokens kept free at the end of the working window | 20,000 |
| `compaction.tail_turns` | How many of the last turns stay word for word | 2 |
| `compaction.preserve_recent_tokens` | How many tokens those turns may have | A quarter of the usable window, 15,000 at most |
| `compaction.prune` | `true` also removes the output of older tool calls between two summaries and keeps the latest 40,000 tokens of it. This saves room, but the cache is lost from that point on | Only after condensing and for very large requests |
| `compaction.auto` | `false` switches condensing off. A long session then ends with an error | On |
| `agent.compaction.model` | Another model writes the summary. Its window has to hold the whole conversation | The model of the session |

### The cache

The provider keeps the beginning of the conversation in a cache, and reading it from there costs a fraction of the normal price, a quarter with GLM 5.3. Each step adds to the end and leaves the beginning as it was, so almost the whole request comes from the cache. In the example with ten steps, 97% of all input did.

Synaplan passes the conversation on unchanged, so it finds its cache, reports the cached tokens to Kilo Code, and charges them at the cached price. Three things make a step expensive again: another model in the middle of a session, condensing, and a long break, after which the provider has dropped the cache.

## What it costs

A step costs its new input, plus its cached input, plus its answer. Kilo Code shows tokens and cost in the session, at the prices your Synaplan charged when it started, and `kilo stats` adds them up. What counts against your budget is Synaplan's own record: **Account → Usage** breaks it down by channel.

For GLM 5.3 on TensorX both show the same. They can differ in three cases:

- Some models, such as GPT-6, charge extra for writing to their cache, and Kilo Code is not told how many tokens that were.
- OpenRouter names the amount of each request itself, and Synaplan records that amount.
- Where a provider charges more above a size, Kilo Code knows only the normal price. The working window ends before that size, so this takes a single step that adds more than 40,000 tokens at once, or a limit you raised yourself.

The example with ten steps, between 15,000 and 17,000 tokens each, came to US$0.08 (measured on 31 December 2026 at the list prices of GLM 5.3 on TensorX: US$1.75 for a million input tokens, US$0.4375 cached, US$4.50 for output).

To spend less: one session for one task, `/compact` between parts, names of files in your instruction so the agent does not have to search, and [a smaller model](#which-model-for-what) for simple work.

## Limits

| Limit | What happens |
| ----- | ------------ |
| **Budget** of the account used up | The request is refused with a message that says so. Kilo Code stops; the session is kept. |
| **Messages per hour** of the plan | Each instruction counts as one message. So does the title Kilo Code asks for in a new session, and each time it condenses one. The steps in which it only returns the result of a tool do not count, as long as the budget of the account holds them. A result that comes back more than a day after the model asked for it, or for the seventh time, counts. On an account without a budget, and on a model that costs nothing, every step counts. |
| **Provider busy** or too many requests | Kilo Code waits and tries again by itself, up to five times. |
| **Long thinking** | A hard question can take the model a minute before the first word. Synaplan sends a sign of life every 10 seconds, so no proxy in between gives up. Kilo Code itself waits five minutes for an answer to begin. |
| **API keys** per account | 50 active keys. Each `kilo auth login` creates one. |

## Your sessions in Synaplan

Each Kilo Code session is kept as one chat, "Kilo Code · …", with your instructions and what the model says as soon as it answered, and a short summary at the end. Tool calls and their output are not written to it, so the files the agent reads and writes and the commands it runs stay out. The model of the session writes the summary, with its first answer and again after five more, or with the next one once two minutes have passed. With GLM 5.3 a summary costs less than a US cent, on your account. When you change the model during a session, each model sums up only what it was asked itself. Deleting the chat does not touch the session on your computer. An administrator can switch these chats off (`SESSION_SUMMARY_ENABLED`, [settings](CONFIGURATION.md#messages-gateway-messages_gateway)).

So what you type and what the model answers goes to the provider of the model you chose. There is one exception: the search in Synaplan finds these chats like any other. For that, the title and the start of your first three instructions go to the search model of the installation, which can be at another provider. When an administrator has switched the chats off, that does not happen either.

## Disconnect a computer

Delete its key under **Apps → API & developers**. It is named "Kilo Code / OpenCode" with the date of the login, and it stops working at once. `kilo auth logout` removes it from the computer.

The key runs chat models at the cost of your account and does nothing else: it reaches no chats, files, assistants or connected services.

Kilo Code keeps the key unencrypted in `~/.local/share/kilo/auth.json`, a file only your user can read. Do not copy that folder to another computer or into a container image: log in there instead.

## For operators

Nothing has to be switched on. Kilo Code uses the [OpenAI-compatible API](OPENAI_COMPATIBLE_API.md), which is always there; the switch of the Messages gateway is for Claude Code.

**GLM 5.3 as the coding model** needs a TensorX key: `TENSORX_API_KEY`, or the page **AI infrastructure** in the admin area ([provider keys](CONFIGURATION.md#ai-providers)). Without one, a session starts with the person's default chat model, or else with the best model marked for code. To choose another one for everybody:

```dotenv
CONFIG_MESSAGES_GATEWAY_CODING_MODEL=z-ai/glm-5.4
```

The value is a model id as `GET /v1/models` lists it. A model the person's plan or group does not allow is skipped.

**Which models Kilo Code gets.** All of these hold:

- The model is active, and the plan and the group of the person allow it.
- It can call tools, on this provider and in this catalog row.
- Its context window is in the catalog and has at least 32,000 tokens.
- Its provider has a working key.
- Claude models only when `FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY` is on, as for Claude Code.

**Addresses.** `kilo auth login` takes the public address of the backend (`APP_URL`). The reverse proxy has to pass `/.well-known/opencode`, `/oauth/cli/*` and `/v1/*` to it; the proxy inside the Synaplan image does. The page the person opens is on `FRONTEND_URL`. Do not buffer `/v1/chat/completions` and give it a read timeout of at least 60 seconds.

Name that proxy in `SYMFONY_TRUSTED_PROXIES` ([Behind a reverse proxy](CONFIGURATION_SELFHOST.md#behind-a-reverse-proxy)). Without it every visitor has the address of the proxy. Synaplan then says at each login that it cannot tell whether the terminal is in the same network as the browser, and all people share one limit of 60 logins an hour. The same note appears when people open Synaplan at a private address without a proxy, because Docker may hide the real one.

**Provider limits are shared.** All people on your provider key share its limits. TensorX allows 60 requests and 2,000,000 tokens per minute for each key by default. A step is one request, so a handful of people coding at the same time reach that. Ask the provider for more before you roll it out to a larger team.

## The connection in detail

| Request | Who asks | Answer |
| ------- | -------- | ------ |
| `GET /.well-known/opencode` | Kilo Code, at login and at every start | The login command with a new code, and where the configuration is |
| `GET /oauth/cli/{code}` | Your browser | Sends you to the page with **Allow** and **Deny** |
| `POST /oauth/cli/{code}` | `curl`, started by Kilo Code | `429` while you decide, then the API key, once |
| `GET /v1/coding/config` | Kilo Code, at every start | Provider, models, limits and prices for this account |
| `POST /v1/chat/completions` | Kilo Code, once per step | The answer of the model |

- The address holds a code of 12 characters, made up on the server for each login. The command also holds a secret (`wait=…`), and only a request with it gets the key. So the address alone, from a browser history or a log, is worth nothing. The whole command is: do not show it to others while a login is open. On a shared computer other people can see running commands. So `curl` is given a proof with the first answer that stays in its memory, and from then on only that `curl` is answered. When a second program asks with the same command, the login ends and neither gets a key.
- Nothing is handed out without the click on **Allow**. Each login is decided once and hands out one key. It lapses 10 minutes after the command started. If the terminal stops asking before that, for example because you closed it, the login can no longer be allowed.
- **Only allow a login you started yourself.** Whoever holds the terminal gets a key for your account. The page warns when the terminal is in another network than your browser, which is normal on a remote computer, and when Synaplan cannot tell. If the terminal moves to another network while the page is open, the page tells you before it allows anything. Once you allowed it, a question from a network the page did not tell you about gets no key.
- The models are loaded at every start. A new model, a new price or a change in your plan reaches Kilo Code without a new login.
- Your own `kilo.jsonc` is merged on top, so you can add providers, choose another `model`, or change a limit.

By hand, for a server without a browser or for CI, create a key and write the provider yourself:

```jsonc
// kilo.jsonc
{
  "$schema": "https://app.kilo.ai/config.json",
  "model": "synaplan/z-ai/glm-5.3",
  "provider": {
    "synaplan": {
      "npm": "@ai-sdk/openai-compatible",
      "name": "Synaplan",
      "options": {
        "baseURL": "https://your-synaplan-host/v1",
        "apiKey": "{env:SYNAPLAN_API_KEY}"
      },
      "models": {
        "z-ai/glm-5.3": {
          "name": "GLM 5.3",
          "tool_call": true,
          "limit": { "context": 1048576, "input": 256000, "output": 64000 }
        }
      }
    }
  }
}
```

```bash
SYNAPLAN_API_KEY=sk_… kilo run "Update the changelog for the last release"
```

`kilo run` works without a person in front of it. It refuses what it would have to ask for, unless you add `--auto`.

## When something does not work

| What you see | What to do |
| ------------ | ---------- |
| `Failed` right after the command | The login was denied or ran out. Run it again. Check that `curl` is installed (it comes with Windows 10 and later, macOS and most Linux systems). |
| The page says the sign-in is no longer open | The terminal stopped, the code was used, or 10 minutes passed. Run the login again and open the new address. |
| The page asks for a plan | The plan of the account has no API access. |
| No Synaplan models in `/models` | Start Kilo Code again. If they are still missing, open **Apps → Kilo Code**: it says when no model qualifies. |
| `You need to sign in to use this model` | You chose a model of Kilo's own service with the same name. Open `/models`, type `synaplan` and choose the one under the heading **Synaplan**. |
| A session starts with another model than expected | Kilo Code remembers your last choice for each agent. [Which model a session uses](#which-model-a-session-uses) has the order. |
| VS Code still shows **Auto Free** or **No providers** | The extension has not read the login yet. Wait for its start, about 10 seconds, or type `/reload`. In a remote window, log in from the terminal of that window. |
| The context display stops at about 23% and falls back | This is [condensing](#read-the-display), at 236,000 of 1,048,576 tokens. |
| `401` | The key was deleted. Run the login again. |
| `403` with "not included in your plan" | Choose another model with `/models`, or change the plan. |
| `429` | The hourly messages, the budget, or the limit of the provider. The message says which. |
| The session ends with a message about the context length | The model was entered by hand without its context window. Add `limit` as shown under [With an API key](#with-an-api-key). |
| The agent goes in circles | Stop it (in the terminal with Escape, twice) and say what is wrong, or start a new session with what you learned. A long conversation makes a model less precise. |

## See also

- [Kilo Code documentation](https://kilo.ai/docs): agents, permissions, rules, MCP servers
- [OpenAI-Compatible API](OPENAI_COMPATIBLE_API.md): the interface behind this page, for every other tool
- [Claude Code with Synaplan](ANTHROPIC_COMPATIBLE_API.md)
- [Messages gateway settings](CONFIGURATION.md#messages-gateway-messages_gateway)
