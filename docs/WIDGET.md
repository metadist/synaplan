> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (6/11)**  
> **← Previous:** [4.5 Synaplan Desktop Protocol](DESKTOP.md) · **Next:** [4.7 WhatsApp Business Channel →](WHATSAPP.md)

# Embeddable Website Chat Widget

> **In this guide:** How to embed a Shadow DOM AI chat widget on any website with a single `<script type="module">` tag, configure domain allowlists and styling, control the widget via JavaScript, and hand conversations over to human operators in real time over WebSockets.

Add AI chat to any website with a single script tag.

![Chat Widget Example](images/tour/chat-widget.webp)

## Quick Start

```html
<script type="module">
  import SynaplanWidget from 'https://your-synaplan-instance.com/widget.js'

  SynaplanWidget.init({
    widgetId: 'wdg_abc123'
  })
</script>
```

That's it! A chat button appears on your page.

---

## Features

- **ES Module** with code-splitting (loads only what's needed)
- **Lazy loading** - Button loads first, chat on click
- **Auto-configuration** - Fetches settings from server
- **Customizable** - Colors, position, icons, themes
- **CORS-ready** - Works across domains
- **Rate limited** - Per subscription level
- **Live support** - Human takeover, typing indicators, and operator notifications over WebSockets (Centrifugo)

---

## Live Support (Realtime)

When the realtime layer is enabled (`REALTIME_ENABLED`, default on), the widget upgrades from plain request/response to a live channel:

- **Human takeover** — operators take over a conversation from the AI in the Synaplan **Live Support** view; visitors see operator replies instantly
- **Typing indicators** — both directions, ephemeral (never persisted)
- **Operator notifications** — widget owners get realtime alerts for new sessions/messages

The embedded widget connects to the same Synaplan origin via `/connection/websocket` — no extra CORS or firewall configuration on the host page. AI answer streaming itself still uses SSE; WebSockets carry the live-support events. Architecture and channel details: [REALTIME.md](REALTIME.md).

---

## Configuration Options

```javascript
SynaplanWidget.init({
  // Required
  widgetId: 'wdg_abc123',

  // Appearance
  primaryColor: '#007bff',
  position: 'bottom-right',  // bottom-right, bottom-left
  
  // Behavior
  lazy: true,                // Load chat on click
  autoOpen: false,           // Open chat immediately
  
  // Custom text
  welcomeMessage: 'Hi! How can I help?',
  placeholder: 'Type a message...'
})
```

### Language

The widget's own labels come in English, German, Spanish, French and Turkish. It takes the first of these that names one of them:

1. `?lang=` in the address of the page, for example `?lang=de`. The widget remembers it for later pages under its own key `synaplan_widget_language`, until the page stores another language under `language` (see 2).
2. The key `language` in the page's `localStorage`. The widget only reads it, and ignores a value other than `en`, `de`, `es`, `fr` or `tr`.
3. English.

The widget marks its language on its own root element. It never changes the `lang` attribute of the page or the page's `language` key.

---

## Creating Widgets

1. Log in to Synaplan
2. Go to **Widgets** section
3. Click **Create Widget**
4. Configure appearance and behavior
5. Copy the embed code

### Testing a Widget

**Test** on the widget's card opens the chat as visitors see it. The test is not part of the widget's statistics, export or summaries. Closing it deletes its messages and uploaded files. A test nobody closed (crashed browser) is deleted by the hourly job `app:widget:reap-tests` after 12 hours without a message. The AI usage of a test counts like any other usage, and files the AI generated stay in the owner's file manager.

### Deleting a Widget

Deleting a widget deletes what its visitors left: their chats, the files they uploaded, and the summaries written from those chats. The owner's internal chats of the widget go as well. The dialog says so first; chats that are still needed have to be exported before. This starts right away in the background. The hourly job `app:widget:reap-tests` finishes it, and also deletes the chats of widgets that an earlier release deleted without them; `--dry-run` shows how many sessions that affects. An emptied session row stays for an hour, in case a message was still on its way.

Knowledge files of the widget and files the AI generated stay in the owner's file manager.

### Widget Settings

| Setting | Description |
|---------|-------------|
| Name | Internal identifier |
| Primary Color | Button and header color |
| Position | Screen corner placement |
| Welcome Message | First message shown |
| Domain Whitelist | Allowed embed domains |
| Rate Limits | Messages per session |

---

## Domain Whitelisting

For security, widgets can be restricted to specific domains:

- `example.com` - Exact match
- `*.example.com` - `example.com` and all its subdomains
- Empty = Allow all domains

The list decides which websites may show the widget. The server reads the
site from the `Origin` header the visitor's browser sends, which a web page
cannot change. It is not access control: a program that is not a browser can
send any `Origin` it likes. Do not put anything behind a widget that must stay
secret from the public.

---

## Embed Code Examples

### Basic

```html
<script type="module">
  import SynaplanWidget from 'https://web.synaplan.com/widget.js'
  SynaplanWidget.init({ widgetId: 'wdg_abc123' })
</script>
```

### With Custom Styling

```html
<script type="module">
  import SynaplanWidget from 'https://web.synaplan.com/widget.js'
  
  SynaplanWidget.init({
    widgetId: 'wdg_abc123',
    primaryColor: '#4CAF50',
    position: 'bottom-left',
    welcomeMessage: 'Welcome! Ask me anything about our products.'
  })
</script>
```

### Deferred Loading

```html
<script type="module">
  import SynaplanWidget from 'https://web.synaplan.com/widget.js'
  
  // Initialize later (e.g., after user consent)
  window.startChat = () => {
    SynaplanWidget.init({
      widgetId: 'wdg_abc123',
      autoOpen: true
    })
  }
</script>

<button onclick="startChat()">Start Chat</button>
```

---

## API Methods

```javascript
// Initialize widget
SynaplanWidget.init(config)

// Open chat programmatically
SynaplanWidget.open()

// Close chat
SynaplanWidget.close()

// Toggle chat
SynaplanWidget.toggle()

// Destroy widget
SynaplanWidget.destroy()
```

---

## Events

```javascript
SynaplanWidget.init({
  widgetId: 'wdg_abc123',
  onOpen: () => console.log('Chat opened'),
  onClose: () => console.log('Chat closed'),
  onMessage: (msg) => console.log('Message:', msg)
})
```

---

## Rate Limits

Widgets respect subscription-level limits:

| Level | Messages/Session | Sessions/Day |
|-------|------------------|--------------|
| FREE | 5 | 10 |
| PRO | 20 | 50 |
| TEAM | 50 | 200 |
| BUSINESS | Unlimited | Unlimited |

On top of these the installation counts widget messages per connection per
minute, over all widgets and sessions (`WIDGET_MESSAGE_IP_LIMIT`, default 120,
`0` = off). It stops a script that takes a new session for every message. A
full window answers 429 with `reason: connection_limit_exceeded` and
`retryAfter` in seconds ([details](ADMIN.md#public-chats-guest-trial-and-widgets)).

---

## Building (Development)

```bash
cd frontend
npm run build:widget    # Outputs to dist-widget/
```

To test locally: run E2E widget tests (`npm run test:e2e -- --grep @widget`). The fixture is at `frontend/tests/e2e/fixtures/widget-test.html`.

---

## Troubleshooting

### Widget not appearing

1. Check widgetId is correct
2. Verify domain is whitelisted
3. Check browser console for errors

### CORS errors

1. Ensure `APP_URL` is set correctly in backend
2. Check domain whitelist includes your site

### Styling conflicts

Widget uses Shadow DOM to isolate styles. If issues persist, check for global CSS that might affect the widget container.

---

## Security

- Widget sessions are isolated from main app
- Rate limiting prevents abuse
- Domain whitelisting restricts which websites can embed the widget (not who can call it)
- No user data stored in widget (unless logged in)
- A widget answer never uses the owner's connections (MCP servers, Notion, Confluence, Jira): a link a visitor pastes is read like any public web page, and the widget does not search the web

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations (6/11)**  
> **← Previous:** [4.5 Synaplan Desktop Protocol](DESKTOP.md) · **Next:** [4.7 WhatsApp Business Channel →](WHATSAPP.md)
