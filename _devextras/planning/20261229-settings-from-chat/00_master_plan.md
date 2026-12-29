# Settings from the chat

A person writes "Create a chat widget for my website" and gets a small card
in the chat: the values that will be saved, editable, with "Create widget"
and "Cancel". After the click the widget exists, the chat shows the embed
code and a link to its page. The same card changes a widget later, and the
same pattern then covers other settings.

Issue: [#3411](https://github.com/metadist/synaplan/issues/3411). This is a
plan. Nothing is built. On 2026-12-29 the owner asked for the plan, and
only the plan; every row in §0 is open.

Paths are relative to the repository root. Line numbers are from `main` at
`b2979ed64` (2026-12-29) and will drift.

## Start here

1. Read §0 and tick the decisions. SC1 needs D1–D3, D9 and D11. SC2 needs
   D8 and D12. SC4 needs D4.
2. SC0 needs no decision and changes no behaviour. It can start first.
3. The first thing a person can use is SC2 (create a widget). Everything
   after SC3 is a later choice.

## 0. Decisions for the owner

D1, D5, D6 and D7 answer the four open questions of the issue.

| # | Question | Proposal |
| - | -------- | -------- |
| D1 | Format of the inline form (issue, question 1) | The server builds the form, the model does not. A settings tool answers a call with a list of fields from a fixed set: text, URL, select, colour, on/off, list of domains. Each field has a label key, the current value and whether it is required. The model only passes the values it understood from the chat, as a first fill. No HTML and no description of components comes from the model. |
| D2 | One card, or a form followed by a confirmation card? | One card. It shows the fields of the area's list, editable, with "Create widget" and "Cancel". When the sentence already gave everything, the card opens filled and one click confirms. A new item gets the standard values for everything the card does not show, and the card says so in a line (SC2). A change shows old → new for each changed field and writes nothing else. Nothing is written before the click. |
| D3 | Whose confirmation is it: the approval policy's, or the tool's own? | The tool's own, always. A settings change never runs on "Always allow", and it asks even when approvals are off for the account (F3). Where an operator blocks write tools, the settings tools are not offered. A settings tool writes nothing when the model calls it; the write is the person's confirm call (SC1). So the approval card, which never shows "Approve" for a destructive tool that is not from an MCP connection (F4), is not on the path, also not for a delete (SC4). |
| D4 | Deleting from the chat | Yes, as its own step (SC4), after create and change have been walked. Its card has a danger button and names the item and what goes with it. Deletes have a switch of their own, off by default. Until then the chat answers a delete request with the link to the page. |
| D5 | The same tools through the MCP server (issue, question 2) | Not in the first version. Today a key with full access or the `desktop:mcp` scope gets every public tool at once, and no scope picks single ones (F9). A key that may read chats over MCP would then also change settings. (A key that holds only a hub scope gets the hub's tools and none of these.) Later, behind an API key scope of its own and the client's own confirmation (SC8). The tools sit on the same services, so that step stays small. |
| D6 | Order of the areas (issue, question 3) | Widgets, then memories, then default models, then agents, then task prompts. The mail handler and API keys stay on their pages; the chat explains and links (D8). The order follows three things: the checks already live in a service, no secret is among the fields, and how often people ask. |
| D7 | WhatsApp, e-mail and live voice (issue, question 4) | No changes from these channels in the first version. Their turns never run the chat loop (F8), so the tools are not there. The answer says where the setting is and links to it. A "reply YES to confirm" flow is not planned. |
| D8 | Secrets | A field that holds a secret is never read to the model, never filled by it and never written to the trace. In the first version it cannot be set from the chat; the card links to the page. For widgets these are the two credential keys of the config, `slackWebhookUrl` and `externalApiToken` (`WidgetEditorConfig::SECRET_KEYS`). The address the token is sent to (`externalApiUrl`) is no secret, but it stays on the page too: a stored token is only safe together with its address. Later the mailbox password and API keys. |
| D9 | Trace ("who, what, when, from which chat") | One entry per change in the existing audit log (`BAUDITLOG`, no new table): the person, the kind and id of the item, the run and the chat, and the names of the fields that changed. No value, old or new: the audit log's rule is that a row never holds content (F10), and a first message or a memory is text the person wrote. Administrators read the entry on the audit tab, which learns the new action in SC2: a filter chip and a sentence with the item and the changed fields. The values stay with the person: the result card in their own chat shows old → new. The entry is kept as long as the audit log (365 days by default). Should administrators read the values too, that changes the audit log's rule, what an administrator may read of a person's items and what is kept for a year. It is then a decision of its own and not part of this plan. |
| D10 | Undo | The result line of a change has "Undo". It writes the old values back, as long as nobody changed the item in between. The old values come from the form the server stored for the run, in the person's own chat, not from the audit log (D9). A created widget is removed on its page, or by asking once SC4 is on. |
| D11 | Switches | A module `settings_chat`, off until the owner switches it on (SC5). Three settings in a new group `SETTINGS_CHAT`: `ENABLED`, `AREAS` (a list; default: every area that has shipped) and `DELETES` (default off). Each has its variable: `FEATURE_SETTINGS_CHAT_ENABLED`, `CONFIG_SETTINGS_CHAT_AREAS`, `FEATURE_SETTINGS_CHAT_DELETES`. The environment reads `CONFIG_*` only for the groups in `ConfigEnvOverride::OVERRIDABLE_GROUPS`, so SC1 adds `SETTINGS_CHAT` there, with a test in which the variable wins. Instance-wide; a switch per group is a later ask. |
| D12 | Who gets it, and for what | Every signed-in person, in their own chat, for the items they own. Not in incognito, guest or shared chats, not for a widget's visitors, not in agent or saved-task turns: the loop already withholds account tools there (F8). A widget somebody shared with the person is changed on its page in the first version. |
| D13 | Does this wait for MCP views (row 51)? | No. Views render nothing yet and stay off until their own walk (F12). Synaplan's own settings get a native card. Views stay the way a connected service brings its own form. |

## 1. Findings

Severity: **H** high, **M** medium, **L** low. Everything here was read in
the code; nothing was run.

| # | Sev | Finding | Where |
| - | --- | ------- | ----- |
| F1 | H | The chat has no settings tool. The loop offers its own tool groups (files, sends, code, and the account group: mail search, folder fetch, `add_to_knowledge`, project plan). From the tool registry it takes only web search, web fetch, custom tools and MCP tools. A new registry source alone does not show up in a chat. | `backend/src/Service/Chat/Loop/ChatRunAccount.php:18`, `RegistryChatRunToolbox.php:247-258` |
| F2 | H | `ask_user` cannot carry a form. It takes 1 to 4 questions with up to 5 short options and free text. It has no typed field (URL, colour, on/off), no first fill, no required mark and no check. The answers reach the model as lines of text. | `backend/src/Service/Chat/Loop/ChatRunQuestions.php:41-80` |
| F3 | H | The approval gate alone cannot be the confirmation. With approvals off (`TOOLS.APPROVALS_ENABLED`; code default off, the seeder switches it on) the gate answers "run" for a write. "Always allow" skips the card for a write tool unless the tool is on the short ask-every-time list. The card's text shows at most six plain values and nothing nested. | `backend/src/Service/Tool/ToolExecutionGate.php:46-56,122-131`, `ToolsConfig.php:42`, `Source/ChatRunSendToolSource.php:24`, `ApprovalArgsRedactor.php:125-146` |
| F4 | M | A delete cannot be approved today. The default policy blocks destructive tools, and the approval card hides "Approve" for a destructive tool that is not from an MCP connection. | `backend/src/Service/Tool/ToolsConfig.php:112-127`, `frontend/src/components/chat/ApprovalCard.vue:70-74` |
| F5 | H | Part of what the widget page checks lives only in the controller: a name on create (`:205`), the owner or share check on change (`:392`) and delete (`:456`), the removal of shares before the widget (`:463`), and the agent a widget is bound to. A tool that called `WidgetService` directly would skip all of it. | `backend/src/Controller/WidgetController.php` |
| F6 | M | The service repairs a wrong value without saying so: an unknown position becomes "bottom-right", a missing key gets its default. A chat card would say "saved" for a value that was replaced. | `backend/src/Service/Widget/WidgetService.php:356-400` |
| F7 | M | A widget without a website answers on every site: an empty domain list means "allowed everywhere". The setup wizard asks for a name of two characters and a website, but only in the browser; the API takes a name alone. | `backend/src/Service/Widget/WidgetOriginValidator.php:40`, `WidgetDomainGuard.php:45`, `frontend/src/components/widgets/setup-wizard/WidgetSetupWizard.vue:244` |
| F8 | M | The loop, and with it every tool, runs only for a person's own web chat: one place sets the option the loop needs. Widget, agent, saved-task and "Continue" turns are excluded, and so is a model that cannot call tools. An incognito, guest or shared chat gets a fixed list of tools; a new account tool is not on it. Production still runs the loop for administrators only (roadmap row 46). | `backend/src/Service/Chat/Stream/ChatStreamOrchestrator.php:119`, `Loop/ChatLoopGate.php:39,132-149`, `Loop/ChatRunIncognitoTools.php:37-50` |
| F9 | M | The public MCP server has read tools and three that write (`synaplan_chat`, `memory_add`, `file_ingest`). No settings tool. A key gets them with full access or the `desktop:mcp` scope, and then all of them: no scope limits a key to some of the public tools. A key that reaches `/mcp` through `hub:read` or `hub:write` alone gets the hub's tools and none of the public ones. | `backend/src/Mcp/McpPublicTools.php:74-150`, `McpServerFactory.php:151-162`, `backend/src/Security/ApiKeyScope.php:715-731` |
| F10 | M | A tool run leaves an audit entry with the tool, the outcome, the duration, the request and the approval. It does not hold the values, before or after. The widget code writes no audit entry at all. Only administrators can read the audit log. Its tab has a text for each action it knows and one general sentence for the rest; it shows no values from an entry's detail. The log's rule is written down: "Rows never include content", and its API answers "metadata only — never content". | `backend/src/Service/Tool/Execution/ToolInvoker.php:214-247`, `backend/src/Service/Iam/AuditLogWriter.php`, `frontend/src/components/people/AuditTab.vue:114-200`, `docs/ADMIN.md` ("Audit"), `backend/src/Controller/AdminAuditController.php:48` |
| F11 | M | The other areas are not equally ready. Memories and default models have services (`UserMemoryService`, `ModelDefaultsService`). Agents have a service, with part of the checks in the controller. Task prompts are checked in `PromptController` only. The mail handler lives in its controller and takes a mailbox password. An API key is shown once, on its page. | `backend/src/Controller/PromptController.php`, `InboundEmailHandlerController.php`, `backend/src/Service/ApiKey/ManualApiKeyService.php` |
| F12 | L | MCP views (row 51) plan forms in a sandboxed frame, written as HTML by a connected server or by the model. The backend part is merged; nothing renders in the frontend yet, and the switch stays off until that plan's S4.7. | `_devextras/planning/20261202-mcp-tool-calls/` |
| F13 | L | The frontend has `Select.vue`, `Textarea.vue` and `Button.vue`, but no shared text field and no colour field; the wizard uses the browser's own colour input. | `frontend/src/components/`, `frontend/src/components/widgets/setup-wizard/StepAppearance.vue` |
| F14 | L | No plan limits how many widgets an account has, and no limit on creating them was found. So there is no plan rule to carry over for widgets. | `backend/src/Seed/RateLimitConfigSeeder.php` |
| F15 | L | The capability list the model reads does not say that a widget can be created, and a fact has no field for a link. | `backend/src/Service/SelfAware/CapabilityFact.php` |

### 1.1 What is already there (keep it)

- A run that waits for the person, without a deadline, and goes on after
  the answer: `ask_user`, its card, and `POST /api/v1/runs/{id}/answer`
  (`ChatRunQuestions`, `ChatRunAsking`, `RunQuestions.vue`,
  `AskUserCard.vue`). A person who types a message instead ends the wait,
  and the next turn is told what was open (`ChatRunMessageAnswer`).
- A pattern for a tool of the loop that writes to the account:
  `ChatRunKnowledge` (`add_to_knowledge`).
- A result line under the answer with "Undo": the project plan
  (`ChatRunProjectPlan.php:26`).
- The audit log with its writer, its admin tab and its clean-up
  (`BAUDITLOG`, `AuditLogWriter`, `app:iam:reap-audit`).
- Modules with a switch the environment can pin
  (`FeatureModuleInterface`, `FeatureFlagEnv`, `useModuleFeature`).
- The embed code and its copy button (`WidgetService::generateEmbedCode`,
  `EmbedCodeDialog.vue`).

## 2. How it works

```
person:  "Create a chat widget for example.com in blue"
model:   calls widget_save { name: "Support chat", website: "example.com", primaryColor: "#1d4ed8" }
server:  writes nothing. Builds the card from its own field list,
         fills it with the valid values and the defaults. The run waits.
person:  reads the card, edits, clicks "Create widget"
server:  checks every value and the person's right again, writes through
         the service the widget page uses, writes the audit entry
model:   is told "Created widget Support chat", writes one sentence
chat:    result line with the embed code, "Copy" and "Open widget"
```

The card (wireframe for the copy review, U1):

```
┌ Create a chat widget ────────────────────────────────┐
│ Name           [ Support chat                      ] │
│ Website        [ https://example.com               ] │
│                The widget answers only on this site. │
│ Colour         [■ #1d4ed8 ]                          │
│ Position       [ Bottom right                    ▾ ] │
│ First message  [ Hello! How can I help you today?  ] │
│                                                      │
│ Everything else starts with the standard values.     │
│ Nothing is created until you confirm.                │
│                       [ Cancel ]  [ Create widget ]  │
└──────────────────────────────────────────────────────┘

┌ Change widget "Support chat" ────────────────────────┐
│ Colour         #1d4ed8  →  [■ #16a34a ]              │
│                         [ Cancel ]  [ Save change ]  │
└──────────────────────────────────────────────────────┘

  Widget "Support chat" created.
  <script src="…"></script>                    [ Copy ]
  Paste it before </body> on example.com.  [ Open widget ]
```

What follows from this shape:

- **The model proposes, the click writes.** A page, a mail or a file the
  run has read can make the model call the tool with odd values. The
  worst case is a card the person cancels.
- **The values go from the browser to the server.** The model does not
  relay them, so it cannot change them on the way.
- **Labels, hints and buttons are i18n keys.** The model's text is only
  inside the fields, where the person reads and edits it.
- **One card for every area.** A new area adds a field list and a
  service call, no new component (U12).
- **The confirmation does not depend on the approval settings** (F3).

The tools the model gets for an area: `<area>_list` (read: names and the
plain values, no secret), `<area>_save` (create without an id, change with
one) and later `<area>_delete`. For widgets: `widget_list`, `widget_save`,
`widget_delete`. They are tools of the loop in a new group next to
`ChatRunAccount` (F1).

When the person has several widgets and the sentence does not say which,
the model asks with the existing `ask_user` card, with the widget names as
options.

## 3. Journeys

| # | Journey | Steps |
| - | ------- | ----- |
| J-SC-1 | Create a widget | New chat, "Create a chat widget for my website". The card opens with the name and website empty and the rest on defaults. Fill both, pick a colour, "Create widget". The result line shows the embed code; "Copy" copies it; "Open widget" opens the widget page with the same values. Reload the chat: the result line is still there. |
| J-SC-2 | Everything in one sentence | "Make me a widget called Shop for shop.example in green, bottom left". The card opens filled. One click creates it. |
| J-SC-3 | Change a widget | "Make my widget green". With one widget the card shows colour old → new; "Save change"; the page shows the new colour. "Undo" on the result line brings the old colour back. With two widgets the question card asks which one first. |
| J-SC-4 | Cancel, and a wrong value | Open the card, "Cancel": no widget exists, the answer says nothing was created. Open it again, enter "not a site" as the website, confirm: the field shows the error, nothing is created, the card stays open. |
| J-SC-5 | Only a question | "How do widgets work?" The answer explains. No card, no widget. |
| J-SC-6 | Delete (SC4) | "Delete the widget Shop". The card names the widget, the site it stops answering on and what goes with it. "Delete widget" removes it; the page no longer lists it. With deletes off, the answer links to the page. |
| J-SC-7 | Not allowed here | In an incognito chat, in a shared chat and with the module off, "Create a chat widget" gets an answer that says where widgets are created, with the link. No card. |
| J-SC-8 | Other channel | The same sentence by WhatsApp or e-mail gets the same kind of answer as J-SC-7. Nothing changes. |

A walk is a dated entry in `STATUS.md`.

## 4. Steps

| Step | Title | Findings | Needs | Class |
| ---- | ----- | -------- | ----- | ----- |
| SC0 | Widget writes behind one door | F5, F6, F7 | — | backend-only |
| SC1 | A run can wait for a form | F2, F3, F10 | D1, D2, D3, D9, D11 | backend-only |
| SC2 | Create a widget from the chat | F1, F7, F10, F13, F15 | SC0, SC1, D8, D9, D12 | ota-candidate |
| SC3 | Change a widget from the chat | F1 | SC2, D10 | ota-candidate |
| SC4 | Delete a widget from the chat | F4 | SC3, D4 | ota-candidate |
| SC5 | On for everyone | F8 | SC3 walked, the owner's word | backend-only, migration |
| SC6 | Memories, then default models | F11 | SC3, D6 | ota-candidate, one pull request per area |
| SC7 | Agents, then task prompts | F11 | SC6, row 52 S2, a prompt service | ota-candidate |
| SC8 | The tools through the MCP server | F9 | D5, an API key scope | parked |
| SC9 | Secret fields | — | D8, its own design | parked |

### SC0 Widget writes behind one door

Goal: the widget page and a later tool call the same three methods, and
nothing a person can do changes.

- A service takes over what only the controller does today (F5): create
  with a name, change and delete with the check that the person may, the
  removal of shares before the widget, the agent binding.
  `WidgetController::create`, `update` and `delete` call it and shrink.
- A check of single values that says what is wrong instead of repairing
  it (F6): name, website, colour, position, first message. It is a new
  method next to `sanitizeConfig()`, and only the card's confirm (SC1)
  will call it. `sanitizeConfig()` stays as it is: the page still saves a
  config with an unknown position as "bottom-right" and a wrong colour as
  the default. A test pins that.
- The website rule is written down in one place (F7): what a missing
  website means, and how a host is read from an address.
- Tests: one per rule on the service; the controller and route access
  tests stay as they are and stay green.

### SC1 A run can wait for a form

Goal: the loop can stop for a form and go on after it, and no area uses it
yet.

- A second kind of wait next to the questions: the form (title key, the
  fields with type, label key, value, required, limits, options; the kind
  of action: create, change, delete). The fields come from the server.
- Two calls for the person who owns the run: confirm with the values, and
  cancel. Complete OpenAPI annotations, then `make -C frontend
  generate-schemas`. A new route with a path variable gets its probe as
  another account.
- A settings tool call writes nothing: it builds the form and the run
  waits. So the approval gate sees a call that reads, and neither "Always
  allow" nor the policy for destructive tools decides about the write
  (F3, F4). The tool group itself offers nothing where write tools are
  blocked for the account (D3).
- The write is the confirm call. It takes the item and the kind of action
  from the form the server stored for this run, never from the request.
  A run without an open form has nothing to confirm.
- Confirm checks every value again and the person's right again, then
  calls the area's service. Field errors go back to the card and the run
  keeps waiting. A second confirm of the same form does nothing (settle
  once; the precedent is `ChatRunApprovals::alreadyRan`).
- When the item changed after the card was built, confirm refuses and the
  card is built again with a line that says so.
- A person who types a message instead ends the wait and nothing is
  written, as for questions.
- The audit entry (D9): action, kind and id of the item, run and chat,
  and the names of the changed fields. It holds no value, old or new, so
  the log stays free of content. A test writes a change with a marker
  text in a field and finds the marker nowhere in the entry. The name of
  a field marked secret may appear; its value never does. The audit tab
  draws the entry from SC2 on; until then no real area writes one.
- The old values the card showed stay in the form stored with the run.
  The result card and "Undo" (D10) read them there. A run row outlives
  its chat today; this step says what happens to a stored form when its
  chat is deleted, and tests it.
- The module `settings_chat` with the three settings of D11, their
  variables, the group `SETTINGS_CHAT` in
  `ConfigEnvOverride::OVERRIDABLE_GROUPS` (without it
  `CONFIG_SETTINGS_CHAT_AREAS` is ignored) with a test in which the
  variable wins over the stored list, the lines in
  `docs/CONFIGURATION.md`, the member probe in
  `AdminSwitchReachesMembersTest` for each on/off setting, and the note
  for the chart in the pull request (a new group).
- Tests with a fixture area: confirm writes once, cancel writes nothing,
  another account gets 404, module off gets 404, a wrong value comes back
  as a field error.

### SC2 Create a widget from the chat

Goal: J-SC-1, J-SC-2, J-SC-4, J-SC-5 and J-SC-7 pass.

**User flow.** Chat → card → result line → widget page
(`/channels/widgets/:widgetId`). The wireframe and the copy in §2 are
reviewed before the component is written.

- `widget_save` (create) in the new tool group. It is offered when the
  module and the area are on, the chat is the person's own, and write
  tools are not blocked for the account. Its description says: call it
  when the person asks to create or change a widget; answer a question
  about widgets in text.
- The create card: name and website required (F7), colour, position,
  first message. For every other key `createWidget()` stores the default
  of a new widget (`sanitizeConfig()`: icon and icon colour, theme,
  message and upload limits, handoff), as it does for a widget created
  through the API with these five values. The card shows them as one
  line, "Everything else starts with the standard values", and they are
  edited on the page, with the widget's prompt and the wizard's
  interview, custom fields and the crawl. A test compares the stored
  config with the one the page's create call stores for the same input.
- The audit tab learns the action (D9, F10): its entry in the tab's
  action list, a sentence that names the item and the fields that
  changed, the texts in all five locales, and a Vitest case. Without it
  the tab shows the bare action name. It shows no value: the entry has
  none.
- The card component, built from the house inputs: a text field, a URL
  field, `Select.vue`, a colour field, an on/off field, a domain list
  (F13). Each stays under 300 lines. Keyboard: tab order top to bottom,
  Enter confirms, Escape does not cancel.
- The result line under the answer: the embed code with "Copy" and "Open
  widget". The code block comes out of `EmbedCodeDialog.vue` into one
  component both use.
- A client that cannot draw the card must not get one. The turn says
  whether the client can; without it the tool is not offered (an app
  that still runs an older bundle).
- A fact for the capability list (F15): settings from the chat, with its
  state from the module, so the model does not promise it where it is
  off.
- Copy in all five locales, in the namespace that owns the run cards.
- Tests: tool and form unit tests; a Vitest file per component; an E2E
  spec in which the dev model calls the tool from a marker in the
  message (as `TestMcpLoopCalls` does for a connection's tool), the form
  is filled in the browser, and the widget is then found on its page.
- UX exit (`docs/UX_CONTRACT.md` §6): J-SC-1, J-SC-2, J-SC-4, J-SC-5,
  J-SC-7 walked in the browser (U10); the result line and the widget page
  are found again after a reload (U2); the card says what happens for a
  widget, in all five locales (U3); cancelled, error and flag-off states
  (U5, U8, U11); dark, V2 and 320 px (U9).

### SC3 Change a widget from the chat

Goal: J-SC-3 passes.

- `widget_list` (read): id, name, website, colour, position, status. No
  secret field (D8).
- `widget_save` with an id builds the change card: only the fields the
  model named, each with old → new. Confirm writes only those fields.
- "Undo" on the result line (D10), through the same service and with its
  own audit entry. It takes the old values from the form stored with the
  run.
- Tests: change writes one field and leaves the others; undo after a
  change in between is refused with a sentence; a widget of another
  account is not listed and not changed.
- UX exit as in SC2, for J-SC-3.

### SC4 Delete a widget from the chat

Goal: J-SC-6 passes.

- Read what goes with a widget before writing the card's copy: visitor
  chats, shares, uploaded icon, the embed on the site.
  `WidgetService::deleteWidget` removes the row; what the database
  removes with it is part of this step.
- `widget_delete` is offered only with `SETTINGS_CHAT.DELETES` on. Its
  card has no editable field, a danger button, and the widget's name in
  the button's sentence.
- The delete does not pass the approval card, which hides "Approve" for
  a destructive tool that is not from an MCP connection (F4). As for every settings tool
  (SC1), the model's call to `widget_delete` only builds the form, and
  the delete is the confirm call for a form of the kind delete. Confirm
  checks the module, `SETTINGS_CHAT.DELETES` and the person's right
  again, and takes the widget from the stored form.
- The default policy for destructive tools stays as it is for every
  other tool. Tests: with deletes off the tool is not offered and a
  confirm for a delete form is refused; a confirm without an open delete
  form of that run deletes nothing; a destructive tool of another group
  is still blocked.
- UX exit as in SC2, for J-SC-6.

### SC5 On for everyone

Goal: an install that never touched the switch has the feature.

- Only on the owner's word, after SC2 and SC3 have been walked on the
  staging box.
- A migration (raw idempotent SQL) switches `SETTINGS_CHAT.ENABLED` on
  where no operator has set it. A stored choice and the variable stay.
- Cases for the tool-choice eval of row 55: "how do widgets work" calls
  nothing; "create a widget" calls `widget_save`; "what colour is my
  widget" calls `widget_list`.
- J-SC-8 walked once by e-mail.

### SC6 and SC7 More areas

Each area is one pull request: a field list, the service calls, the copy,
its journeys. Before the third area, measure with row 55's eval whether
the longer tool list hurts tool choice. If it does, the areas share one
`change_settings` tool with the area as an argument.

- **Memories.** Add, correct and delete a memory. The chat already saves
  memories by itself; this adds the person's direct word. It must fit
  what #3527 decided about changed and deleted memories.
- **Default models.** "Use the cheaper model for chat." Through
  `ModelDefaultsService`, so the plan's rules hold. "Reset to my plan's
  models" is one confirm.
- **Agents.** Waits for row 52 S2, which makes a complete agent draft
  from one sentence. The chat tool calls that draft; it does not get a
  second one.
- **Task prompts.** First a service that takes over the checks of
  `PromptController`. That is a refactor of its own.

### SC8 and SC9 Parked

- SC8: the MCP specification has a way for a server to ask the person for
  a few typed values through the client (elicitation). It was not read
  again for this plan. If it fits, the field set of D1 maps to it.
- SC9: a field the person types into and that goes to the server without
  being kept in the run or shown to the model. Needed before the mail
  handler can be set up from the chat.

## 5. Rules for every step

1. **One write path.** A tool calls the service the settings page calls.
   No tool writes through a repository or an entity.
2. **No write without the card.** Not on "Always allow", not with
   approvals off, not in a run nobody watches.
3. **The card shows every value the person or the model set.** A change
   writes only the fields on the card. A create also stores the service's
   standard values for the keys the card does not show, and the card says
   so.
4. **Checked at the click.** Values and the person's right are checked
   when the person confirms, not only when the card was built.
5. **Secrets stay out** of the model, the first fill, the run and the
   trace.
6. **The model writes no label and no button.**
7. **Own chat, own items.**
8. **Flag off hides everything** (U11): no tool, no card, 404 on the two
   calls.
9. **Every write leaves its audit entry**, with the run, the chat and the
   names of the changed fields. No value goes into the audit log.
10. **Settled once.** A double click or a retry writes once.

## 6. Gates

- Every step: `make format`, the touched PHPUnit and Vitest files,
  `vue-tsc`, `make -C backend phpstan`; `All Checks Passed` green; the
  Copilot review answered.
- Size: `WidgetController.php` only shrinks; no new file over the limits;
  each card component under 300 lines.
- Layers: the tool group calls services; `make -C backend deptrac` clean.
- Routes: the two new calls are probed as another account.
- Switches: member probes for the on/off settings; the variables in
  `docs/CONFIGURATION.md`; the chart is told about the new group.
- Locales: new keys in all five files, placeholders as in English.
- No step changes the database schema. If one turns out to need it, it
  stops and asks.

## 7. Risks

- **A text the run read steers the model.** Rules 2 and 3 limit it to a
  card the person sees. The cost is a person who clicks without reading.
  The change card therefore shows old → new and nothing else.
- **A card where a sentence was enough.** The model calls the tool for a
  question. Cancel costs one click; the eval cases in SC5 measure it.
- **A second place to decide, next to approvals** (U12). It is one card
  for all areas and belongs to the run like the question card. It does
  not appear in the approvals inbox; the chat keeps it, and the run waits
  without a deadline.
- **The loop is not on for everyone yet** (F8). Until row 46's switch is
  rolled in production, only administrators see the feature there.
- **An app with an older bundle** gets a run it cannot draw. SC2's rule
  (no card for a client that cannot draw it) covers it, and needs a test.
- **Old values kept with the run.** The form stored for a run holds what
  the card showed, also the old values, for the result card and "Undo".
  It belongs to the person's own chat, and only they read it. The audit
  log gets none of it (D9, rule 9). How long a stored form lives, and
  that it goes with its chat, is settled in SC1.
- **More tools, worse tool choice.** Measured before the third area
  (SC6).

## 8. Not in scope

- Instance settings an administrator decides (providers, plans, limits).
  They are set from the environment or on the admin pages.
- Settings of other people or of a group.
- The widget wizard's interview that writes the widget's prompt, the icon
  upload, human handoff, custom fields and the website crawl.
- Forms a connected service brings (MCP views, row 51).
- A confirmation by text on WhatsApp, e-mail or voice.
- A new table. The trace uses the audit log.
- Field values in the audit log. It stays free of content (D9).

## 9. Change log

- 2026-12-29: plan written from a read of `main` at `b2979ed64` and of
  the plans of rows 44, 51 and 52. Nothing was run. Each finding was
  checked against the code at the lines it names. What was not traced to
  the end says so (F9, SC4, SC8).
- 2026-12-29, after the review of the pull request: F9 is traced to the
  end, and with D5 it now says which keys get the public MCP tools (a
  hub-only key gets none); D8
  names the widget's two credential keys; D9, F10 and SC2 say that the
  audit tab has to learn the new action; D11 and SC1 add the group to
  the environment's allow-list; SC0 keeps `sanitizeConfig()` and adds
  the strict check next to it; D2, SC2 and rule 3 say what a create
  stores beyond the card; D3, SC1 and SC4 say why the approval card is
  not on the path of a settings write.
- 2026-12-29, second review round: the audit entry holds no value any
  more. The first version of D9 put old → new into `BAUDITLOG`, against
  the log's own rule that a row never holds content. Now the entry names
  the changed fields, and the values stay in the form stored with the
  run (D9, D10, F10, SC1, SC2, SC3, rule 9, the risk list).
