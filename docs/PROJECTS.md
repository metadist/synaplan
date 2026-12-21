> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution**
> **See also:** [Knowledge Base & RAG](RAG.md) · [Session Files](SESSION_FILES.md) · [Configuration](CONFIGURATION.md#projects-bconfig)

# Projects

> **In this guide:** what a project is, how to fill one with files, how its chats answer from those files, and how an administrator turns projects on.

A project is one place for one undertaking: buying a flat, a sales demo, buying a company, a birthday party. It holds the files and the chats of that undertaking. Every chat in the project answers from the project's files and follows the project's instructions. The AI reads every file, writes one line about it, and sorts it into a group.

A project is not a project-management tool. It has no tasks, dates, Gantt chart or time tracking.

---

## Start a project

1. In the chat sidebar, press **+** next to **Projects**.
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

A project holds up to 500 files (`PROJECTS.MAX_SOURCES`).

---

## Chats in a project

A chat started in a project (**Chats → New chat**) answers from the project's files. Its answer shows the sources it used: open **Show the passage** to read the cited text. A project's chats are listed in the project only, not in the chat history.

**Remove from project** in a chat's menu turns it into a plain chat.

**Sharing a project chat.** Share it like any chat. The person you shared it with sees the answer and opens the passages it cites, but not the rest of your project. When they continue the chat, their copy keeps those sources for as long as your share lasts.

---

## Delete a project

**Delete project** in the project's `⋯` menu deletes the project and its files. When the project has chats, you choose **Keep chats** (they become plain chats) or **Delete chats too**. A deleted project cannot be brought back.

---

## Switches

Projects are on for everyone. An operator turns them off, on for paid plans, or on for administrators only, with `PROJECTS_ENABLED`, or with the stored `BCONFIG` row (`BOWNERID = 0`). The environment wins over the stored value. There is no admin page for these switches yet.

| Setting | Environment | Values |
| ------- | ----------- | ------ |
| `PROJECTS / ENABLED` | `PROJECTS_ENABLED` | `1` on for everyone · `paid` on for paid plans · `admins` on for administrators only · `0` off. Empty follows the stored row. |
| `PROJECTS / BOARD_ENABLED` | `PROJECTS_BOARD_ENABLED` | The project board (tasks, dates, decisions, costs, notes), off by default. `1` on for everyone who has projects · `paid` on for paid plans · `admins` on for administrators only · `0` off. It never reaches further than `PROJECTS_ENABLED`. |
| `FILES / MAIL_ENABLED` | `FEATURE_FILES_MAIL_ENABLED` | `1` (the default) lets projects take `.eml` and `.msg` files. Off, a mail is refused like any unknown file type. |

While the board is on for a person, every answer in one of their project chats is told the confirmed items of the project's board (open and done tasks, dates, decisions and costs), read at the start of the turn. A new chat therefore knows what another chat of the project wrote a moment ago. Proposals and notes are not part of it. `PROJECTS / BOARD_ITEMS_IN_PROMPT` (40) and `PROJECTS / BOARD_PROMPT_MAX_TOKENS` (2000) bound what it adds to a turn.

`paid` means an account on a paid plan (EDU, CORE, PRO, Legacy Pro, Team or Business) and every administrator. An account that pays nothing gets what off gives. An account that leaves its plan keeps its projects and files; they come back when it is on a plan again, and its project chats are listed as plain chats in the meantime. While Stripe billing is not set up (no `STRIPE_SECRET_KEY`, or no price in any `STRIPE_PRICE_*` slot), every paid feature is open and `paid` is everyone; that also holds for an install that sells only through the app stores.

While projects are off, or off for one account, every project route answers `404 feature_not_configured`, the sidebar shows no **Projects**, and a chat that belongs to a project works as a plain chat, without the project's files and instructions.

**Projects** carries a **Beta** note in the sidebar: the feature is new and some things may still change.

All settings: [CONFIGURATION.md → Projects](CONFIGURATION.md#projects-bconfig).

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution**
