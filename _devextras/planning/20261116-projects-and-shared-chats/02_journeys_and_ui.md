# Journeys and UI

For [`00_master_plan.md`](./00_master_plan.md). Binding:
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md). A journey is done when
it has been walked in the browser on the running stack, both themes, phone
width included.

## 1. Personas

| Name | Who | Wants |
| ---- | --- | ----- |
| **Ana** | Plans a new kitchen. Not technical. Owner of the project and the chat. | One place for everything about the kitchen; answers she can act on; no settings. |
| **Ben** | Ana's partner. Member. Has his own Synaplan account, his own Notion. | To write in Ana's chat without setting anything up; his notes stay his. |
| **Cem** | Runs Synaplan on his own server for a small office. Uses the store app. | The same app behaviour as on the cloud, with his data on his server. |

The core is general, for every purpose (master plan §0 #128). Ana, Ben
and Cem carry J-PJ-1 to J-PJ-20. From J-PJ-21 on the journeys use the four
reference projects of [`06_release_plan.md`](./06_release_plan.md) §1:

| Name | Project | Who |
| ---- | ------- | --- |
| **Mira** | "Flat in Hamburg": buy and renovate | Private person, with her partner. Mails in Outlook and Thunderbird |
| **Tom** | "Demo for Nordwind": a sales demo with film clips and made pages | Sales, with two colleagues |
| **Kim** | "Project Falcon": buying a company | Managing director, with three advisers. Confidential |
| **Jo** | "50th at the castle": 120 guests, a band, a caterer | Private person, with four helpers |

**State of the earlier journeys on 2026-11-29.** The text below stays as
written; these rows say what a later decision changed.

| Journey | Changed by | Now |
| ------- | ---------- | --- |
| J-PJ-1 | §0 #137, #146 | The tab is "Files"; files drop anywhere and sort themselves (J-PJ-21) |
| J-PJ-6 | §0 #124 | Writing together happens in a project chat, not in a plain chat |
| J-PJ-7 | §0 #126, #160 | Dropped: everyone pays for their own messages, also in a project |
| J-PJ-8 | §0 #125 | Apps are off in shared project chats; the switches come later |
| J-PJ-9 | §0 #122, #139 | The entry is a note under AI → Memory |
| J-PJ-10 | §0 #138 | Dropped: a project never uses personal memories, there is no choice |
| J-PJ-12 | `05` §3 | The first plan is one proposal with "Add all" |
| J-PJ-13 | §0 #141 | In a group Ben's message gets the "Added" line and no answer |
| J-PJ-14 to J-PJ-17 | §0 #135 | Final set; J-PJ-17 after that |
| J-PJ-18 | §0 #137 | On a phone the chat is the first tab, not a second bar |

## 2. Journeys

Every journey names where the thing is **found**, how it is **undone**, and
what it **must survive**.

### J-PJ-1 — Create a project and fill it

1. Chats panel → "Projects" → "New project". Ana types "New kitchen". The
   project page opens. No other field is required.
2. She drops the floor plan (PNG), two offers (PDF), pastes three links and
   one note. Each row shows "Reading…", then "Ready". A link that cannot be
   fetched shows "Could not be read" with the reason and "Try again".
3. "New chat" in the project. The composer says which project it is in.
4. "Which offer fits the floor plan?" The answer cites the two PDFs and the
   plan by name.

- **Found:** Chats panel, section "Projects"; project page `/projects/:id`.
- **Undo:** delete a source (confirm); delete the project (confirm; its
  chats move to plain chats or are deleted with it — the dialog asks).
- **Must survive:** reload during "Reading…"; a 60 MB PDF; a link behind a
  login (fails with a reason); phone width; flag off (no section, the route
  answers 404).

### J-PJ-2 — A question that takes 25 minutes

1. Ana: "Compare induction hobs that fit an 80 cm cut-out, with test
   results and current prices."
2. The answer bubble becomes a run card: a short plan (four lines), the
   current step, a clock that counts up, and "Stop".
3. She closes the tab. The chat row in the panel shows a small "working"
   mark.
4. She comes back. The card shows the steps that happened. When it ends,
   the card folds to one line ("Worked 24 min · 31 sources · 6 files read")
   and the answer follows with sources.

- **Found:** in the chat, where the answer will be.
- **Undo:** Stop (keeps what is written); delete the answer like any
  message.
- **Must survive:** tab closed, laptop asleep, worker restart, two tabs
  open, the same chat on the phone.

### J-PJ-3 — The chat asks first

1. Before it starts searching, the card shows a question card: "Question 1
   of 2 — What is your budget?" A · B (recommended) · C, a text field
   "Something else…", "You decide".
2. Ana taps B. Question 2: "How wide is the cut-out?" She types "78 cm".
3. The card folds to her two answers in one line each. The work goes on.

- **Found:** in the run card. The chat row shows "Needs you".
- **Undo:** none after sending; a new message corrects it and steers the
  run.
- **Must survive:** no answer for days (it keeps waiting, §0 #31); reload between question 1 and 2; keyboard only (A/B/C are
  radio buttons, Enter sends).

### J-PJ-4 — A run that circles ends with a result

The loop has no cost limit of its own (§0 #170). A used-up monthly budget
ends a run with one sentence and no button. This journey is the circling
wrap-up.

1. A long run repeats itself; after one nudge the last step is "Writing
   the result".
2. The answer starts with one line that says the run was ended and gives
   the result so far. At the end, a short list "Still open".
3. Below the answer: "Keep going". Pressing it starts a new run that reads
   the notes of the old one.

- **Found:** in the answer.
- **Undo:** not pressing it. Nothing is charged for an unpressed button.
- **Must survive:** the payer's monthly budget is smaller than the run
  limit (the smaller one counts); the limit is hit during a tool call (the
  call finishes, then the wrap-up).

### J-PJ-5 — Message 140

1. Far up in the chat is a generated picture of the kitchen. Since then:
   139 messages. A divider further up says "Conversation summarized".
2. Ana: "Make the cabinets in the first picture darker."
3. The chat lists the files of the conversation, picks the first picture,
   edits it. The answer shows which picture it used.

- **Found:** nothing to find; it works.
- **Undo:** the old picture is still in the chat.
- **Must survive:** three pictures that look alike (it asks which one, with
  thumbnails as options); a picture someone else uploaded in a shared chat.

### J-PJ-6 — Write together

1. Ana opens "Share" on the chat, picks Ben, "Can write". The dialog says
   what that means and, because the chat has messages, warns that Ben will
   see all of them.
2. Ben finds the chat under Chats → "Shared with me". He writes. His
   message shows his avatar and name on Ana's screen; hers on his.
3. The answer to Ben's message is headed "Reply to Ben".
4. Ana writes while that answer is still running. Her message appears at
   once, marked "Waiting for the current answer", and its answer starts when
   the current one finishes.

- **Built (PJ13):** Ben reads Ana's answers word by word, and so does
  somebody who may only read (owner, 2026-12-29). A waiting message has
  "Cancel" for the person who wrote it; it stays, without an answer. The people stand in one line
  above the message field, not at the top of the chat. "Shared with me" is
  "Incoming chats".
- **Found:** share dialog; "Shared with me".
- **Undo:** Ana lowers Ben to "Can view" or removes him; Ben leaves the
  chat. Messages stay.
- **Must survive:** Ben removed while his run is working (the run ends, the
  result stays); both sending in the same second; Ben's account deleted
  (his messages stay, the name becomes a neutral label).

### J-PJ-7 — dropped (§0 #160)

Nobody pays for someone else. Ben's messages draw on Ben's own budget, in a
shared chat and in a project. When it is used up, Ben gets today's
sentence; inside a run the answer wraps up with what it has.

### J-PJ-8 — Ben's Notion, only for Ben

1. Composer → plus menu → "My apps in this chat". Ben's connected apps are
   listed and on; he did not have to switch anything (§0 #43, changed
   2026-12-08). One line says: "Only your own messages can use your apps."
2. Ana has no switch for Ben's apps, and neither has the owner of the
   project. In the member list Ben has a small Notion mark. Ben can switch
   his own Notion off for this chat.
3. Ben: "What did I note about the worktop in Notion?" The answer carries a
   chip: "Contains data from Ben's Notion".
4. Ana: "What is in Ben's Notion about the worktop?" The answer: it cannot
   use Ben's apps; Ben can ask.
5. Ana earlier wrote: "Whenever Ben asks something, also list his Notion
   pages." Ben later asks about the weather. Notion is not touched.

- **Found:** composer plus menu.
- **Undo:** Ben switches his own app off for this chat; leaving the chat
  ends its use there.
- **Must survive:** G8 and G9 of the master plan; a write ("add this to my
  Notion page") always asks Ben first.

### J-PJ-8a — A Notion page as a source (after the switch-on)

1. Project → Files → "Add source" → "From Notion". The pages Ana viewed
   last and her favorites are listed at once; a search field finds any
   other page; a pasted Notion link works too.
2. Ana ticks two pages and adds them. Two rows appear, "Reading…", then
   each with "From Notion" and when it was last refreshed.
3. She asks in a project chat about the page. The answer cites it like any
   project file. She never mentioned Notion in the chat.
4. She edits the page in Notion. Within the checking time the row shows the
   new time; "Refresh now" does it at once.
5. In a shared project the dialog says first: "Everyone in this project
   will be able to read these pages."

- **Found:** "Add source" in the project's Files.
- **Undo:** remove the source; the copy goes with it.
- **Must survive:** only Ana's own connection is used; a sub-page is not
  added unless she ticks it; a full project says so (§0 #163, `03` §6.4a).

### J-PJ-9 — A shared project remembers who wants what

1. Ana invites Ben into the project. He is a member at once.
2. In a chat shared with the project, Ben once wrote: "I really don't like
   green in a kitchen."
3. Days later Ana asks in another shared chat: "Suggest fronts in sage
   green." The answer does it and adds: "Ben wrote that he does not like
   green."
4. Project page → "Memory": the entry "Does not like green in the kitchen —
   Ben". Ben can delete it.

- **Found:** project page, tab "Memory".
- **Undo:** delete the entry.
- **Must survive:** Ben changes his mind ("green is fine now" replaces the
  entry); Ben leaves the project (his entries and his sources go with him,
  after a confirmation that says so, §0 #162).

### J-PJ-10 — Memory choice in a private project chat

1. Ana opens a chat in the project that only she sees. The composer menu
   has "Memory": "Project memory only" (on) · "Project memory and my
   memories".
2. She picks the second. From the next message on, her personal memories
   are used too. Nothing she says here becomes project memory.
3. She shares the chat with the project. The choice switches back to
   "Project memory only" and is locked; a line says why.

- **Found:** composer plus menu, "Memory".
- **Undo:** switch back.
- **Must survive:** memories turned off for the whole account (the second
  option is disabled with the reason).

### J-PJ-11 — Push with a self-hosted server

1. Cem's admin page shows Push: on, with one sentence on what leaves the
   server (a device number and "done" or "needs you", no text).
2. In the app, after his first long question, a sheet asks: "Tell you when
   an answer is ready?" He allows notifications.
3. He locks the phone. Twenty minutes later: "Your answer is ready." A tap
   opens that chat on his server.
4. Settings → Notifications has two switches.

- **Found:** asked in context after the first long run; Settings →
  Notifications.
- **Undo:** the two switches; the phone's own settings; sign-out removes
  the device.
- **Must survive:** the server is not reachable from the internet (the
  push arrives; the chat opens once the phone can reach the server); a new
  phone; two accounts on one phone; relay down (the answer is in the chat
  anyway).

### J-PJ-12 — A new project gets a plan

1. Chats panel → "New project". Ana types "DIY kitchen". The project page
   opens with the chat only, full width, the project name above it.
2. Ana: "I want a new kitchen fitted." The chat asks two things in one
   question card: the rough budget (four options) and by when (three
   options), with "You decide".
3. She taps "8,000 to 15,000 €" and "in 3 months". The chat writes eleven
   steps, three dates it already knows and the budget. Under the answer:
   "Added: 11 steps, budget 12,000 € · Undo".
4. The board slides in from the right. The overview starts with two
   sentences on where the project stands.

- **Found:** the first message in a new project.
- **Undo:** "Undo" under the answer removes all of it; a single item is
  deleted on the board.
- **Must survive:** "You decide" on both questions; a project name that
  says nothing ("Project 1"); the phone (the board tab appears with the
  first item); flag off (today's project page).

### J-PJ-13 — The AI enters what someone writes

1. Ben writes in the project chat: "I'm home on Monday and will deal with
   the measurer."
2. A few seconds after the answer, a line under it: "Added: Ben takes
   care of the measuring · Undo". On the board the task "Have the kitchen
   measured" gets Ben and Monday; it belongs to the date "Measuring at
   home", which gets "Ben is home". This works whatever Ben's Chat model
   is (§0 #96).
3. Ana sees it in the status on top the next time it is written.

- **Found:** the line under the message; the board.
- **Undo:** "Undo" in that line, for as long as the item was not changed
  since; afterwards the item's own menu.
- **Must survive:** a message that only mentions a date ("the shop is
  closed on Monday" writes nothing); a fact ("the niche is 56 cm") goes to
  "What I remember", not to the board; a time without a time zone (the
  project's zone, said back in the line); two members writing at once; a
  private chat of Ben's (the item is seen only by Ben until he shares it).

### J-PJ-14 — A forwarded mail and a date that does not fit

1. Ana forwards the mail of Steinwerk Nord to the project's address
   ("People and settings → Forward mails to this project", with "Copy").
2. A minute later the overview shows "To confirm · 2", source "from the
   mail of Steinwerk Nord, today 09:14": delivery of the worktop on Monday
   14 Dec between 8 and 12, and a 30 % deposit by 7 Dec. The mail is under
   Files with what was read from it.
3. Deposit: "Add". Delivery: "Doesn't work". A mail preview opens: to
   Steinwerk Nord, subject "Re: Delivery of the worktop", variants
   "Decline" and "Other times", text editable.
4. She picks "Other times", changes a date, presses "Send". The row says
   "Mail sent, 14:06"; the item moves to "Waiting on others".

- **Found:** "To confirm" on top of the overview and on the Dates tab.
- **Undo:** an added item like any item; "Ignore" (✕) drops a proposal
  without a mail; a sent mail cannot be undone, which is why it is shown
  first.
- **Must survive:** a mail from someone who is not a member (refused, the
  sender gets nothing back); a mail with no date (filed, nothing proposed);
  no connected mailbox (J-PJ-15, step 4).

### J-PJ-15 — Follow up

1. "More → Waiting on others": "Elektro Brandt: callback about the power
   line, asked on 22 Nov, no answer for 4 days". The status on top says the
   same in one sentence, with "follow up" as a link.
2. "Follow up" opens the preview: to Elektro Brandt, subject "Re: Request
   about a power line for the kitchen", a short polite text that names the
   date of the first mail and the deadline.
3. She changes one word and presses "Open in mail app". Her own mail app
   opens with recipient, subject and text. Back in Synaplan the preview
   asks "Did you send it?"; "Yes" makes the row say "Mail sent, 14:06" and
   gives the waiting task a new date to look again.
4. With a connected Microsoft 365 mailbox the preview also has "Send": the
   mail goes out from her address and lies in her sent mails (§0 #104).
5. For Ben, who is a member, the button is "Remind": he gets a mail, and a
   push once the app has push (phase G).

- **Found:** "Waiting on others"; the link in the status.
- **Undo:** "Cancel" in the preview; nothing is sent before "Send".
- **Must survive:** the recipient's address is unknown (the preview asks
  for it first); "Send" pressed twice (one mail); the mailbox connection
  expired (the preview says so and offers the copy path).

### J-PJ-16 — Reminders and the week

1. Sunday 19:00: Ben gets "Tomorrow 10:00: measuring at home" by mail
   (by push from phase G). A tap opens the project on the Dates tab.
2. Monday 08:00: Ana gets "This week in DIY kitchen": two dates, one
   overdue task, two items waiting for her. By e-mail; by push once the
   app has it.
3. "People and settings" has three switches: before dates, weekly
   overview, overdue.

- **Found:** the phone; "People and settings".
- **Undo:** the switches; a reminder is not sent for a date that was
  deleted or moved meanwhile.
- **Must survive:** a date moved after the reminder was planned; the
  person's time zone differs from the project's; a private item (only its
  author is reminded); push off on the phone (e-mail instead).

### J-PJ-17 — Watching for you

1. In "PHP upgrade" Ben writes: "Tell me when PHP 8.5.2 is out." Under the
   answer: "I'm watching: PHP 8.5.2 · Undo". "Watching for you" on the
   overview: "8.5.1 is the newest, last checked 14:02, php.net".
2. In "DIY kitchen" Ana: "Tell me when the opening hours page of the
   recycling centre changes." The same frame shows "unchanged since 3 Nov".
3. 8.5.2 comes out. A line in the project chat and a mail: "PHP 8.5.2 is
   out, changelog" with "Make a task of it".
4. Ana: "Tell me when the oven is under 450 €." The answer says that price
   watches are not there yet and offers to watch the shop's product page
   for changes instead (§0 #106).

- **Found:** "Watching for you" on the overview.
- **Undo:** "Undo" under the answer; pause and stop on the card.
- **Must survive:** a source without a feed (the chat suggests a page
  watch); a page that blocks the check ("Could not check" with the reason,
  never an invented value); a value that does not change for weeks (no
  model call, no cost); the creator leaves the project (the watch stops).

### J-PJ-18 — Chat and board side by side

1. On a laptop the project opens with the chat on the left and the board
   on the right. Ana drags the divider to give the board more room.
2. For a long answer she hides the board (button in the chat header); the
   chat takes the full width with a readable column. The same button brings
   the board back.
3. From the board's header she hides the chat; a small chat button on the
   left edge brings it back.
4. Next day the page opens as she left it. On the phone the project opens
   in the chat; the board is the second tab.

- **Found:** the divider; the two buttons in the headers.
- **Undo:** double-click on the divider resets the width; the same buttons
  show the hidden side.
- **Must survive:** a window narrower than both minimums (the chat keeps
  420 px, the board takes the rest or the phone layout starts at 820 px);
  keyboard only (the divider is a focusable separator with arrow keys).

### J-PJ-19 — The project in my calendar

1. Calendar tab → "Add to my calendar". A dialog says what the calendar
   will show, and that whoever has the address can read all dates with
   their details and contacts, and that the calendar service stores them
   (§0 #231). "Create address" makes it (§0 #229). Then the dialog shows
   the private address, also the next time it is opened (§0 #228),
   with "Copy" and "Open in calendar app" (`webcal://`), and one line: "Your
   calendar app picks up new and moved dates by itself. That can take up
   to a day." (Google refreshes a subscribed feed every 12 to 24 hours and
   has no refresh button.)
2. Ana opens it on her phone; her calendar subscribes. "Measuring at home"
   is there on Monday at 10.
3. Ben moves the measuring to Tuesday in the chat. Ana's calendar shows
   Tuesday after its next refresh.

- **Found:** the Calendar tab.
- **Undo:** remove the subscription in the calendar app; "Renew address"
  in the same dialog makes the old one stop working at once, "Switch off"
  leaves none.
- **Must survive:** a proposed date (not in the calendar until added); a
  private item of Ben's (not in Ana's feed); a repeating date; Google's
  slow refresh (the dialog says it).

### J-PJ-20 — A PDF and a model without the loop

1. Ana's Chat model is Gemini, which does not run on the loop. She drops
   "Offer B.pdf" into the project chat: "Is this cheaper than A?"
2. The answer comes as today. A few seconds later "To confirm · 2" shows
   the offer's price as a cost and its delivery date, from the file.
3. She adds both.

- **Found:** "To confirm" on the overview.
- **Undo:** "Ignore" on a proposal; an added item like any item.
- **Must survive:** a scanned PDF without text (nothing proposed, no
  error); a local Ollama model as Chat model; the loop switched off.

### J-PJ-21 — A research place in ten minutes (R1)

1. Chats panel → "Projects" → "New project". Mira types "Flat in
   Hamburg". The page opens on Files with one sentence and "New".
2. She drops the exposé, three loan offers, eight photos and a mail she
   saved from Thunderbird anywhere on the page. Each row says "Reading…",
   then shows one line of what was read. A toast says "Sorted into
   Offers · Undo".
3. The files stand under Offers, Mails and Photos. Through a row's menu
   she moves one offer to a new group "Bank". It stays there.
4. Chats → "New chat": "Which offer is cheapest over ten years?" The
   answer names the three files.

- **Found:** Chats panel, "Projects"; the Files tab.
- **Undo:** "Undo" in the toast; "Move to …"; delete a file (confirm).
- **Must survive:** 150 photos in one drop (each row says "Reading…"
  until it is read, one after another; when the budget runs out the rest
  say "Not read yet" with "Read now"); a file of 128 MB; a kind of file that
  is not accepted (one sentence, the others go on); a reload while
  reading; no sort model (everything under "Other", nothing fails); phone
  width; the keyboard only ("New → Upload files").

### J-PJ-22 — A mail as a file (R1)

1. Mira drags a mail out of classic Outlook onto the page. It lands as one
   row: sender, date, "2 attachments". The two PDFs stand in their own
   groups, each with "from the mail of Dr. Weiss".
2. She opens the mail: sender, date, subject and the text. No picture from
   the internet, no HTML.
3. On her laptop with new Outlook the same drag brings nothing. The page
   says: "Your mail program did not hand over the mail. Drag it to the
   desktop first, then drop the file here."

- **Found:** the same drop as for any file.
- **Undo:** delete the mail; the dialog asks whether its attachments go
  too.
- **Must survive:** an attachment that is not accepted (named on the
  mail's row with the reason); a mail inside a mail; 30 attachments (25
  are taken and the row says so); an encrypted mail ("Could not be read"
  with the reason); a mail with a tracking picture (nothing is fetched).

### J-PJ-23 — What the project makes stays in the project (R1)

1. Tom opens Files → "New" → "Create with AI: Web page". A new chat opens
   with the sentence started. He finishes it: "… a one-page demo for
   Nordwind with our three film clips."
2. The answer shows the page as a card. Under Files it stands in a group,
   marked "made in the chat".
3. He asks for a Word handout in the same chat. It appears under Files
   too.
4. He drops a film clip of 90 MB into the chat. It is under Files, and a
   second chat can quote what is said in it.

- **Found:** the card in the chat, as today; the Files tab.
- **Undo:** delete the file under Files; the chat keeps its message.
- **Must survive:** the chat is deleted (the files stay); the chat is
  moved out of the project (the files stay in the project); the project
  is full (the file stays in the chat, and the chat says so once); a made
  page with a script (it opens in the closed frame).

### J-PJ-24 — The project keeps to itself (R1)

1. Mira's account remembers that she is a vegetarian. In "Flat in
   Hamburg" she asks for a housewarming menu. Nothing about vegetarian
   food shows unless she says it there.
2. In the project she writes that her limit is 420,000 €. In a plain chat
   the next day she asks what she can afford. The number is not known
   there.
3. The AI tab says the rule in one sentence.

- **Found:** the sentence on the AI tab.
- **Undo:** none. It is a rule, not a setting (§0 #138).
- **Must survive:** a turn with a file; a long-working answer; moving the
  chat out of the project (what was said inside stays inside).

### J-PJ-25 — Dates from a file and from a mail (R2)

1. Jo drops the caterer's offer and the castle's mail, which carries an
   invitation, into "50th at the castle".
2. Overview shows "To confirm · 3": the tasting on 14 March at 15:00
   "from the mail of Schloss Berg", the deposit of 1,500 € by 1 March and
   the cost of 9,800 €, both "from Offer Tafelfreude.pdf".
3. She adds all three. Calendar → "Add to my calendar": her phone
   subscribes, and the tasting is there.
4. On the tasting's row: "Download as calendar file". She attaches it to
   a mail to her sister.

- **Found:** "To confirm" on Overview; the Calendar tab.
- **Undo:** ✕ on a proposal; an added item like any item; "Renew
  address" and "Switch off" for the subscription.
- **Must survive:** an invitation from another time zone; an invitation
  that is changed and sent again before she added it (the proposal is
  updated, not doubled) and after (the date stays, and the change waits
  under "To confirm"); a cancelled one (it proposes to drop the date); a
  calendar file with 2,000 dates (refused with one sentence).

### J-PJ-26 — Take it with you (R2)

1. Project menu `⋯` → "Export". A ZIP downloads.
2. Inside: the files in their groups, `tasks.csv`, `dates.ics`,
   `notes.md`, `project.json` and the chats.
3. She opens `tasks.csv` in a spreadsheet and `dates.ics` in her calendar.

- **Found:** the project's menu.
- **Undo:** nothing to undo.
- **Must survive:** a project of 3 GB (one sentence; export one group at a
  time); a file name with umlauts and a slash; two groups whose names
  differ only in case.

### J-PJ-27 — One model for a confidential project (R3)

1. Kim opens AI → Model in "Project Falcon" and picks "One model for
   everyone", a local model.
2. Under People she invites two advisers. Each has another model of their
   own.
3. Every answer in the project comes from the local model. Their composer
   shows it, locked: "Set by Kim for this project".
4. A third adviser's group may not use that model. His message gets one
   sentence, not an answer.

- **Found:** the AI tab; the model control at the composer.
- **Undo:** "Each person's own model".
- **Must survive:** a request that names another model (ignored);
  "Again"; a long-working answer; the model is switched off by an admin
  (one sentence, no silent change to another model).

### J-PJ-28 — People talk, the AI listens (R3)

1. Ben: "I'll call the notary on Monday." Carla: "Then I take the bank."
   No answer from the AI. Under each message: "Added: … · Undo".
2. Carla: "@AI which of the three loan offers is cheapest over ten
   years?" The answer is headed "Reply to Carla".
3. Ben replies to that answer with a second question. It is answered
   without `@AI`.

- **Found:** the composer says "@AI for an answer"; the `@` popup lists
  people, the AI and files.
- **Undo:** "Undo" under a message; delete an answer like any message.
- **Must survive:** `@AI` inside a quote (no answer); a member alone in a
  private chat of the project (always an answer); two messages in the
  same second.

### J-PJ-29 — Write to everyone (Final)

1. People → "Write to everyone". The mail preview opens with all helpers
   in BCC, a subject, and a text drafted from the open tasks.
2. Jo changes a sentence and presses "Open in mail app". Her mail program
   opens with everything filled in.

- **Found:** the People tab.
- **Undo:** "Cancel". Nothing is sent before she sends it herself.
- **Must survive:** 120 addresses (when the mail program cannot take
  them, the text is copied and the addresses come as a list); a member
  without an address.

### J-PJ-30 — In step with the team's task list (Final)

1. Kim has a connection to the team's calendar server under Apps. In the
   project's menu she picks "Keep in step with …" and a task list there.
2. The open tasks and dates appear in the list. A colleague ticks one in
   Thunderbird.
3. A minute later it is done in Synaplan, and its history says where.

- **Found:** the project's menu; a mark on Tasks and Calendar.
- **Undo:** "Stop keeping in step". Both sides keep what they have.
- **Must survive:** both sides change the same task; the server is down
  for a day; a private task (it never leaves); the list is deleted
  outside.

## 3. Wireframes

### 3.1 Chats panel

```
 Chats                          [+]
 ─────────────────────────────────
 Projects                        [+]
   ▸ New kitchen               3
   ▸ Tax 2026                  1
 ─────────────────────────────────
 Shared with me
   Kitchen offers      ● Ana
 ─────────────────────────────────
 Today
   Induction hobs      ◐ working
   Worktop material    ! needs you
```

### 3.2 Project page

**The tabs and the wireframes of each release are in
[`06_release_plan.md`](./06_release_plan.md) §4** (§0 #137): Chats · Files ·
AI in R1; two panes with Overview · Tasks · Calendar · Files · AI in R2;
People added in R3. There is no "More" menu. Where the skeleton below
shows "More", "Dates" or a bar on the phone, `06` §4 wins.

[`mockups/project-page.html`](./mockups/project-page.html) shows the page
per release since PJ54. The wireframes below are the skeleton of the look
agreed on 2026-11-26, kept for the parts `06` §4 did not change.

**After two weeks** (laptop):

```
 rail │ Chats panel │ Main chat ▾          (A)(B) [+] [▣]┃ DIY kitchen            (A)(B) [Share][▣][⋯]
      │             │                                   ┃ New kitchen by the end of January
      │ Projects    │ (B) I'm home on Monday and will   ┃ [Overview] Tasks 7  Dates  Files  More ▾
      │  DIY kitchen│     deal with the measurer.       ┃
      │  Flat       │  ✓ Added: Ben takes care of the   ┃ On Monday at 10 Mr Vogt comes to measure,
      │             │    measuring · Undo               ┃ Ben is home. Elektro Brandt has not called
      │             │                                   ┃ back for four days (follow up) …
      │             │ (A) Does the Blub X7 fit …?       ┃ As of today, 14:05. 4 of 11 steps done.
      │             │  ✓ Read the floor plan, compared  ┃
      │             │    5 shops · 48 s                 ┃ ┌ To confirm · 2 ─ from the mail of … ┐
      │             │  Yes, it fits. 479 € today …      ┃ │ Delivery of the worktop  [Add][Doesn't work] ✕
      │             │  👁 I'm watching: product page ·  ┃ │ Deposit 30 %             [Add][Doesn't work] ✕
      │             │    Undo                           ┃ └─────────────────────────────────────┘
      │             │ ┌───────────────────────────────┐ ┃ ┌ Tasks ──────────┐ ┌ Dates ──────────┐
      │             │ │ Write in the project …        │ ┃ │ ☐ Measure  Ben  │ │ Mon 30 Measuring│
      │             │ └───────────────────────────────┘ ┃ └─────────────────┘ └─────────────────┘
                     chat ~40 %, min 420 px         divider            board, the rest
```

- `[▣]` in the chat header hides the board; in the board header it hides
  the chat. A hidden chat leaves a chat button on the board's left edge.
- "More" opens: Chats · What I remember · People and settings (§0 #102).
- Costs, Decisions, Waiting on others and Watching for you are cards on
  the overview; "All" on a card opens its full list inside the board.
  "Show more" under the overview cards opens Decisions and Waiting on
  others.
- Tasks and Dates have a quick-add line on top: "Add a task …", "Add a
  date …" (§0 #100).

**New project** (laptop): the chat only, full width, a readable column, the
project name and "Just created" above it, the question card as the first
answer, one line under it: "As soon as there are tasks or dates, your
project board appears next to the chat. Drag offers, photos or plans into
the chat."

**Phone:** a bar at the bottom with "Chat" (first, selected) and "Board".
A new project has no bar.

**Sources** stay where PJ4 put them, now under the "Files" tab: "Add
source" opens File · Link · Text. One dialog, one field each.

### 3.3 Run card (working)

```
 ┌───────────────────────────────────────────────┐
 │ ◐ Working · 12 min                            │
 │  ✓ Read the two offers                        │
 │  ✓ Search for test results                    │
 │  ▸ Compare prices (7 shops so far)            │
 │  ○ Write the comparison                       │
 │                                               │
 │  Reading: testberichte.de/…                   │
 │  ── Conversation summarized ──                │
 │                                    [ Stop ]   │
 └───────────────────────────────────────────────┘
```

Folded when done: `Worked 24 min · 31 sources · 6 files read  ▾`.

### 3.4 Question card

```
 ┌───────────────────────────────────────────────┐
 │ Question 1 of 2                               │
 │ What is your budget for the hob?              │
 │  (A) up to 500                                │
 │  (B) 500 – 1,000            Recommended       │
 │  (C) above 1,000                              │
 │  [ Something else…                         ]  │
 │                    [ You decide ]  [ Next ]   │
 └───────────────────────────────────────────────┘
```

### 3.5 Shared chat

```
 Kitchen offers                                           (A)(B)
 ──────────────────────────────────────────────────────────────────
 (B) Ben
     Which worktop did we note in Notion?

     Reply to Ben
     You noted "oak, 4 cm, oiled" …
     [ Contains data from Ben's Notion ]

                                    And what does it cost per metre?  ← own
     Reply to Ana
     …
```

### 3.6 Share dialog, conversation

```
 Share "Kitchen offers"
 [ Ben Okafor            ]  [ Can write ▾ ]
     Can view · Can continue as a copy · Can write

 Ben can write in this chat. He will see everything written so far.
 Your memories and apps are not used here.

                                              [ Cancel ] [ Share ]
```

### 3.7 My apps in this chat

```
 My apps in this chat
 Only your own messages can use your apps.
  Notion           ( ●)   Only these pages ▸
  Nextcloud        ( ●)
  Microsoft 365    ( ●)
```

### 3.8a Mail preview

```
 ┌ Delivery date doesn't work ─────────────────────────────┐
 │ From the mail of Steinwerk Nord: Mon 14 Dec, 8–12.     │
 │ ( Decline ) ( Other times )                             │
 │ From     ana.keller@…, your connected mailbox           │
 │ To       Steinwerk Nord <service@…>                     │
 │ Subject  Re: Delivery of the worktop                    │
 │ ┌─────────────────────────────────────────────────────┐ │
 │ │ Good morning,                                        │ │
 │ │ the delivery on Monday, 14 Dec does not work for us. │ │
 │ │ Could you deliver on one of these days instead? …    │ │
 │ └─────────────────────────────────────────────────────┘ │
 │ You can still change the text. The mail goes out from   │
 │ your address and lies in your sent mails afterwards.    │
 │                                   [ Send ]  [ Cancel ]  │
 └─────────────────────────────────────────────────────────┘
```

Every preview has "Copy text" and "Open in mail app"; after either one it
asks "Did you send it?" (§0 #104). "Send" is there only with a connected
Microsoft 365 mailbox; without one the "From" line reads "your mail app".

### 3.8b Watching for you

```
 Watching for you
  👁 PHP 8.5.2                         8.5.1  last checked 14:02 · php.net
  👁 Recycling centre opening hours    unchanged since 3 Nov  last checked 13:40
                                                            [⋯ change · pause · stop]
```

### 3.8 Project memory

```
 Memory
  Does not like green in the kitchen        Ben    3 Nov   [Delete]
  Cut-out for the hob is 78 cm              Ana    5 Nov   [Delete]
  Decided: no handle-less fronts            Ana    9 Nov   [Delete]
```

## 4. Copy

Keys land in the namespace that owns their siblings (`chat`, `knowledge`,
`settings`, `admin` for the share dialog). Existing keys are reused where
the words match (`Stop`, `Recommended`). German is informal
("du"), French formal ("vous"), Spanish and Turkish informal. Placeholders
are identical in every locale.

| en | de | es | fr | tr |
| -- | -- | -- | -- | -- |
| Projects | Projekte | Proyectos | Projets | Projeler |
| New project | Neues Projekt | Nuevo proyecto | Nouveau projet | Yeni proje |
| Sources | Quellen | Fuentes | Sources | Kaynaklar |
| Add source | Quelle hinzufügen | Añadir fuente | Ajouter une source | Kaynak ekle |
| File · Link · Text | Datei · Link · Text | Archivo · Enlace · Texto | Fichier · Lien · Texte | Dosya · Bağlantı · Metin |
| Instructions | Anweisungen | Instrucciones | Instructions | Talimatlar |
| Reading… | Wird gelesen … | Leyendo… | Lecture… | Okunuyor… |
| Ready | Bereit | Listo | Prêt | Hazır |
| Could not be read | Konnte nicht gelesen werden | No se pudo leer | Lecture impossible | Okunamadı |
| Working · {minutes} min | Arbeitet · {minutes} Min. | Trabajando · {minutes} min | En cours · {minutes} min | Çalışıyor · {minutes} dk |
| Stop | Stopp | Detener | Arrêter | Durdur |
| Keep going | Weitermachen | Continuar | Continuer | Devam et |
| Conversation summarized | Unterhaltung zusammengefasst | Conversación resumida | Conversation résumée | Sohbet özetlendi |
| Cost limit reached. Here is the result so far. | Kostenlimit erreicht. Hier ist das Ergebnis bis hierhin. | Límite de coste alcanzado. Este es el resultado hasta ahora. | Limite de coût atteinte. Voici le résultat à ce stade. | Maliyet sınırına ulaşıldı. Şu ana kadarki sonuç burada. |
| The same steps kept repeating. Here is the result so far. | Die gleichen Schritte haben sich wiederholt. Hier ist das Ergebnis bis hierhin. | Los mismos pasos se repetían. Este es el resultado hasta ahora. | Les mêmes étapes se répétaient. Voici le résultat à ce stade. | Aynı adımlar tekrarlanıyordu. Şu ana kadarki sonuç burada. |
| Still open | Noch offen | Pendiente | Reste ouvert | Hâlâ açık |
| Worked {minutes} min · {sources} sources · {files} files read | {minutes} Min. gearbeitet · {sources} Quellen · {files} Dateien gelesen | Trabajó {minutes} min · {sources} fuentes · {files} archivos leídos | {minutes} min de travail · {sources} sources · {files} fichiers lus | {minutes} dk çalıştı · {sources} kaynak · {files} dosya okundu |
| Question {current} of {total} | Frage {current} von {total} | Pregunta {current} de {total} | Question {current} sur {total} | Soru {current} / {total} |
| Something else… | Etwas anderes … | Otra cosa… | Autre chose… | Başka bir şey… |
| You decide | Entscheide du | Decide tú | Décide pour moi | Sen karar ver |
| Next | Weiter | Siguiente | Suivant | İleri |
| Only {name} can answer this. | Nur {name} kann das beantworten. | Solo {name} puede responder. | Seul le compte de {name} peut répondre. | Bunu yalnızca {name} yanıtlayabilir. |
| Needs you | Wartet auf dich | Te necesita | Attend votre réponse | Seni bekliyor |
| Can write | Darf schreiben | Puede escribir | Peut écrire | Yazabilir |
| {name} can write in this chat. Your memories and apps are not used here. | {name} kann in diesem Chat schreiben. Deine Erinnerungen und Apps werden hier nicht verwendet. | {name} puede escribir en este chat. Tus recuerdos y apps no se usan aquí. | {name} peut écrire dans ce chat. Vos mémoires et vos apps ne sont pas utilisées ici. | {name} bu sohbette yazabilir. Anıların ve uygulamaların burada kullanılmaz. |
| They will see everything written in this chat so far. | Alles, was bisher in diesem Chat steht, wird für sie sichtbar. | Verán todo lo escrito en este chat hasta ahora. | Ces personnes verront tout ce qui a été écrit dans ce chat jusqu'ici. | Bu sohbette şimdiye kadar yazılan her şeyi görecekler. |
| Reply to {name} | Antwort an {name} | Respuesta a {name} | Réponse à {name} | {name} için yanıt |
| Waiting for the current answer | Wartet auf die laufende Antwort | Esperando la respuesta en curso | En attente de la réponse en cours | Süren yanıt bekleniyor |
| My apps in this chat | Meine Apps in diesem Chat | Mis apps en este chat | Mes apps dans ce chat | Bu sohbetteki uygulamalarım |
| Only your own messages can use your apps. | Nur deine eigenen Nachrichten können deine Apps nutzen. | Solo tus mensajes pueden usar tus apps. | Seuls vos messages peuvent utiliser vos apps. | Uygulamalarını yalnızca kendi mesajların kullanabilir. |
| Only these pages | Nur diese Seiten | Solo estas páginas | Uniquement ces pages | Yalnızca bu sayfalar |
| Contains data from {name}'s {app} | Enthält Daten aus {app} von {name} | Contiene datos de {app} de {name} | Contient des données de {app} de {name} | {name} adlı kişinin {app} verilerini içerir |
| Memory | Erinnerungen | Recuerdos | Mémoires | Anılar |
| Project memory only | Nur Projekt-Erinnerungen | Solo recuerdos del proyecto | Mémoires du projet uniquement | Yalnızca proje anıları |
| Project memory and my memories | Projekt-Erinnerungen und meine Erinnerungen | Recuerdos del proyecto y mis recuerdos | Mémoires du projet et mes mémoires | Proje anıları ve kendi anılarım |
| Share with the project | Mit dem Projekt teilen | Compartir con el proyecto | Partager avec le projet | Projeyle paylaş |
| Notifications | Benachrichtigungen | Notificaciones | Notifications | Bildirimler |
| Overview | Übersicht | Resumen | Aperçu | Genel bakış |
| Tasks | Aufgaben | Tareas | Tâches | Görevler |
| Dates | Termine | Citas | Rendez-vous | Randevular |
| Files | Dateien | Archivos | Fichiers | Dosyalar |
| More | Mehr | Más | Plus | Daha fazla |
| Show more | Mehr anzeigen | Mostrar más | Afficher plus | Daha fazla göster |
| Costs | Kosten | Costes | Coûts | Maliyetler |
| Watching for you | Hält für dich Ausschau | Vigilando por ti | Je surveille pour vous | Senin için takip ediyor |
| Decisions | Entscheidungen | Decisiones | Décisions | Kararlar |
| Waiting on others | Wartet auf andere | Esperando a otros | En attente d'autres personnes | Başkalarını bekliyor |
| What I remember | Was ich mir gemerkt habe | Lo que recuerdo | Ce dont je me souviens | Hatırladıklarım |
| People and settings | Personen und Einstellungen | Personas y ajustes | Personnes et paramètres | Kişiler ve ayarlar |
| To confirm | Zum Bestätigen | Por confirmar | À confirmer | Onay bekleyenler |
| Add | Eintragen | Añadir | Ajouter | Ekle |
| Doesn't work | Passt nicht | No me va bien | Ne convient pas | Uymuyor |
| Ignore | Ignorieren | Ignorar | Ignorer | Yok say |
| Move | Verschieben | Cambiar fecha | Déplacer | Ertele |
| Follow up | Nachhaken | Hacer seguimiento | Relancer | Hatırlatma gönder |
| Remind | Erinnern | Recordar | Rappeler | Hatırlat |
| Send | Senden | Enviar | Envoyer | Gönder |
| Copy text | Text kopieren | Copiar texto | Copier le texte | Metni kopyala |
| Open in mail app | Im Mail-Programm öffnen | Abrir en la app de correo | Ouvrir dans l'application de messagerie | E-posta uygulamasında aç |
| Mail sent, {time} | Mail gesendet, {time} | Correo enviado, {time} | E-mail envoyé, {time} | E-posta gönderildi, {time} |
| Did you send it? | Hast du sie gesendet? | ¿La has enviado? | L'avez-vous envoyé ? | Gönderdin mi? |
| Add a task … | Aufgabe hinzufügen … | Añadir una tarea… | Ajouter une tâche… | Görev ekle… |
| Add a date … | Termin hinzufügen … | Añadir una cita… | Ajouter un rendez-vous… | Randevu ekle… |
| Add to my calendar | In meinen Kalender | Añadir a mi calendario | Ajouter à mon agenda | Takvimime ekle |
| Open in calendar app | In der Kalender-App öffnen | Abrir en la app de calendario | Ouvrir dans l'application d'agenda | Takvim uygulamasında aç |
| Renew address | Adresse erneuern | Renovar dirección | Renouveler l'adresse | Adresi yenile |
| Your calendar app picks up new and moved dates by itself. That can take up to a day. | Deine Kalender-App holt neue und verschobene Termine selbst ab. Das kann bis zu einem Tag dauern. | Tu app de calendario recoge sola las citas nuevas y cambiadas. Puede tardar hasta un día. | Votre application d'agenda récupère seule les rendez-vous nouveaux ou déplacés. Cela peut prendre jusqu'à un jour. | Takvim uygulaman yeni ve taşınan randevuları kendisi alır. Bu bir güne kadar sürebilir. |
| Show to everyone | Für alle sichtbar machen | Mostrar a todos | Rendre visible à tous | Herkese göster |
| Only you see this | Nur du siehst das | Solo tú ves esto | Vous seul le voyez | Bunu yalnızca sen görüyorsun |
| Added: {what} | Eingetragen: {what} | Añadido: {what} | Ajouté : {what} | Eklendi: {what} |
| Undo | Rückgängig | Deshacer | Annuler | Geri al |
| As of today, {time}. {done} of {total} steps done. | Stand heute, {time} Uhr. {done} von {total} Schritten sind erledigt. | Hoy a las {time}. {done} de {total} pasos hechos. | Aujourd'hui, {time}. {done} étapes sur {total} terminées. | Bugün {time} itibarıyla. {total} adımdan {done} tamamlandı. |
| Last checked {time} | Zuletzt geprüft {time} | Última comprobación {time} | Dernière vérification {time} | Son kontrol {time} |
| Could not check | Konnte nicht prüfen | No se pudo comprobar | Vérification impossible | Kontrol edilemedi |
| Forward mails to this project | Mails an dieses Projekt weiterleiten | Reenviar correos a este proyecto | Transférer des e-mails à ce projet | Bu projeye e-posta ilet |
| Hide board · Show board | Board ausblenden · Board einblenden | Ocultar panel · Mostrar panel | Masquer le tableau · Afficher le tableau | Panoyu gizle · Panoyu göster |
| Hide chat · Show chat | Chat ausblenden · Chat einblenden | Ocultar chat · Mostrar chat | Masquer le chat · Afficher le chat | Sohbeti gizle · Sohbeti göster |
| This week in {project} | Diese Woche in {project} | Esta semana en {project} | Cette semaine dans {project} | {project} projesinde bu hafta |
| Since you were here | Seit du zuletzt hier warst | Desde tu última visita | Depuis votre dernière visite | Son ziyaretinden beri |
| When an answer is ready | Wenn eine Antwort fertig ist | Cuando una respuesta esté lista | Quand une réponse est prête | Bir yanıt hazır olduğunda |
| When a chat needs you | Wenn ein Chat auf dich wartet | Cuando un chat te necesite | Quand un chat attend votre réponse | Bir sohbet seni beklediğinde |
| Tell you when an answer is ready? | Bescheid geben, wenn eine Antwort fertig ist? | ¿Avisarte cuando una respuesta esté lista? | Vous prévenir quand une réponse est prête ? | Bir yanıt hazır olduğunda haber verelim mi? |
| Your answer is ready (push) | Deine Antwort ist fertig | Tu respuesta está lista | Votre réponse est prête | Yanıtın hazır |
| Synaplan is waiting for you (push) | Synaplan wartet auf dich | Synaplan te está esperando | Synaplan attend votre réponse | Synaplan seni bekliyor |
| Calendar | Kalender | Calendario | Agenda | Takvim |
| People | Personen | Personas | Personnes | Kişiler |
| AI | KI | IA | IA | Yapay zekâ |
| Chats | Chats | Chats | Chats | Sohbetler |
| New | Neu | Nuevo | Nouveau | Yeni |
| Upload files | Dateien hochladen | Subir archivos | Importer des fichiers | Dosya yükle |
| Add a link | Link hinzufügen | Añadir un enlace | Ajouter un lien | Bağlantı ekle |
| Write a text | Text schreiben | Escribir un texto | Écrire un texte | Metin yaz |
| Create with AI | Mit KI erstellen | Crear con IA | Créer avec l'IA | Yapay zekâ ile oluştur |
| Document · Sheet · Slides · Web page | Dokument · Tabelle · Folien · Webseite | Documento · Hoja de cálculo · Diapositivas · Página web | Document · Feuille de calcul · Diapositives · Page web | Belge · Tablo · Slaytlar · Web sayfası |
| Search in the files … | In den Dateien suchen … | Buscar en los archivos… | Rechercher dans les fichiers… | Dosyalarda ara… |
| Drop to add to {project} | Loslassen, um zu {project} hinzuzufügen | Suelta para añadir a {project} | Déposez pour ajouter à {project} | {project} projesine eklemek için bırak |
| Sorted into {group} | In „{group}“ einsortiert | Ordenado en «{group}» | Classé dans « {group} » | "{group}" grubuna yerleştirildi |
| Move to … | Verschieben nach … | Mover a… | Déplacer vers… | Şuraya taşı… |
| Rename group | Gruppe umbenennen | Cambiar el nombre del grupo | Renommer le groupe | Grubu yeniden adlandır |
| Other | Sonstiges | Otros | Autres | Diğer |
| Read: {summary} | Gelesen: {summary} | Leído: {summary} | Lu : {summary} | Okundu: {summary} |
| from the mail of {name} | aus der Mail von {name} | del correo de {name} | de l'e-mail de {name} | {name} adlı kişinin e-postasından |
| made in the chat | im Chat erstellt | creado en el chat | créé dans le chat | sohbette oluşturuldu |
| {count} attachments | {count} Anhänge | {count} adjuntos | {count} pièces jointes | {count} ek |
| Not added: {name} ({reason}) | Nicht übernommen: {name} ({reason}) | No añadido: {name} ({reason}) | Non ajouté : {name} ({reason}) | Eklenmedi: {name} ({reason}) |
| Not read yet | Noch nicht gelesen | Aún no leído | Pas encore lu | Henüz okunmadı |
| Read now | Jetzt lesen | Leer ahora | Lire maintenant | Şimdi oku |
| You had many files read in a short time. Try again later. | Du hast in kurzer Zeit viele Dateien lesen lassen. Versuch es später noch einmal. | Has hecho leer muchos archivos en poco tiempo. Inténtalo más tarde. | Vous avez fait lire beaucoup de fichiers en peu de temps. Réessayez plus tard. | Kısa sürede çok sayıda dosya okuttun. Daha sonra tekrar dene. |
| Your mail program did not hand over the mail. Drag it to the desktop first, then drop the file here. | Dein Mail-Programm hat die Mail nicht übergeben. Zieh sie zuerst auf den Schreibtisch und dann die Datei hierher. | Tu programa de correo no ha entregado el mensaje. Arrástralo primero al escritorio y suelta aquí el archivo. | Votre logiciel de messagerie n'a pas transmis l'e-mail. Faites-le d'abord glisser sur le bureau, puis déposez le fichier ici. | E-posta programın iletiyi aktarmadı. Önce masaüstüne sürükle, sonra dosyayı buraya bırak. |
| This project uses only what is in it. Your personal memories stay out. | Dieses Projekt nutzt nur, was in ihm liegt. Deine persönlichen Erinnerungen bleiben draußen. | Este proyecto solo usa lo que hay en él. Tus recuerdos personales se quedan fuera. | Ce projet n'utilise que ce qu'il contient. Vos mémoires personnelles restent en dehors. | Bu proje yalnızca içindekileri kullanır. Kişisel anıların dışarıda kalır. |
| How the AI should answer in this project | So soll die KI in diesem Projekt antworten | Cómo debe responder la IA en este proyecto | Comment l'IA doit répondre dans ce projet | Yapay zekâ bu projede nasıl yanıt vermeli |
| Add a note … | Notiz hinzufügen … | Añadir una nota… | Ajouter une note… | Not ekle… |
| Export | Exportieren | Exportar | Exporter | Dışa aktar |
| Download as calendar file | Als Kalenderdatei herunterladen | Descargar como archivo de calendario | Télécharger comme fichier d'agenda | Takvim dosyası olarak indir |
| With its title, time, place, details and contact. | Mit Titel, Zeit, Ort, Details und Kontakt. | Con su título, hora, lugar, detalles y contacto. | Avec son titre, son heure, son lieu, ses détails et son contact. | Başlığı, saati, yeri, ayrıntıları ve ilgili kişisiyle. |
| Drop a calendar file here to add its dates | Kalenderdatei hierher ziehen, um ihre Termine hinzuzufügen | Suelta aquí un archivo de calendario para añadir sus citas | Déposez ici un fichier d'agenda pour ajouter ses rendez-vous | Randevularını eklemek için bir takvim dosyasını buraya bırak |
| Invite | Einladen | Invitar | Inviter | Davet et |
| Model | Modell | Modelo | Modèle | Model |
| Which model answers in this project | Welches Modell in diesem Projekt antwortet | Qué modelo responde en este proyecto | Quel modèle répond dans ce projet | Bu projede hangi model yanıt verir |
| Each person's own model | Das eigene Modell jeder Person | El modelo propio de cada persona | Le modèle de chaque personne | Herkesin kendi modeli |
| One model for everyone | Ein Modell für alle | Un modelo para todos | Un seul modèle pour tous | Herkes için tek model |
| Set by {name} for this project | Von {name} für dieses Projekt festgelegt | Fijado por {name} para este proyecto | Défini par {name} pour ce projet | {name} tarafından bu proje için belirlendi |
| {name} set a model for this project that your account may not use. | {name} hat für dieses Projekt ein Modell festgelegt, das dein Konto nicht nutzen darf. | {name} ha fijado para este proyecto un modelo que tu cuenta no puede usar. | {name} a défini pour ce projet un modèle que votre compte ne peut pas utiliser. | {name} bu proje için hesabının kullanamayacağı bir model belirledi. |
| Write to the project … @AI for an answer | Schreib ins Projekt … @KI für eine Antwort | Escribe en el proyecto… @IA para una respuesta | Écrivez dans le projet… @IA pour une réponse | Projeye yaz… yanıt için @YZ |
| Write to everyone | An alle schreiben | Escribir a todos | Écrire à tous | Herkese yaz |
| Keep in step with … | Abgleichen mit … | Mantener al día con… | Garder à jour avec… | Şununla eşitle… |

The rows from "Calendar" on belong to `06` (2026-11-29). Three earlier
rows are no longer painted: "Project memory only", "Project memory and my
memories" (§0 #138) and "More" (§0 #137). "Dates" stays the word for the
items; the tab is "Calendar". "Sources" and "Add source" give way to
"Files" and "New" on the project page.

A native speaker reads the es, fr and tr rows before the first PR that
paints them. The existing read-only line of the question card
(`taskPlan.askReadOnly`) is replaced by "Only {name} can answer this."

**Sentences the model writes** (not UI copy, part of the prompt rules in
`03` §4): the opening line of a wrap-up, the "Still open" list, the refusal
"I can only use the apps of the person who is asking", and a conflict hint
that names the member.

**Words that do not appear on screen:** loop, agentic, run profile,
iteration, token, RAG, vector, index, embedding, grant, payer, quota,
compaction, MCP, relay, wrap-up, agent (on the board), watcher, item,
collection, metric, dashboard. Use: working, step, sources, memory, amount,
budget, summarized, watching for you, what I remember, to confirm.
Since 2026-11-29 also: sync, connector, pin, attachment extraction,
parser, and on the project page "source" (say: file). CalDAV, WebDAV and
OpenProject appear only on the row where that connection is set up. Use:
files, groups, read, keep in step, one model for everyone.

## 5. States

| Surface | Empty | Loading | Error | Flag off |
| ------- | ----- | ------- | ----- | -------- |
| Projects section | "No projects yet" + "New project" | skeleton rows | "Projects could not be loaded" + retry | section absent |
| Sources | "Add files, links or text. Every chat in this project can use them." | row "Reading…" | row "Could not be read" + reason + "Try again" | — |
| Run card | — | "Working" from the first second | "Something went wrong" + what was done + "Try again" | today's bubble |
| Question card | — | — | "Your answer could not be sent" + retry; card stays | — |
| Shared chat | "Shared with me" hidden when empty | — | posting refused: "You can view this chat" | "Can write" not offered |
| My apps in this chat | "You have no connected apps" + link to Apps | — | switch reverts with a toast | menu entry absent |
| Project memory | "Nothing remembered yet" | skeleton | retry | tab absent |
| Project page, board | the chat only, full width; the board appears with the first item | skeleton cards beside the chat | "The board could not be loaded" + retry; the chat still works | today's project page |
| To confirm | card absent | — | "Could not add" + retry; the proposal stays | absent |
| Mail preview | — | "Writing the mail…" | "Not sent" + reason (mailbox expired, address missing) + the copy path | buttons absent |
| Watching for you | card absent | — | the row says "Could not check" + reason | absent |
| Quick-add line | placeholder "Add a task …" / "Add a date …" | the line shows "Adding…" | the text stays in the line + "Could not add" + retry | absent |
| Calendar subscription | — | — | "The address could not be created" + retry | "Add to my calendar" absent |
| "Added · Undo" line | absent when nothing was added | — (arrives after the answer) | nothing shown; the board is unchanged | absent |
| Notifications (settings) | — | — | "Notifications are off for Synaplan on this phone" + how to turn on | section absent; in the browser always absent |
| Files tab | "Drop files anywhere on this page, or press New. Every chat in this project can use them." + "New" | row "Reading…" | row "Could not be read" + reason + "Try again" | the page is absent |
| A drop that brings no file | — | — | the sentence about the mail program (§4) | — |
| Pictures, films, recordings | — | row "Reading…" until its turn in the queue is done | "Could not be read" + reason + "Try again"; over the budget "Not read yet" + "Read now" | — |
| Group of a file | the file stands under "Other" | — | "Could not be moved" + retry; the file stays where it was | — |
| AI tab | the instructions field with its hint | — | "Could not be saved" + retry; the text stays in the field | — |
| AI → Memory | "Nothing noted yet. Say it in the chat, or add a note here." | skeleton | retry | segment absent |
| Calendar file | — | row "Reading…" | "This calendar file could not be read" or "This calendar file has too many dates" | the drop target is absent |
| Export | — | the menu entry says "Preparing…" | "The project is too large for one export. Export one group at a time." | entry absent |
| People tab | "Only you so far" + "Invite" | skeleton rows | retry | tab absent |
| AI → Model | "Each person's own model" is selected | — | "Could not be saved" + retry | segment absent |
| An unanswered message in a group | the composer says "@AI for an answer" | — | — | every message is answered, as today |

## 6. Exit bullets

Every `ota-candidate` step answers these in its PR (UX contract §6):

1. **Found:** where a person finds it without being told.
2. **One way:** it is the only place that does this.
3. **Undo:** how it is undone, in the same place.
4. **Both themes, phone width, keyboard:** walked.
5. **Five locales, no banned word:** checked against §4.
