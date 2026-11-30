> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (8/11)**  
> **← Previous:** [4.7 WhatsApp Business Channel](WHATSAPP.md) · **Next:** [4.9 Live Voice (Full-Duplex Speech) →](LIVE_VOICE.md)

# Email Channel, IMAP & SMTP Configuration

> **In this guide:** How Synaplan's four email capabilities work together—inbound email webhooks (`smart+keyword@` topic threads), IMAP mailbox handlers, live read-only mailbox search (`email_search`), and outgoing SMTP configuration (`MAILER_DSN` percent-encoding and AWS SES connection keepalive).

---

## How Email Works in Synaplan

Synaplan supports four distinct email flows:

| Flow | Direction | How It Is Configured | Purpose |
| ---- | --------- | -------------------- | ------- |
| **1. Smart Email Webhook (`smart+keyword@`)** | Inbound + Reply | `POST /api/v1/webhooks/email` (or `SYNAPLAN_SCHEDULER_SMART_MAILBOX=1` polling the IMAP mailbox `GMAIL_USERNAME`) | Users email `smart@` or `smart+project@`; each `+keyword` maps to a persistent conversation thread and replies by email. |
| **2. User IMAP Mail Handlers** | Inbound routing | **Manage → Channels → Email** (`InboundEmailHandler`, polled by the scheduler every minute) | Connects a user's or department's IMAP/POP3 mailbox for automated AI triage and routing. |
| **3. Live Mailbox Search (`email_search`)** | Read-only pull during chat | Automatic once an IMAP handler or [Microsoft 365 connection](CONNECTIONS.md#microsoft-365) exists | When you ask *"summarize the latest email from X about Y"*, the multi-task planner searches IMAP and M365 live without storing your inbox on the server. |
| **4. Outgoing SMTP (`MAILER_DSN`)** | Outbound | `MAILER_DSN` in `backend/.env` or `deploy/.env` | Sends verification emails, password resets, email-channel replies, watched-page diffs, and Saved Task deliveries. |

---

## Smart Addressing (`smart+keyword@`)

When a mail relay or the smart-mailbox poller forwards messages to Synaplan, the recipient address controls the conversation context. `SmartEmailHelper` matches `smart@DOMAIN` and `smart+keyword@DOMAIN` for every domain in `SMART_MAILBOX_DOMAINS` (default `synaplan.net,synaplan.com`); replies and the address shown to users use the first one. The examples below use the default domain:

| Recipient Address | Chat Context Created | Typical Use |
| ----------------- | -------------------- | ----------- |
| `smart@synaplan.net` | General email chat | Quick one-off questions |
| `smart+project@synaplan.net` | Dedicated `project` thread | Ongoing project discussions |
| `smart+support@synaplan.net` | Dedicated `support` thread | Customer or team support threads |
| `smart+research@synaplan.net` | Dedicated `research` thread | Long-running research topics |

### Intake & Threading Pipeline

```
Incoming Email → InboundEmailIntake (MIME parse, +keyword extraction, idempotency check)
  ├─ Known sender (matches BUSER.BMAIL) → Uses the account's subscription rate limits
  ├─ Unknown sender                     → Creates/uses an ANONYMOUS user (10 messages/day, max 10/hr spam guard)
  └─ Blacklisted / over limit           → Refused (sender is notified once)
      ↓
EmailConversation (stores message & attachments; audio attachment requests a spoken reply)
      ↓
MessageProcessor (classifies and runs AI turn with thread history)
      ↓
EmailReply (sends reply in the same email thread with generated files & doc links)
```

---

## Setup (Self-Hosted)

### Incoming Email Webhook

Configure your mail server or relay to forward inbound emails to Synaplan's webhook.

The webhook maps the `from` address to an account and answers as that account, so it only accepts mail from the relay of the instance. Send the API key of an **administrator** in `X-API-Key` (create it on the API keys page while signed in as an admin). A request without a key is answered `401`, a key of a non-admin account `403`. Your relay is responsible for the sender address it forwards: check SPF/DKIM/DMARC before you hand a message to Synaplan. The built-in smart-mailbox poller needs no key; it signs its own requests.

```bash
POST /api/v1/webhooks/email
X-API-Key: sk_admin_api_key
Content-Type: application/json

{
  "from": "sender@example.com",
  "to": "smart+topic@synaplan.net",
  "subject": "Question about Q3 numbers",
  "body": "Plain text email body",
  "html": "<p>Optional HTML body</p>",
  "attachments": []
}
```

**Response:**

```json
{
  "success": true,
  "message_id": 456,
  "chat_id": 123
}
```

The answer itself is sent to the sender by email; it is not part of the webhook response.

### Smart-Mailbox Poller: Own Mailbox and Domain

The poller (`SYNAPLAN_SCHEDULER_SMART_MAILBOX=1`) fetches unread mail to `smart@` / `smart+keyword@` from one IMAP mailbox. Without further settings that is Gmail, for `synaplan.net` and `synaplan.com`. Any IMAP provider and domain works with these settings (`backend/.env`, or the admin system config, tab *Inbound Channels*, section *Smart Mail (IMAP)*):

| Setting | Default | Meaning |
|---------|---------|---------|
| `GMAIL_USERNAME` / `GMAIL_PASSWORD` | — | Login of the mailbox (the names stay for compatibility; any provider's login works) |
| `SMART_MAILBOX_IMAP_HOST` | `imap.gmail.com` | IMAP server |
| `SMART_MAILBOX_IMAP_PORT` | `993` (`ssl`), `143` (`starttls`) | IMAP port |
| `SMART_MAILBOX_IMAP_ENCRYPTION` | `ssl` | `ssl` (TLS from the first byte) or `starttls`. There is no plain-text mode, and the server certificate is always checked |
| `SMART_MAILBOX_DOMAINS` | `synaplan.net,synaplan.com` | Accepted recipient domains, comma-separated. The first one is the reply address and the address users see |
| `SMART_MAILBOX_TRUSTED_AUTHSERV_ID` | `mx.google.com` | Server ID of your receiving mail server in its `Authentication-Results` header (see below) |

Example for a mailbox `smart@example.org` at a provider whose receiving server writes `Authentication-Results: mx.example.org; ...`:

```bash
GMAIL_USERNAME=smart@example.org
GMAIL_PASSWORD=...
SMART_MAILBOX_IMAP_HOST=imap.example.org
SMART_MAILBOX_DOMAINS=example.org
SMART_MAILBOX_TRUSTED_AUTHSERV_ID=mx.example.org
```

**Find the server ID:** open the raw source of an email that reached the mailbox from outside and read the topmost `Authentication-Results:` header. The first word after the colon (before the first `;`) is the ID. Your provider must write this header and remove any header with its own ID that arrived with the email (RFC 8601 §5). **A provider that writes no `Authentication-Results` header cannot be used with the poller:** every email stays unanswered, and switching the sender check off would answer forged senders.

An invalid value (a host with spaces or slashes, a port outside 1–65535, an unknown encryption, a domain without a dot) is never replaced by the default: the poller touches no email and logs `Failed to process smart mailbox emails` with the name of the setting.

The poller leaves mail to any other address of the mailbox unread and untouched, so the mailbox can also receive other mail.

### Smart-Mailbox Poller: Which Emails Get an Answer

The poller assigns an email to the account of its `From` address and answers to that address. Anyone can write any `From` address, so the poller answers only when the receiving mail server (`SMART_MAILBOX_TRUSTED_AUTHSERV_ID`, Gmail by default) confirmed the sender in its `Authentication-Results` header:

- DMARC passed for the `From` domain, **or**
- SPF or DKIM passed for the `From` domain itself (or a parent or subdomain of it), and DMARC did not fail.

Only the topmost `Authentication-Results` header counts, and only when it carries the trusted server ID; any other one arrived with the email.

The poller also leaves automatic mail unanswered, so two mail systems never answer each other in a loop: bounces (`Return-Path: <>`), `Auto-Submitted` other than `no`, `Precedence: bulk`, `junk`, `list` or `auto_reply`, mailing lists (`List-Id`, `List-Unsubscribe`), and senders such as `mailer-daemon@` or `no-reply@`.

A refused email gets **no reply**: a reply would reach the forged address. It stays in the mailbox, marked as read, and the backend logs a warning `Smart mailbox left an email unanswered` with the sender and the reason (`unauthenticated_sender`, `automatic_mail` or `no_trusted_verdict`).

**Every email is refused with `no_trusted_verdict`?** No `Authentication-Results` header of the email carries `SMART_MAILBOX_TRUSTED_AUTHSERV_ID`. The log line names the setting and lists the server IDs the email did carry (`authserv_ids_found`), and `app:process-emails` prints them too. Usually the first ID in that list is the one to set, but a sender can put any header into an email: before you set it, confirm in the raw source of a few emails from different senders that this ID is always the topmost one and is a host of your provider. An empty list means the receiving server writes no such header (see above). After fixing the setting, mark the refused emails as unread to have them answered.

**A real sender got no answer?** Their mail domain publishes neither SPF nor DKIM for the address they write from, or their DMARC check fails. They fix it at their mail provider. Publish DMARC with `p=quarantine` or `p=reject` for your own domains, so forged mail in your name is not delivered in the first place.

`SMART_MAILBOX_REQUIRE_AUTHENTICATED_SENDER=0` switches the sender check off (automatic mail stays unanswered). Use it only when a relay in front of the mailbox already checks the sender and rewrites the header.

### Outgoing Email (SMTP)

Configure `MAILER_DSN` in `backend/.env` (or `deploy/.env` in production):

```bash
MAILER_DSN=smtp://user:pass@smtp.example.com:587
```

> **Percent-encode special characters in the username and password.** Because `MAILER_DSN` is parsed as a URL, characters with URL syntax meaning will truncate the password or break host parsing. Replace special characters with their percent codes and leave the rest untouched:
>
> | Character | `$` | `@` | `:` | `/` | `#` | `?` | `%` |
> | --------- | --- | --- | --- | --- | --- | --- | --- |
> | **Encoded** | `%24` | `%40` | `%3A` | `%2F` | `%23` | `%3F` | `%25` |
>
> Synaplan decodes them before authenticating with your SMTP server:
>
> ```bash
> # Example for SMTP password: pa$$:word
> MAILER_DSN=smtp://user:pa%24%24%3Aword@smtp.example.com:587
> ```
>
> Percent-encoding is also mandatory in `deploy/.env`: Docker Compose strips everything from an unescaped `$` onward, and `validate-release.sh` refuses raw `$` values so a deployment never starts with a corrupted SMTP password.

> **AWS SES (and other strict SMTP servers):** SES closes idle connections after ~10 seconds, whereas Symfony Mailer reuses open connections across worker turns and only pings after 100 seconds by default—causing `451 4.4.2 Timeout waiting for data from client`. Append `?ping_threshold=9` so the transport health-checks connections idle for 9+ seconds:
>
> ```bash
> MAILER_DSN=smtp://USER:PASS@email-smtp.eu-west-1.amazonaws.com:587?ping_threshold=9
> ```
>
> In addition, the backend automatically retries a transiently failed send once on a fresh connection (permanent `5xx` rejections are not retried).

---

## Rate Limits Across Channels

Rate limits are shared across Email, WhatsApp, and Web:

| User Level | Messages | Reset Window |
| ---------- | -------- | ------------ |
| `ANONYMOUS` | 10 | Daily (plus max 10 emails/hour spam guard) |
| `NEW` | 20 | Daily |
| `PRO` | 100 | Daily |
| `TEAM` | 500 | Daily |
| `BUSINESS` | Unlimited | — |

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (8/11)**  
> **← Previous:** [4.7 WhatsApp Business Channel](WHATSAPP.md) · **Next:** [4.9 Live Voice (Full-Duplex Speech) →](LIVE_VOICE.md)
