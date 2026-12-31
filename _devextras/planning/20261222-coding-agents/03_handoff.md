# Coding agents — handoff

For the next agent. Read this, then the plan's "Words", sections 0 to 2
and 5, then the card of the step you are asked to do.

The owner asked on 2026-12-31 to save the Kilo walk so another agent can
finish the work. This pull request is that record. It changes no product
code.

## Where things stand

- CA1 is merged. The gateway's 18 settings can be set from the
  environment.
- CA2 is **in progress**. Kilo Code was walked on macOS. Claude Code,
  Grok Build and OpenCode were not. Findings §11 is the Kilo record.
- CA3 to CA7 have not started. CA3 still needs CA2 done, including the
  three other clients.
- D14 and D15 are still open.

Do not mark CA2 done until `STATUS.md` has the four-by-seven table with
client versions, Q1–Q9 are answered, and every contradicted sentence in
`01_findings.md` is corrected.

## What the Kilo walk already knows

Use these; do not rediscover them unless a newer client disagrees.

1. **Default route for Kilo: OpenAI Chat Completions.** Base URL
   `http://<host>/v1`, npm `@ai-sdk/openai-compatible`. This route does
   not need `MESSAGES_GATEWAY.ENABLED`. The working block is findings
   §11.1.
2. **Messages route works too**, with `"npm": "@ai-sdk/anthropic"` and
   the same `/v1` base URL. It needs Coding clients on **and** a provider
   key (the person's own, or Allow the server key).
3. **The setup block must carry the window.** Desktop will not save a
   custom model without Context. `GET /v1/models` does not send it.
4. **Kilo names itself:** User-Agent `Kilo-Code/…`, `x-title: Kilo Code`,
   `x-session-id`. CA3 can use those. Chat Completions currently ignores
   the session header and titles the chat "API client (OpenAI-compatible)".
   Messages titles it "Claude Code".
5. **The two routes do not share a credential rule** (F17). Say so on
   the setup page until the product makes them the same.
6. **The session log is still excerpts.** The coding chat kept the first
   tool call and dropped the edit and the command.

## What CA2 still has to do

Follow the CA2 card in `02_steps.md`. For Kilo, finish MCP, pin (Q3),
telemetry, an image, a cancelled turn, Desktop GUI, the VS Code
extension, and Linux. Then walk Claude Code, Grok Build and OpenCode the
same seven points. Answer Q1–Q9.

A Grok Build sign-in is still needed for that client. A provider key on
the dev stack is already enough for Kilo, as the walk showed.

Defects the walk finds are written down. They get their own pull
request. CA2 itself is docs: `STATUS.md` and `01_findings.md`.

## After CA2

One step, one branch, one pull request, in this order unless the owner
says otherwise:

| Step | Does |
| ---- | ---- |
| CA3 | Name each client from the request. Setup block per client, including Kilo's JSON and the window |
| CA4 | `GET /v1/models` gains `display_name`, `context_window`, `max_output`. Prefer chat models a coding client can use |
| CA5 | Policy file download, no key in the file |
| CA6 | Full session log, schema, masking, notice |
| CA7 | Docs a stranger can follow, and the walk before a release |

Start a session with the prompt in the plan's §9.

## Local leftovers from the walk

The walk turned Coding clients and Allow the server key on in the
**dev** database, and wrote `~/.config/kilo/kilo.jsonc` on the machine
that ran it. Neither belongs in git. Do not copy a key into this folder.
