> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations**  
> **Related:** [OpenAI-Compatible API (`/v1`)](OPENAI_COMPATIBLE_API.md) · [Anthropic-Compatible API (Claude Code)](ANTHROPIC_COMPATIBLE_API.md)

# Kilo Code with Synaplan

> **In this guide:** How to write code with [Kilo Code](https://kilo.ai) on the AI models of a Synaplan account: the three commands to start, how the agent works through a task, how it uses the context window and what a step costs, the limits that apply, and what an operator sets up.

Kilo Code is an open-source coding agent for the terminal, VS Code and JetBrains. It reads and changes the files of a project on your computer. Synaplan supplies the AI model, keeps the account and its budget, and records the usage. The first choice for coding is **GLM 5.3**, served by TensorX.

## Start coding

You need a Synaplan account that may use API keys (a paid plan on an installation that sells plans) and [Node.js](https://nodejs.org).

```bash
npm install -g @kilocode/cli                    # 1. install Kilo Code
kilo auth login https://your-synaplan-host      # 2. connect it to your account
cd your-project && kilo                         # 3. start coding
```

Step 2 prints an address. Open it, check that the code on the page is the code at the end of the address, and press **Allow**. The terminal goes on by itself. There is no key to copy and no file to edit: Kilo Code now has every coding model of your account, with its context window, output limit and price, and starts with GLM 5.3.

Then type what you want, for example:

> The test suite fails. Find the reason, fix the code, then add a function `discount(items, percent)` with tests, and run the tests.

The page **Apps → Kilo Code** in Synaplan shows the same three commands with the address of your installation filled in, and the list of models.

### VS Code and JetBrains

Install the Kilo Code extension and run step 2 in a terminal once. The extension reads the same connection as the command line. Restart the editor if it was open.

Without a terminal, enter the connection by hand: **Settings → Providers → Custom provider** in Kilo Code. The page **Apps → Kilo Code** lists the values to copy, and the key comes from **Apps → API & developers**. Enter the context window yourself: the form does not read it from Synaplan, and [without it a long session is never condensed](#condensing).

### OpenCode

Kilo Code is built on [OpenCode](https://opencode.ai), which connects the same way:

```bash
opencode auth login https://your-synaplan-host
```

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

- **Permissions.** Kilo Code reads and edits files inside the project, and asks before it runs a command that is not on its list of safe ones, leaves the project folder, or reads a `.env` file. In JetBrains it also asks before an edit. `kilo --auto` approves everything that is not forbidden: use it in a container or on a machine that can be thrown away, because the agent then also installs packages on its own, as in steps 5 to 8 above.
- **The loop guard.** When the model makes the same tool call with the same input three times in a row, Kilo Code stops and asks you.
- **Agents.** `code` does the work. `plan` designs without changing code, `ask` answers questions, `debug` looks for the cause of a fault. Switch with the Tab key. For a larger change, start with `plan` and hand the plan to `code`.
- **Long tool output** is cut at 2,000 lines or 50 KB, so one noisy command does not fill the conversation.
- **Project rules.** Write down how the project is built and tested in an `AGENTS.md` file in its root. Kilo Code sends it with every step, which saves the steps the agent would need to find out. Keep it short for the same reason.
- **Side jobs.** Kilo Code gives small jobs, such as the title of a new session, to a second, cheaper model. Synaplan names the cheapest one at the provider of the default model: with GLM 5.3 that is GLM 5.3 Flash, also on TensorX. Kilo Code keeps it when you choose another model with `/models`, so your first instruction still reaches that provider. To change it, set `"small_model": "synaplan/<model id>"` in `~/.config/kilo/kilo.jsonc`.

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

A new session starts at about 15,000 tokens: that is Kilo Code's own instructions and tool list. The rest of the window is for your project. As an orientation, 1,000 lines of code are 10,000 to 12,000 tokens.

### Why 256,000 and not a million

Because every step sends the whole conversation again, its size decides what a step costs and how long it takes. With GLM 5.3 a step at 236,000 tokens costs about US$0.10 when the provider has the conversation in its cache, and at a full million about US$0.46. A task has tens of steps. So Synaplan tells Kilo Code the true window of the model and, for every model above 256,000 tokens, a smaller limit to work with. A model with a smaller window keeps its own.

Some providers charge more for the whole request once it passes a size: Grok above 200,000 tokens, for example. The working window of such a model ends at that size, so a long session does not slide into the higher price.

You can raise or lower it for yourself in `~/.config/kilo/kilo.jsonc`. Your own file wins over what Synaplan sends:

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

### Condensing

When the conversation reaches the limit, Kilo Code **condenses** it: the model writes a summary with the goal, your constraints, the decisions, the state of the work and the files that matter. The summary replaces the older part. The last turns stay word for word, up to 15,000 tokens. The session then goes on, and the next summary updates the first one.

- It condenses 20,000 tokens before the limit, so that the summary itself still fits. For a model with one window for input and output, it keeps the length of an answer free instead (up to 32,000 tokens).
- `/compact` condenses now. Do it when one part of the work is done and the next one begins.
- Details that are not in the summary are gone for the model, though not from your files. The agent reads a file again when it needs it.
- A new task is better off in a **new session** (`/new`) than at the end of a long one: it starts at 15,000 tokens instead of 200,000.
- A model whose window Kilo Code does not know is never condensed. The session then ends with an error of the provider. Synaplan therefore offers Kilo Code only models whose window it knows, of at least 32,000 tokens.

### The cache

The provider keeps the beginning of the conversation in a cache, and reading it from there costs a fraction of the normal price, a quarter with GLM 5.3. Each step adds to the end and leaves the beginning as it was, so almost the whole request comes from the cache. In the example above, 97% of all input did.

Synaplan passes the conversation on unchanged, so it finds its cache, reports the cached tokens to Kilo Code, and charges them at the cached price. Two things make a step expensive again: another model in the middle of a session, and a long break, after which the provider has dropped the cache.

## What it costs

A step costs its new input, plus its cached input, plus its answer. Kilo Code shows tokens and cost in the session, at the prices your Synaplan charged when it started, and `kilo stats` adds them up. What counts against your budget is Synaplan's own record: **Account → Usage** breaks it down by channel.

For GLM 5.3 on TensorX both show the same. They can differ in two cases. Some models, such as GPT-6, charge extra for writing to their cache, and Kilo Code is not told how many tokens that were. OpenRouter names the amount of each request itself, and Synaplan records that amount.

The example above, with ten steps between 15,000 and 17,000 tokens, came to US$0.08 (measured on 31 December 2026 at the list prices of GLM 5.3 on TensorX: US$1.75 for a million input tokens, US$0.4375 cached, US$4.50 for output).

To spend less: one session for one task, `/compact` between parts, names of files in your instruction so the agent does not have to search, and a smaller model for simple work (`/models`).

## Limits

| Limit | What happens |
| ----- | ------------ |
| **Budget** of the account used up | The request is refused with a message that says so. Kilo Code stops; the session is kept. |
| **Messages per hour** of the plan | Each instruction counts as one message. So does the title Kilo Code asks for in a new session, and each time it condenses one. The steps in which it only returns the result of a tool do not count, as long as the budget of the account holds them. On an account without a budget, and on a model that costs nothing, every step counts. |
| **Provider busy** or too many requests | Kilo Code waits and tries again by itself, up to five times. |
| **Long thinking** | A hard question can take the model a minute before the first word. Synaplan sends a sign of life every 10 seconds, so no proxy in between gives up. Kilo Code itself waits five minutes for an answer to begin. |
| **API keys** per account | 50 active keys. Each `kilo auth login` creates one. |

## Your sessions in Synaplan

Each Kilo Code session is kept as one chat, "Kilo Code · …", with your instructions, what the model says, and a short summary. Tool calls and their output are not written to it, so the files the agent reads and writes and the commands it runs stay out. The model that sums up documents on your account writes the summary, which can be another one than the one you code with. Deleting the chat does not touch the session on your computer. An administrator can switch these chats off (`SESSION_SUMMARY_ENABLED`, [settings](CONFIGURATION.md#messages-gateway-messages_gateway)).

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

**Provider limits are shared.** All people on your provider key share its limits. TensorX allows 60 requests and 2,000,000 tokens per minute for each key by default. A step is one request, so a handful of people coding at the same time reach that. Ask the provider for more before you roll it out to a larger team.

## The connection in detail

| Request | Who asks | Answer |
| ------- | -------- | ------ |
| `GET /.well-known/opencode` | Kilo Code, at login and at every start | The login command with a new code, and where the configuration is |
| `GET /oauth/cli/{code}` | Your browser | Sends you to the page with **Allow** and **Deny** |
| `POST /oauth/cli/{code}` | `curl`, started by Kilo Code | `429` while you decide, then the API key, once |
| `GET /v1/coding/config` | Kilo Code, at every start | Provider, models, limits and prices for this account |
| `POST /v1/chat/completions` | Kilo Code, once per step | The answer of the model |

- The address holds a code of 12 characters, made up on the server for each login. The command also holds a secret (`wait=…`), and only a request with it gets the key. So the address alone, from a browser history or a log, is worth nothing. The whole command is: do not show it to others while a login is open. On a computer you share, other users may be able to see running commands, this one included.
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
| `401` | The key was deleted. Run the login again. |
| `403` with "not included in your plan" | Choose another model with `/models`, or change the plan. |
| `429` | The hourly messages, the budget, or the limit of the provider. The message says which. |
| The session ends with a message about the context length | The model was entered by hand without its context window. Add `limit` as above. |
| The agent goes in circles | Stop it with Escape and say what is wrong, or start a new session with what you learned. A long conversation makes a model less precise. |

## See also

- [Kilo Code documentation](https://kilo.ai/docs): agents, permissions, rules, MCP servers
- [OpenAI-Compatible API](OPENAI_COMPATIBLE_API.md): the interface behind this page, for every other tool
- [Claude Code with Synaplan](ANTHROPIC_COMPATIBLE_API.md)
- [Messages gateway settings](CONFIGURATION.md#messages-gateway-messages_gateway)
