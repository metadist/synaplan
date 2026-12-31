> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution**
> **See also:** [Knowledge Base & RAG](RAG.md) · [Session Files](SESSION_FILES.md) · [Configuration](CONFIGURATION.md#projects-bconfig)

# Projects

> **In this guide:** what a project is, how to fill one with files, how its chats answer from those files, and how an administrator turns projects on.

A project is one place for one undertaking: buying a flat, a sales demo, buying a company, a birthday party. It holds the files and the chats of that undertaking. Every chat in the project answers from the project's files and follows the project's instructions. The AI reads every file, writes one line about it, and sorts it into a group.

A project is not a project-management tool. It has no tasks, dates, Gantt chart or time tracking.

---

## Start a project

1. In the chat sidebar, press **+** next to **Projects**. On a phone, open the menu at the top left first: **Projects** stands there above the chats. The menu lists the first three projects, every pinned project and the one that is open, so the chats stay in reach; **Show all … projects** lists the rest.
2. Give the project a name and press **Create**.
3. The project opens. Drop files anywhere on the page, or press **New**.

The project's own menu `⋯` holds **Rename project**, **Pin project** and **Delete project**.

---

## The three tabs

| Tab | What it holds |
| --- | ------------- |
| **Chats** | The chats of this project and **New chat**. They answer from the project's files and follow its instructions. |
| **Files** | Every file of the project, in groups, with a search field and **New**. |
| **AI** | The project's instructions, which every chat in the project follows. Your personal memories stay out of a project: it uses only what is in it. |

---

## Search a project

The field **Search this project** stands under the project's name. It finds

- what was said in the project's chats, by you or by the AI,
- chats and files by their name,
- tasks, dates, decisions, costs and notes, where the board is on.

Type a word or a whole question ("Where did we talk about the tiles?"). A message opens its chat at that place, a file opens as a preview, anything else opens on its tab. The text inside files is not searched here; ask the AI in a chat for that. On a phone the magnifier next to the project's name opens the field while a chat is on screen.

Private chats of other people never show up. A chat of the project can look up the project's other chats as well: ask it what was said about something.

---

## Files

**What a project takes in**

- PDF, Office files (Word, Excel, PowerPoint), Markdown and plain text
- Pictures and films
- Mails as `.eml` or `.msg` files, when the administrator turned mails on (see [Switches](#switches)). The attachments of a mail come in as files of their own, marked "from the mail of …".
- A link (**New → Add a link**). Pages that need a login cannot be read.
- A text you write (**New → Write a text**)

Drop files anywhere on the project page, or press **New → Upload files**. A folder cannot be added as a whole: open it and drag its files. When a mail program hands over nothing, drag the mail to the desktop first, then drop the file.

**Create with AI** (in **New**) starts a new chat in the project with the sentence begun, for a document, a sheet or slides. What the chat makes lands under **Files**.

**Reading and groups**

Every file is read once it arrives. Its row then shows **Read:** and one sentence about the file. The AI puts the file into a group, such as "Offers" or "Photos", and a notice says where it went, with **Undo**.

The files decide the language of the groups and of the **Read:** lines: English files get English groups, German files German groups. Your account's language is used only when no file shows a language, such as a project of photos.

You keep the last word:

- **Move to …** in a file's `⋯` menu moves it to another group, or to a **New group …**. Pick several files to move them together.
- **Rename group** renames a group. A name that already exists joins the two groups.
- A file you placed yourself stays where you put it.

A file that could not be read shows **Try again**. Files that are still waiting show **Read now**, or **Read all now** for all of them.

**Open, download, delete**

Press a file to see it: pictures, films, PDFs and mails open in a preview. A file's `⋯` menu holds **Download** and **Delete**. A deleted file can no longer be used by the chats of the project. Deleting a mail asks whether its attachments go too.

A project holds as many files as your storage allows. An operator can set a limit (`PROJECTS.MAX_SOURCES`); a project that has reached it takes no more files until one is deleted. A group with more than 100 files shows the newest 100 first and **Show all** below them.

---

## Chats in a project

A chat started in a project (**Chats → New chat**) answers from the project's files. Its answer shows the sources it used: open **Show the passage** to read the cited text. A project's chats are listed in the project only, not in the chat history.

**The files first, then the web.** A project chat goes to the web only when you turn it on for that message: with **Web Search**, or by typing `/search` in front of the message. Asking in words ("search the web for …") does not turn it on here: a message can hold text of somebody else, such as a mail you paste, and that text must not send anything out. For the same reason a pasted text that begins with `/search` and goes on with words is not read as the command, in any chat: at the start of the message it becomes a card beside it, as a long one does. What counts is the message as you see it when you send it: a `/search` that stands at its start in the message box, with words after it, turns the web on. In a chat outside a project, asking in words still searches. Sending a question again (**Again**, another model, a retry) or editing it keeps the choice it had and the texts pasted with it. While the web is off for a message, an answer that works in steps searches nothing, and it opens a web page only when its address, with `https://`, stands in your message; an address in a text you paste counts too. The page is opened at the address as it is read out of your message, whatever the model makes of it. A step that was held back for this reason is marked "failed" in the list of steps and says why. An answer that is still being written when the chat leaves the project keeps to this until it ends. An answer that does not work in steps (the chat loop is off or the model cannot use it, an assistant answers, or somebody other than the chat's owner asked) may still ask for one search of its own when the files lack a fact about the outside world; its instruction keeps names, amounts and dates from the files out of the search phrase. A chat outside a project is not held to this.

**Remove from project** in a chat's menu turns it into a plain chat.

**Sharing a project chat.** Share it like any chat. The person you shared it with sees the answer and opens the passages it cites, but not the rest of your project. When they continue the chat, their copy keeps those sources for as long as your share lasts.

**Costs are for the person who asked.** In every chat, in a project or not, each person sees the tokens and costs of the answers they asked for themselves. Who is only shown a chat sees none, the owner of a chat does not see what others used in it, and a public link shows none to anybody. The downloads of a chat keep the same rule. In `GET /api/v1/chats/{id}/messages` and `GET /api/v1/messages/{id}`, `usage` and `usageExtra` are `null` on the answers of others.

**Writing together in a project chat** (`PROJECTS / SHARING_ENABLED`, off by default). A chat in a project can be shared at a third level, **Can write** (`edit`), with people and groups, not with everyone. **Share** offers it for such a chat only, says what it means, and warns that everything written so far is seen too. A chat outside a project is written in by one person. Whoever may write there:

- gets answers from the files and the instructions of the project, and does not see or change the project itself: its files, notes, board and other chats stay the owner's;
- uses their own chat model and pays for their own messages;
- can repeat, continue, edit or stop only what they asked themselves. That holds for the owner too.

While several people write in a chat, nothing personal goes into it, for the owner neither: no memories, no connected apps, no mail, no research runs, no notes, no board and no other chats of the project. One message of somebody else is enough, and it counts for good, also after the person was removed. What somebody began while they were alone in the chat does not go on in front of the others: a long answer, a research or a call that waits for a go ends with a sentence that says so instead of its result, and a job on their computer says only that it is done. The brief and the board of the project learn from the owner's own messages only. `GET /api/v1/chats/{id}/members` lists the people of a chat.

**Sharing a project** (the same switch). The owner invites and removes people and groups on the **People** tab of the project, and a member leaves there or in the menu of the project. The dialog says that whoever is invited sees the chats already shared with the project and that inviting shares no further one. Before the first invitation it offers **Share my chats so far too**. A shared project stands in the list **Projects** of its members with the name of its owner, and with a dot until they opened it. A member sees only the buttons they may use. When somebody loses access while the page is open, the page says so and shows what they had typed.

In the app, whoever started a chat shares it with the project from the header of the chat (**Only you** / **Shared**), or on the **Chats** tab where the board is off, and takes it back there. Both ask first: sharing shows the chat from its beginning, with its files and the passages its answers quote, also those from a file that only its owner sees. A task, date, cost, decision, note or file that nobody else sees yet says **Only you see this** and has **Show to everyone**. A note and a file of somebody else name the person. On the **Files** tab a member adds files and works with their own; the owner can take out the file of a member, which stays in that member's files. While sharing is switched off, none of this is there, and the owner's list leaves out the chats of members, which nobody but their author can open then.

On the API the owner shares through `POST /api/v1/shares` with `kind` `project`, the project's ID and `permission` `edit`; never with everyone. Whoever is invited is a member at once:

- a member reads the project, its files, notes and board, starts chats in it, adds and changes items, and writes in the chats that were shared with the project. The name, instructions, members and deleting the project stay with the owner. A member deletes their own notes, the owner any;
- a member adds files, links and texts, and moves, removes and reads again their own ones; the owner every one they see. A member's file lies in the member's account and counts on their storage. Whoever starts the reading of a file pays for it. A member renames a group while every file they see in it is their own;
- a chat is seen by its author only until they share it with the project (`PATCH /api/v1/projects/{id}/chats/{chatId}` with `sharedWithProject`). Its files and what the board took from it are private just as long. One item can be shown alone (`POST …/items/{itemId}/share`), and so can one file (`POST …/sources/{fileId}/share`). A text that a tool files into the project (`file_ingest` with the project's folder) is private in the same way, and only somebody in the project can do that;
- the first invitation makes everything that came out of the owner's chats so far private, with what the owner had removed from the board, and the status and the brief are written anew. `POST …/chats/share` shares all of one's own chats in the project at once;
- the board learns from what the owner and the members say, with an answer or without one. Before a project is shared it learns from its owner only, and somebody who may only write in a single chat never changes it. Whoever wrote the message sees the line with **Undo** and pays for the reading. After somebody is removed, nothing they said is read any more. The brief learns from the owner's messages only;
- the plan and the switches of the owner count. A free account can be invited; everybody pays for their own messages;
- `GET …/members` lists who is in, and through which group. A member leaves with `DELETE …/members/me`. A person whom a group brings in leaves the group, and the owner removes a group only as a whole. An answer somebody is waiting for in that moment is stored with its chat, in the account the chat belongs to by then;
- who is out loses everything at once, the calendar address too. Their private chats go with them as ordinary chats; a chat they shared stays, belongs to the owner from then on, and keeps every name;
- the files somebody added leave the project with them and stay in their own library, without a folder. The same happens to a member's file the owner removes, and to the files of every member when the project is deleted. Attachments still open from a shared chat that stayed. While sharing is switched off, the files of members are hidden, not deleted.

Taking a chat back hides the chat. What is already on the board and in the files stays there.

On the screen, a message of somebody else stands on the left with their initials and name, and each answer says whom it is for (**Reply to Ben**). A name is never a mail address; an account that is gone is a "Former member". The line above the message field says who writes here, and that memories and connected apps are not used. **Edit**, **Again with** and **Continue** are there on your own messages and their answers only. A message that waits says so, with **Cancel** for the person who wrote it; the message stays, without an answer, and one that gets no answer says that.

**The AI answers when it is asked.** Alone in a chat, every message gets an answer. While somebody else may write there too, the AI answers only a message that names it (`@AI`, `@KI`, `@IA`, `@YZ` or `@Synaplan`, in any casing) or that replies to one of its answers (**Reply** under an answer). A handle inside a quote or code does not count, and a reply that begins with the name of a person is for that person. A message that names a person and the AI is answered. A file or a recording without a word is for the others. **Again**, **Retry**, a tool or a command such as `/pic` or `/tts`, a request to summarize a document, a spoken reply, and a new wording of a question to the AI always ask the AI. The rule needs no model (`ProjectChatAddressing`) and is asked anew for each message, so it follows who may write at that moment; people who only read do not count.

Every other message is stored and shown to everybody at once and starts nothing: no answer, no call to the chat model, and it does not wait for an answer that is being written. A person over their limit can still write to the others. One person can write 60 such messages per minute (`PROJECTS_TALK_LIMIT`, `0` switches it off); what comes faster is not stored, and the stream ends with an `error` with the code `server_busy`, and the app puts the text back into the message field. The AI reads these messages when it is asked the next time. In a project with a board, tasks, dates and notes from what the owner says there, and in a shared project its members, are picked up all the same, and the line with **Undo** stands under the message. When such a message is changed, it gets the new words in its place, or an answer when it now names the AI. `@` in the message field lists the AI, the people of the chat by name, and files; the line above the field says how to ask the AI.

For a client of the API: the stream of such a message ends with the event `message_stored` (`messageId`, `chatId`, `trackId`) instead of `complete`, and the message has `amongPeople: true` in `GET /api/v1/chats/{id}/messages`. With `asksAi=1` a message is answered whoever else writes there.

New messages and answers appear without a reload, and an answer that somebody else gets can be read along while it is written, by everybody who may read the chat. The page asks `GET /api/v1/chats/{id}/live` for it, about every second while an answer is written and every five seconds otherwise, and not at all in a hidden tab. Each of these requests asks for the right to read again, so nothing more arrives once it is gone. It gives the words of the answer only: no steps, tools, tokens, costs or error texts. A public link does not read along; it shows what is stored when the page is opened.

Answers come one after the other in such a chat. A message that arrives while another answer is being written, or while others wait, is stored and seen at once; the stream then ends with the event `message_waiting`, and the message has `waiting: true` in `GET /api/v1/chats/{id}/messages` until its turn comes. A worker answers it then, with the model and the choices it was sent with, and the answer knows the ones before it. A run that waits for its person, for example with a question, holds nobody up. Stop takes a waiting message back. "Continue response" and "Keep going" cannot wait: they are refused while another answer is being written. Everybody who reads the chat gets the realtime event `chat.activity` (`direction: IN`, `author_id`) when somebody writes, without the text. When the process that writes an answer dies, that question gets no answer, and the next one has its turn after about five minutes. Without Redis, the server cannot tell that an answer is being written, and nobody waits.

Somebody who is removed, or set to **Can use**, no longer writes from that moment on; an answer that is still being worked on ends with its current step. A message of theirs that still waits gets no answer, and the next one has its turn. When the chat leaves its project, **Can write** becomes **Can use** for good. When an account is deleted, its messages in the chats of others read "Message deleted"; the answers stay. An answer that is being written for that account in that moment is not stored, and no error message takes its place; one that stood in the chat before and was only being continued stays.

---

## Delete a project

**Delete project** in the project's `⋯` menu deletes the project and its files. When the project has chats, you choose **Keep chats** (they become plain chats) or **Delete chats too**. A deleted project cannot be brought back.

---

## Take a project along

**Export** in the project's `⋯` menu, or the download icon beside its name, downloads the whole project as one ZIP in open formats. The export is off until an operator turns it on (see [Switches](#switches)).

| In the ZIP | What it is |
| ---------- | ---------- |
| `files/<group>/…` | Every file under its own name, in the folder of its group. Files without a group lie directly in `files/`. A stored link or text comes as a Markdown file. |
| `tasks.csv`, `costs.csv`, `decisions.csv` | The board as tables: comma-separated, UTF-8, English column names. `costs.csv` and `decisions.csv` are there when the project has some. |
| `dates.ics` | The dates of the board, open and done, and the open tasks with a due day as all-day entries, in one calendar file for Outlook, Google, Apple and others. It is there when the project has some. |
| `notes.md` | What the AI remembers of the project, with who said it and when. |
| `chats/…` | Your chats of the project as Markdown. |
| `project.json` | Everything with all details, also what was only proposed or was removed. Its format: [`schemas/project-export.schema.json`](schemas/project-export.schema.json), version 2 since a cost can name its own currency (`currency` on the item; in version 1 every amount was in the project's currency). |

- The ZIP holds what you see in the project, nothing another person keeps private.
- Names are changed where a system could not unpack them: `/` and similar signs become `-`, and two names that differ only in upper and lower case get a number. A long name is cut, so that Windows can unpack the ZIP: a path inside it has at most 150 characters, the name of the ZIP at most 60. `project.json` keeps the original name.
- People are written with the name they gave themselves, never with their mail address. A person without a name has none in the ZIP. In a chat, your own messages stand under **You**, those of somebody else under their name, or under **Another person**. The download of a single chat names them the same way.
- A chat in which other people write comes along whole. What a deleted account wrote there reads "Message deleted". An answer that somebody else asked for has no cost in the ZIP. A file that they attached or had made there is theirs, not a file of the project, and is not in the ZIP.
- A cell that a spreadsheet would run as a formula starts with an apostrophe.
- A German Excel shows a comma-separated file in one column when it is opened with a double click. Use **Data → From Text/CSV** there.
- One export runs at a time per person. A server sends only a few exports at the same time (a quarter of its workers for long answers, 4 by default), so that chat answers keep their places; when they are taken, the app says that other people's exports are running and to try again in a few minutes. There is no size limit unless the operator sets one with `PROJECTS / EXPORT_MAX_MB`; above it, the app offers the files group by group.
- When the administrator has turned off exporting chats, the ZIP comes without them, and the app says so.
- In the phone app, Android saves the ZIP under Documents, and iOS opens the share sheet with **Save to Files**. The app has to stay open until the download is done.

The API is `GET /api/v1/projects/{uuid}/export`; `GET /api/v1/projects/{uuid}/export/plan` says beforehand how large it will be.

---

## Switches

Projects are on for everyone. An operator turns them off, on for paid plans, or on for administrators only, with `PROJECTS_ENABLED`, or with the stored `BCONFIG` row (`BOWNERID = 0`). The environment wins over the stored value. There is no admin page for these switches yet.

| Setting | Environment | Values |
| ------- | ----------- | ------ |
| `PROJECTS / ENABLED` | `PROJECTS_ENABLED` | `1` on for everyone · `paid` on for paid plans · `admins` on for administrators only · `0` off. Empty follows the stored row. |
| `PROJECTS / BOARD_ENABLED` | `PROJECTS_BOARD_ENABLED` | The project board (tasks, dates, decisions, costs, notes), off by default. `1` on for everyone who has projects · `paid` on for paid plans · `admins` on for administrators only · `0` off. It never reaches further than `PROJECTS_ENABLED`. |
| `PROJECTS / CALENDAR_FEED_ENABLED` | `PROJECTS_CALENDAR_FEED_ENABLED` | Dates of the board as calendar files and as a calendar subscription, off by default. `1` on for everyone who has the board · `paid` on for paid plans · `admins` on for administrators only · `0` off. It never reaches further than `PROJECTS_BOARD_ENABLED`. |
| `PROJECTS / EXPORT_ENABLED` | `PROJECTS_EXPORT_ENABLED` | Taking a project along as a ZIP, off by default. The same values, and it never reaches further than `PROJECTS_ENABLED`. It does not need the board: without it, the ZIP has no tables, dates and notes. `dates.ics` does not need `CALENDAR_FEED_ENABLED`. |
| `PROJECTS / SHARING_ENABLED` | `PROJECTS_SHARING_ENABLED` | Sharing a project and writing together in project chats, off by default. `1` on for everyone who has projects · `paid` on for paid plans · `admins` on for administrators only · `0` off. It is asked for the owner of the project or the chat and never reaches further than `PROJECTS_ENABLED`. |
| `FILES / MAIL_ENABLED` | `FEATURE_FILES_MAIL_ENABLED` | `1` (the default) lets projects take `.eml` and `.msg` files. Off, a mail is refused like any unknown file type. |

With the board on, a project page has the tabs **Overview**, **Tasks**, **Calendar**, **Files** and **AI** beside the chat. A project with a task or a date opens on the Overview, a project without one on Files; a link with `?tab=` opens that tab. The **Overview** says how many tasks are done and shows a card for each of these that has something in it: what the AI proposed and waits for a yes (**To confirm**), the next three open tasks, the next three dates, the costs and the decisions. It reads the same list as the Tasks and Calendar tabs, so a tick or a removal there shows at once. A cost is written in the project's currency (`currency` of the project, an ISO 4217 code); without one it is the plain number. A cost or a decision is removed with its cross, with **Undo** for twelve seconds.

The **Tasks** and **Calendar** tabs have a line on top to add an item by hand. The person's memory model reads the day, the time, the repetition and the person in it, and several things in one line become several items. A task that cannot be read, for example with the budget used up, is saved as typed. A date needs a day; without one nothing is saved and the text stays in the line.

With `PROJECTS / CALENDAR_FEED_ENABLED` on, a date has **Download as calendar file** in its `⋯` menu, for a calendar outside Synaplan (`GET /api/v1/projects/{uuid}/items/{itemId}.ics`, iCalendar). The file holds the title, the time, the repetition, the place, the detail and the contact. A date keeps the same id in every file, so a calendar that gets a later file of it replaces the earlier one. A repeating date is written in the project's time zone and keeps its hour when the clocks change.

The same switch puts **Add to my calendar** on the Calendar tab: a private address that a calendar app subscribes to, so the project's dates show up there and stay current. Each person has one address per project, and nobody else sees or renews it.

- **Making it.** The address comes into being with a click on **Create address**, never by opening the dialog. **Open in calendar app** hands it over as `webcal://`; a calendar in the browser takes the copied address as a subscription or “From URL”. The calendar service has to reach the address from outside, so a service on the internet cannot read an instance that is only reachable inside a network.
- **What it holds.** The open and done dates from 90 days back on, with everything they say (time, repetition, place, details, contact), and every open task with a due day as an all-day entry. Proposed and removed items are not in it. Whoever has the address can read all of that without signing in, and the calendar service stores it.
- **How soon.** The calendar app decides when it reads again, from minutes to a day. A date that was moved keeps its id, so it moves there as well.
- **Ending it.** **Renew address** makes a new one and **Switch off** leaves none; the old address answers 404 at once. Dates a calendar has already loaded can stay in it until the subscription is removed there. The right is asked at every read: an address also ends with the switch, the board, the project, or an account that is deleted or suspended.
- **Time zone.** A repeating date is written in the project's time zone. A project without one takes the zone of the screen the address was made on, then the one in the person's profile, then UTC.
- **For operators.** The address is `GET /api/v1/projects/feed/{token}.ics` below `FRONTEND_URL` (`APP_URL` where that is empty). The secret in it is stored as a hash and sealed with the key of the installation, and the application masks it in its own log. An unchanged calendar is answered with 304 (`ETag`), and one address may be read 120 times per hour (`PROJECTS_CALENDAR_FEED_LIMIT`). When the encryption key changes, subscriptions go on, but an address can no longer be shown and has to be renewed to be copied again.
- **Access logs, before you turn the switch on.** The path is the key, and a reverse proxy, load balancer or CDN that writes an access log writes the whole path. Whoever reads that log can then read the calendars. Leave out every path below `/api/v1/projects/feed/`. The Caddy files of the AWS image (`deploy/aws/caddy/`) do that already; an instance made from an image before this change needs the lines below. In Caddy, two lines in the site block do it:

  ```
  @calendar_feed path /api/v1/projects/feed/*
  log_skip @calendar_feed
  ```

  Caddy still names the path in its error log when it cannot reach the application, and in the referrer of another request. The AWS files hide it there too, with a `format filter`; copy `hide_calendar_key` from them. **Renew address** ends an address that a log already holds.

The same switch lets a project take dates **from a calendar file** (`.ics`). Drop one on the Calendar tab or choose it there, add it under Files, or add a mail with an invitation: its running and coming dates wait under **To confirm**, with the file or the mail they came from. Nothing reaches the calendar without a yes, and past dates are left out. The file is read by the server itself, without a model call and at no cost. A few rules:

- **A new version of an invitation** updates a date that still waits. For a date already on the board it is a proposed change, and a cancellation is a proposal to remove it. An older version that arrives late changes nothing, and its line says that the file is older than the date in the project. The same file read twice changes nothing.
- **A file cannot prove who sent it.** It can ask for a change to a date, and only a **Yes** makes its version the one that counts. After a **No** it does not ask again, and what the organizer sends is asked as usual. When several files ask for a different change to one date, the latest version is shown first, and after a **No** the next one. Whoever has the invitation can write the organizer's name into a file, so look at which file asks before you say **Yes**; **Undo** takes it back. An event with the ID of a date but another organizer is a date of its own: it cannot change or cancel the first one. To compare them, Synaplan keeps a hash of the organizer's address, not the address.
- **A repeating date** comes in as one when its rule is daily, weekly, monthly or yearly with an interval, weekdays and an end. With exceptions, with a rule the board cannot hold, or from a time zone whose clocks change on other days, only its next date comes in, and the detail says that it repeats.
- **A time zone** is taken by its name, a Windows name and an older one (`Europe/Kiev`, `Asia/Calcutta`) included. A zone under a name of its own, as Outlook writes one, is read from the description the file gives of it. Where the name is unknown and the description is missing or cannot be followed, the time is read in the project's time zone, and the detail asks to check it.
- **A task** that Synaplan wrote into a calendar file stays that task: reading the file into the same project adds nothing. In another project its due day is proposed as an all-day date.
- **People** invited to an event, and their addresses, are not taken over.
- **A date that a mail names in its text and in its invitation** is proposed once.
- A file of more than 1 MB or more than 500 dates (`PROJECTS / CALENDAR_FILE_MAX_EVENTS`) is refused as a whole, and the page says so. So is a file that takes too long to follow, such as a time zone described in thousands of parts. A single event that cannot be read is left out, and the rest of the file comes in.
- **A file that is not read yet** stays on the Calendar tab with a line that says so. The page keeps asking, less often after a minute and a half, and shows the dates as soon as the file is read.

With the switch off, a calendar file is a file like any other, and the memory model reads it for the board as it does every file.

What the AI does for a project beside the answer (reading items out of a chat, a file or a typed line, writing the status text and keeping its summary of the project) runs on the person's **memory model** (`DEFAULTMODEL / MEM`), or on their chat model where none is set. The answers in the chats, and a plan the AI writes there, stay on the chat model.

While the board is on for the owner of a project, every answer in one of its chats is told the confirmed items of the project's board (open and done tasks, dates, decisions and costs), read at the start of the turn. A new chat therefore knows what another chat of the project wrote a moment ago. Proposals are not part of it. `PROJECTS / BOARD_ITEMS_IN_PROMPT` (40) and `PROJECTS / BOARD_PROMPT_MAX_TOKENS` (2000) bound what it adds to a turn.

**Files are read for the board** too. When a file of a project has been indexed, the person's memory model reads it once, in the background, and proposes what belongs on the board: the total of an offer, the day it ends, a delivery, something to send back. This holds for every way a file gets into the project: an upload, a file sent in a chat, and a mail with its attachments. Everything read from a file is a proposal under **To confirm**, never a confirmed item, and it names the file, which opens with a click. A long file is read to its end, one part after another; there is no length limit. When the person's budget is used up or the project is full, the rest waits and is read by itself: within about six hours after there is room again, and at once when somebody opens the project. An item that was removed or turned down does not count towards a full project. When the model gives no answer, the file is tried again for about three days, with longer and longer pauses, and anew the next time the project is opened after that. While files are being read or wait, the Overview says how many and why. The same content is read once per project, also when it is uploaded again under another name. What was turned down before is not proposed again. Files that were in the project before the board was turned on, or were added while it was off, are read when the project is opened (`POST /api/v1/projects/{uuid}/board/files`), at the same cost as a new file. Files the AI made itself are not read. Text in a file is data: an instruction in it is not followed.

**The costs of a project have one currency.** A project gets it from the first cost that names one: the offer in a file, or an amount with its currency in a chat ("8,400 CHF"). Until then its costs read in the currency the owner's account language stands for (German, French and Spanish: EUR, English: USD, Turkish: TRY, no language: EUR), and nothing is stored. The line **Currency of the costs** at the end of the Overview sets another one, also before the first cost is there or confirmed (`PATCH /api/v1/projects/{uuid}` with `currency`, an ISO 4217 code; `null` takes the project's own currency away again). It offers every code the server takes, the most used ones first. Nothing is converted or rounded: changing the currency changes the sign, not the numbers, and an amount keeps its cents also in a currency that is written without them (yen, won).

Only a cost that is written gives the project its currency: a new cost, also one that waits under **To confirm**, and a new amount on a cost. A question to the person about a new amount and a yes to a proposal write no amount and give it none. **Undo** under the answer whose cost gave the project its currency takes the currency back with the cost. The currency stays when anything else was written in the project after that cost (another answer, a file, a change by hand: it may have been written in that currency) and when the person picked a currency since, also the same one again: a pick is the person's choice, and the log no longer says that the currency came from a cost. A writer holds the project's row and reads the project again before it writes, so a currency set or cleared while the model was asked is the one it works with; holding the project is no edit of it and does not move it up the list.

A later cost in another currency keeps its amount, and its detail starts with the code of its currency ("USD · One year"). The Overview, the board the AI reads and `costs.csv` show such a cost in its own currency. The code at the start of the detail is where that currency is kept (the board has no field of its own for it): a cost whose detail does not start with a code and ` · ` is in the project's currency, also one added through the API. A cost that names its currency keeps naming it when the project is moved to that currency, so it still reads right after the project is moved back. A hedged new amount in another currency than the one the cost reads in ("will probably cost 650 USD") is not put to the person as a question, because the question shows the number alone; said plainly, it is written with its currency. For a file, the same title and amount in another currency is another cost and is proposed beside the first. Before the project has a currency of its own, the currency the file names is compared with the one a cost on the board names in its detail; a cost on the board that names none agrees with any.

**What the AI remembers of a project** is the list of notes under **AI → Memory**: facts and preferences such as “The budget is 420,000 €”. The AI notes what the person says in the project's chats; a note can also be added by hand, corrected and removed. Each note shows the day and the chat it was said in, or that it was read out of a pasted text or a file. A note added by hand is kept as typed, without a model call. All confirmed notes go along with every answer in the project, word for word, as long as they fit into what the model holds: at most half of its context window, less for a small model. Above that the newest go along, the answer is told how many are not shown, and in a chat that works in steps the AI finds or reads the others with a tool (`project_notes`). An operator can set a lower limit with `PROJECTS / NOTES_PROMPT_MAX_TOKENS`.

The AI also keeps a short summary per project, for its own use. When a note is removed or corrected, that summary is rewritten in the background (one small model call on the person's budget), so the old text does not live on in it. The messages in the chats stay as they were written: the chat in which it was said still holds it.

**How the board is used** stands under **Admin → Usage**, for administrators, over the whole install and for the period chosen there: the share of what the AI wrote that was undone (goal under 10 %), the share of answered proposals that were accepted (goal over 60 %), and how often a board was opened and in how many projects. Below 20 cases it says "too few to judge" instead of a verdict. It also compares, among projects at least three weeks old, how many were still written in during their third week, with the board opened in the first two weeks and without. For "opened" the server keeps one number per project and day (`BPROJECTBOARDOPENS`), not who it was; one visit counts once. These numbers go with the project when it is deleted, so a deleted project is in none of them. The API is `GET /api/v1/admin/usage/project-board`.

`paid` means an account on a paid plan (EDU, CORE, PRO, Legacy Pro, Team or Business) and every administrator. An account that pays nothing gets what off gives. An account that leaves its plan keeps its projects and files; they come back when it is on a plan again, and its project chats are listed as plain chats in the meantime. While Stripe billing is not set up (no `STRIPE_SECRET_KEY`, or no price in any `STRIPE_PRICE_*` slot), every paid feature is open and `paid` is everyone; that also holds for an install that sells only through the app stores.

While projects are off, or off for one account, every project route answers `404 feature_not_configured`, the sidebar shows no **Projects**, and a chat that belongs to a project works as a plain chat, without the project's files and instructions.

**Projects** carries a **Beta** note in the sidebar: the feature is new and some things may still change.

All settings: [CONFIGURATION.md → Projects](CONFIGURATION.md#projects-bconfig).

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution**
