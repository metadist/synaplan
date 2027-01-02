> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (5/11)**  
> **← Previous:** [5.4 Backend PHP Conventions](PHP_CONVENTIONS.md) · **Next:** [5.6 OpenAPI & Zod Schema Pipeline →](API_PATTERNS.md)

# Frontend Vue & TypeScript Conventions

> **In this guide:** TypeScript and Vue 3 (`<script setup lang="ts">`) standards, CSS design tokens and house classes for buttons/inputs, the Heroicons action map (`FileRowActions.vue`), 5-locale namespace i18n rules, size ratchets, and the chat stream handler architecture.

## TypeScript Standards

- No semicolons
- Single quotes for strings
- 2-space indentation
- Explicit types (no `any`)
- Interfaces for object shapes
- Async/await (not `.then()`)

## Vue Standards

- Composition API with `<script setup>`
- TypeScript required
- Props with interfaces
- Emits with type safety
- No Options API
- All text through `vue-i18n`

## Design System (MUST USE)

Always use CSS variables from `frontend/src/style.css`. **NEVER** use Tailwind colors directly.

### Tokens

| Category | Variables |
|----------|-----------|
| Background | `var(--bg-app)`, `var(--bg-sidebar)`, `var(--bg-chat)`, `var(--bg-card)`, `var(--bg-chip)` |
| Text | `var(--txt-primary)`, `var(--txt-secondary)`, `var(--brand)`, `var(--brand-light)` |
| Ink on a brand fill | `text-on-brand`, in CSS `var(--on-brand)` (white in light, near-black on the light blue of dark and on the near white of OLED) |
| Status | `var(--status-{success,warning,error,neutral,info})`, each with `-muted` and `-text` (see [Status colours](#status-colours)) |

A color class such as `bg-brand/10` takes its name from the `@theme` blocks at the top of `style.css`. Tailwind silently drops a name it does not know, and the element stays without the color; `tests/unit/style/unknownColorClasses.spec.ts` finds these. Write a token that has no such name as `bg-[var(--bg-card)]`.

### Utility Classes

| Class | Purpose |
|-------|---------|
| `surface-card` | Card with subtle shadow |
| `surface-chip` | Pill with border |
| `surface-elevated` | Elevated surface |
| `txt-primary`, `txt-secondary`, `txt-brand` | Text colors. They take a variant (`hover:txt-primary`), but no opacity: the faded ink is `txt-tertiary` |
| `btn-primary` | Primary button |
| `hover-surface` | Hover state |
| `pill`, `pill--active` | Pill buttons |
| `status-pill`, `status-pill--{success,warning,error,neutral,info}` | The one chip for a state (see [Status colours](#status-colours)) |
| `nav-item`, `nav-item--active` | Navigation items |
| `tab-nav`, `tab-nav-item`, `tab-nav-item--active` | Page tab bars (canonical pill style; prefer `TabNav.vue`) |

### House Classes for Buttons, Inputs & Errors

- **Buttons:** Always use a house class plus explicit padding: `btn-primary px-4 py-2.5 text-sm font-medium` (or `btn-secondary` with the same padding; `btn-danger` with its own radius). Do **not** add `rounded-lg` to `.btn-primary` or `.btn-secondary`, and never render an unstyled raw `<button>`.
- **Form controls (`input`, `textarea`, `select`):** Always apply `px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm` and the brand focus ring (`focus:outline-none focus:ring-2 focus:ring-[var(--brand)]`). Layout classes alone render an invisible field. The placeholder needs no class: `--txt-placeholder` colors it. On a touch screen `style.css` makes every field 16px, because Safari on an iPhone zooms into a smaller one; that works through the `--text-*` tokens, so never give a field a plain size (`text-[13px]`, or `font-size: 0.875rem` in a style block).
- **Error copy:** `var(--danger)` is not defined; use `text-sm text-red-600 dark:text-red-400`.
- **Contrast & inheritance:** Both light and dark themes must meet WCAG AA (4.5:1 for text, 3:1 for large text and icons). Never recolor `.pill`, `.txt-secondary`, or `.icon-ghost` from an ancestor selector—overlays and tooltips inside that subtree inherit the overridden ink.
- **Side system bar:** The iPhone Duo shows its clock and battery in a strip at the side of the window. `--edge-bar-left` and `--edge-bar-right` in `style.css` are its width, 0 on every other device. A full-window layer carries `.modal-overlay` or `.edge-safe` (background to the edge, content clear of the strip); something floating at one side carries `.edge-offset-left` or `.edge-offset-right`; a panel placed by a script measures with `usableSpan()`, and a box that a library places against the window (the product tour) goes through `keepOffEdgeBar()`. `tests/unit/style/edgeBar.spec.ts` fails for a new layer without the class.

### Status colours

A state (ready, waiting, failed, off, informational) takes its colours from the
`--status-*` tokens in `style.css`. Light and dark each define them; OLED uses
the dark ones. The chip and the text-only ink meet AA in all three themes.

| State | Chip | Text or icon | Solid fill (bar, dot) |
|-------|------|--------------|-----------------------|
| Success | `status-pill status-pill--success` | `text-[var(--status-success-text)]` | `bg-[var(--status-success)]` |
| Warning | `status-pill status-pill--warning` | `text-[var(--status-warning-text)]` | `bg-[var(--status-warning)]` |
| Error | `status-pill status-pill--error` | `text-[var(--status-error-text)]` | `bg-[var(--status-error)]` |
| Neutral | `status-pill status-pill--neutral` | `text-[var(--status-neutral-text)]` | `bg-[var(--status-neutral)]` |
| Info | `status-pill status-pill--info` | `text-[var(--status-info-text)]` | `bg-[var(--status-info)]` |

- A chip, badge or counter that names a state is a `.status-pill` with one modifier: the `-text` ink on the `-muted` tint. Add `uppercase tracking-wide` or `font-mono` where the content needs it; leave its colours alone.
- Text on a filled bar uses the `-text` token on the `-muted` background. Never put white on a solid status colour or a 500 shade; it misses AA in at least one theme.
- Ink on a brand fill is `text-on-brand`, not `text-white`: in dark the brand is a light blue, in OLED it is near white. `tests/unit/style/brandInk.spec.ts` finds white ink in the class string of the fill; ink on a child, such as an icon, is up to you.
- Error copy keeps the house style above, `text-sm text-red-600 dark:text-red-400`.
- Raw Tailwind status ink (`text-green-600`, `dark:text-amber-400`, …) is frozen per file in `frontend/tests/unit/style/rawColorLedger.json`. A file may lose uses, never gain them. The house error copy is not counted when it is written as the pair `text-red-600 dark:text-red-400`; either class alone is.
- The `@ci` spec `frontend/tests/e2e/tests/contrast.spec.ts` audits the text on Chat, Library, AI settings, Apps, Chat widgets and Statistics in light, dark and OLED, and fails on anything below AA.

### Typography

A heading is larger than the text it heads. The page title is `PageHeader`'s
`h1`; everything under it takes one step of this scale, defined as utilities
in `style.css`:

| Utility | Size / weight | Use it for |
|---------|---------------|------------|
| `PageHeader` | 24 px / 600 | The page title. One per page; never written by hand. |
| `type-section` | 18 px / 600 | A section inside a page: the heading of a settings block, a dashboard panel, a tab's first heading. |
| `type-card` | 16 px / 600 | A card or list-group title, a sub-heading inside a section, the heading of an empty or error state. |
| `type-label` | 12 px / 600, uppercase, `tracking-wide` | Sidebar group labels and small labels over a list or menu. |
| `type-meta` | 12 px / 400 | Dates, sizes, counts and other secondary facts. |

- The utilities set size, line height and weight only. Add the ink as usual: `txt-primary`, `txt-secondary` or a status token. Do not add `font-*` or `text-<size>` next to them.
- Body text is 14 px (`text-sm`); a file name, a person's name or anything a person scans for is body size, not 12 px.
- Readable text is never below 12 px (`text-xs`). A badge or counter is never below 11 px (`text-[11px]`). `text-[9px]` and `text-[10px]` are frozen per file in `frontend/tests/unit/style/smallTextLedger.json`; a file may lose uses, never gain them.
- The level of the tag (`h2`, `h3`) follows the outline of the page, not the size. Peers on one page share a level and a size.
- Dialog titles, the chat answer (`assets/markdown.css`) and big figures on a stat card are outside this scale.
- The surfaces walked in the UX polish track (Apps, Library, Admin dashboard, AI settings and Topics, Statistics, Setup status, Settings, Memories, the sidebar labels) use the scale. Other `h2` and `h3` move to it when their surface is next touched.

### Standard Layout

Always use `<MainLayout>` with a standard container:

```vue
<template>
  <MainLayout>
    <div class="min-h-screen bg-chat p-4 md:p-8 overflow-y-auto scroll-thin">
      <div class="max-w-4xl mx-auto">
        <!-- content -->
      </div>
    </div>
  </MainLayout>
</template>
```

What sits at the top of the screen starts at `var(--app-top-inset)`, not at
`env(safe-area-inset-top)`. On a phone that variable also keeps clear of the
"View as user" pill, which would otherwise cover it.
A dialog starts at `var(--modal-top-inset)`, which keeps clear of the pill on a
wide screen too.

## Iconography (house icon map)

One action ⇒ one glyph, on every surface (U9/U12). The canonical set is
**Heroicons outline 24**: prefer the `@heroicons/vue/24/outline` components,
`heroicons:` Iconify strings where a component cannot be used (dynamic `:icon`
bindings). What the user sees is the glyph — `heroicons:eye` and `EyeIcon` are
the same glyph and both fine; `mdi:eye-outline` next to either of them is the
bug. `mdi:` is reserved for glyphs Heroicons lacks — today that is the
file-type icons behind `previewIconForName()` (`@/services/filePreview.ts`)
and the live-conversation waveform.

| Action | Glyph |
| ------ | ----- |
| Download | `ArrowDownTrayIcon` |
| Print (a chat on paper or as PDF) | `PrinterIcon` |
| Preview / view | `EyeIcon` |
| Edit a document in the office editor | `PencilSquareIcon` |
| Delete | `TrashIcon` (`text-red-400/70 hover:text-red-500`, never the secondary ink) |
| Open in chat | `ChatBubbleLeftRightIcon` |
| Add to a Notion page | `simple-icons:notion` (brand glyph, as on the Notion app tile) |
| Upload | `CloudArrowUpIcon` |
| Search | `MagnifyingGlassIcon` |
| Research | `DocumentMagnifyingGlassIcon` |
| Look deeper (start the research the chat skipped) | `MagnifyingGlassPlusIcon` |
| Close | `XMarkIcon` |
| Share (also a file's public link) | `ShareIcon` |
| Only you see it (a chat, an item or a file in a shared project) | `EyeSlashIcon` |
| Seen by everyone in the project | `UserGroupIcon` |
| Folder / new folder | `FolderIcon` / `FolderPlusIcon` |
| New document (an empty office file for the editor) | `DocumentPlusIcon` |
| Move to a group | `FolderArrowDownIcon` |
| Live conversation | `mdi:waveform` (Heroicons has no waveform; `MicrophoneIcon` stays dictation, `SpeakerWaveIcon` stays spoken replies) |
| End a live conversation | `PhoneXMarkIcon` (`LiveEndButton.vue`; the square stays "stop the answer") |
| Reasoning level (a state, not an action) | `ReasoningLevelIcon.vue`: Lucide's `Brain`, solid in `--brand` up to the level (empty when off, a third at medium, two thirds at high, full at maximum). Heroicons has no brain. The chip shows only the brain; the level stays in its `title` and `aria-label`, and the level list names each one next to its brain |

File rows never hand-roll buttons: `frontend/src/components/files/FileRowActions.vue`
owns the glyphs, order (chat → preview → edit → download → Notion → share → move → delete), density (`p-1.5`,
`w-4 h-4` icons) and delete styling. Callers pass titles, test IDs and handlers
only. A new file-row action extends the component, never a second button set.
Row deletes carry `data-testid="btn-delete"` (E2E deletion journey); keep it stable.

## i18n (Internationalization)

**Always update ALL five locales, in the matching namespace file.** Strings live in `frontend/src/i18n/locales/{en,de,es,fr,tr}/<namespace>.json`. A missing key silently falls back to English (`fallbackLocale: 'en'`), but only after that English namespace chunk is loaded too.

Put a new top-level key in the namespace that already owns its siblings. The map is `NAMESPACE_KEYS` in `frontend/src/i18n/namespaces.ts`:

| File | Top-level keys |
| ---- | -------------- |
| `core.json` | aiLiteracyCard, announcements, biometricLock, branding, common, cookies, error, forceUpdate, header, iap, impersonation, loading, models, native, nav, network, notFound, pageTitles, realtime, search, shared, sidebar, system, unsavedChanges, updates, welcome, welcomeUser |
| `auth.json` | accountDeletion, adminSetup, auth, forcedPasswordChange, guest, localAiDownload, nativeServer, onboarding, setup, setupBanner |
| `chat.json` | approvals, chat, chatError, chatInput, chatMessage, chatShare, chats, commands, companionLinks, incognito, message, messageRefs, modelMix, moderation, processing, promoTips, selfAware, summary, taskPlan |
| `files.json` | fileMention, fileSelection, files, rag, storage, vectorStorage |
| `knowledge.json` | feedback, memories |
| `assistants.json` | assistants, bundle |
| `widgets.json` | liveSupport, widget, widgetSessions, widgets |
| `admin.json` | admin, adminModelStatus, aiInfra, iam, modules, people, platformConnect, providerHelp, statistics |
| `config.json` | config |
| `settings.json` | export, externalLink, limitReached, marketingNews, paywall, profile, settings, subscription, usageTaximeter |
| `tools.json` | aiAccounts, aiProvider, channels, compute, customTools, jobs, linkedPlatforms, mail, mcpServers, messagesGateway, plugins, tools, tours, workflows |

Do not rename existing dotted keys when adding a file — `$t('config.savedTasks.saveAsTask')` must keep working. The embeddable widget only ships `core` + `chat` + `widgets`; never put widget-visible copy in `admin` / `config` / `tools`. Authenticated chrome (sidebar / mobile nav) always loads `CHROME_I18N_NAMESPACES`, so the links under Library, Incoming and Logout never render as raw keys; a public page inside `MainLayout` puts that list into its own `meta.i18n`. Every route declares its namespaces in `meta.i18n`; `tests/unit/i18n/routeCoverage.spec.ts` follows the component imports of every route and fails when one of them names a text the route does not load, does the same for the chrome and the composables it uses, keeps what `App.vue` lays over every page on `core` texts, locks a hand-triaged minimum for what it cannot see (panels from a catalog, texts in composables), and fails on keys absent from the EN catalog.

`tests/unit/i18n/localeParity.spec.ts` still gates full-tree key parity against `localeParityBaseline.json`, a frozen ledger of pre-existing drift. Add an English-only key and the suite fails, naming the key. When you translate a key that is listed in the ledger, remove it from the ledger in the same change — the comparison is exact, so the debt can only shrink.

Never add a new language by editing a picker by hand. `supportedLanguages` and `languageOptions` in `frontend/src/i18n/shared.ts` (re-exported from `@/i18n`) are the single source of truth; every locale switcher derives from them. Switch the UI language through `setLocale()` so the new locale's chunks load before the locale flips.

```vue
<!-- In templates -->
{{ $t('widget.title') }}

<!-- In script -->
const { t } = useI18n()
t('common.save')
```

Common keys: `common.ok`, `common.cancel`, `common.save`, `common.delete`, `common.error`, `common.success`

## File Organization

```
frontend/src/
├── components/MyFeature/
│   ├── MyFeatureList.vue
│   └── MyFeatureItem.vue
├── views/MyFeatureView.vue
├── services/api/myFeatureApi.ts
└── stores/myFeature.ts
```

- **Views**: Orchestrate components
- **Components**: Modular, reusable, under 300 lines
- **Services**: API call logic only
- **Stores**: Pinia state management

### Size ratchet

A file under `src/` has at most 800 lines and a function at most 100,
measured by `tests/unit/architecture/sizeRatchet.spec.ts` (part of
`make -C frontend test`, so of CI). The offenders that existed when the gate
came in are frozen in `sizeRatchetBaseline.json`: an entry may shrink or
disappear, never grow, and a new offender fails. When the test goes red, move
the new code into a composable, a component or a pure function of its own
instead of growing the file that is already too big. After shrinking one,
regenerate the ledger and review the diff (removals and smaller numbers only):

```bash
docker compose exec -T -e UPDATE_SIZE_RATCHET=1 frontend npx vitest run tests/unit/architecture/sizeRatchet.spec.ts
```

A function is keyed `path::outer.inner`. An anonymous callback is named after
the property it is assigned to (`streamAIResponse.onUpdate`), the variable a
call initialises (`useChatsStore`), or else the function it is passed to
(`onMounted`); a repeat gets `#2`, `#3` in source order.

### Chat stream handler

The chat view's stream events are handled in `src/services/chat/stream/`, never
inline in `ChatView.vue`:

- `streamUpdateHandler.ts` builds one dispatch table per audience:
  `createMemberStreamHandler()`, `createGuestStreamHandler()` and
  `createContinueStreamHandler()`. An event of an aborted turn is dropped;
  every other event feeds the progress timeline and then reaches the handler
  registered for its `status`.
- `handlers/` holds one small function per status, grouped by concern:
  `progress`, `content`, `tasks`, `memory` (signed-in only), `guest` (guests
  only), `completion`, `memberError` and `continuation`. A status that only one
  audience receives is registered only in that audience's table, so a guest
  stream can never reach memory code.
- A handler changes nothing directly. Every side effect goes through the
  `StreamTurn` it is given (`streamTurn.ts`): the message, the history store,
  the processing indicator, the run, the usage meter and, for a signed-in turn,
  the memory stores, the chat list and the outcome notices. `ChatView.vue`
  builds the turn and picks the transport; it handles no status itself.
- `paintStreamedAnswer()` turns the accumulated text into message parts;
  `messageUpdates.ts` holds the message changes the handlers share.

A new status is one function in the matching `handlers/` module, registered in
the table of every audience that receives it, with a unit test against the fake
turn in `tests/unit/services/chat/stream/fakeTurn.ts`.
`tests/unit/views/ChatView.stream.spec.ts` replays recorded event sequences
through the mounted chat view and snapshots the resulting messages, so a change
to what a turn renders shows up there.

## UI Patterns

**Dialogs**: Use `useDialog()` composable
```typescript
const { confirm, alert, prompt } = useDialog()
```

**Notifications**: Use `useNotification()`
```typescript
const { success, error, warning } = useNotification()
```

**Modals**: Use `<Teleport to="body">` with backdrop and `surface-card`

**Empty states**: Use `components/common/EmptyState.vue` — one sentence (`title`),
an optional `hint`, and one primary action (`actionLabel` + `to` for a link, or
`@action` for a click). Pass `test-id` / `action-test-id` for E2E. A list that
filters to nothing shows the query and a _Clear search_ action, never a blank card.

```vue
<EmptyState
  :title="$t('files.empty.generatedBody')"
  :action-label="$t('files.empty.generatedAction')"
  to="/"
  test-id="grid-empty"
/>
```

**Page header and help**: Every page starts with `PageHeader`. Pass `tour-id`
when a tour exists for the page; the header then shows the `?` button
(`btn-page-help`) that replays it. Embedded panels (`AppPanelHost`,
`provideEmbeddedPageHeader`) never render a second header.

**Guided tours** (driver.js):

- One definition per area in `src/tours/index.ts`: `{ id, steps: [{ target, stepKey, side }] }`,
  2–6 steps. A step without `target` is centered.
- Targets are `data-tour="…"` attributes on stable elements, never test ids or
  classes. A step whose target is absent (flag off, empty list) is skipped.
- Copy lives in the `tools` namespace under `tours.<id>.<stepKey>.title|body`, in
  all five locales. `tests/unit/tours/registry.spec.ts` checks targets and copy.
- Auto-start: set `meta.tour` on the route; `TourHost` starts it once per account.
  Finished or skipped tours are stored in the profile (`toursSeen`), so they do not
  return on another device. Browser automation (`navigator.webdriver`) never
  auto-starts a tour.
- Non-tour flags that should follow the account (for example the dismissed
  getting-started checklist, `checklist.dismissed`) reuse `markSeen()`.

**Apps directory**: Everything a user connects is an entry in `src/apps/catalog.ts`
(`id`, `category`, `icon`, `available()`, `panel` or `to`). `available()` returning
false removes the card and the `/apps/:appId` URL — no teaser. Connection state
comes from `src/apps/status.ts`; a failed status request means "unknown", never
"connected". Card copy lives under `apps.items.<id>.name|tagline` in `tools`.

## Vue Component Example

```vue
<script setup lang="ts">
import { ref } from 'vue'
import MainLayout from '@/components/layout/MainLayout.vue'

interface Props {
  widgetId: string
  primaryColor?: string
}

const props = withDefaults(defineProps<Props>(), {
  primaryColor: '#007bff'
})

const emit = defineEmits<{
  (e: 'open'): void
  (e: 'close'): void
}>()

const isOpen = ref(false)

function handleOpen() {
  isOpen.value = true
  emit('open')
}
</script>

<template>
  <div class="surface-card p-6">
    <h1 class="text-2xl font-semibold txt-primary mb-1">{{ $t('widget.title') }}</h1>
    <p class="txt-secondary text-sm">{{ $t('widget.description') }}</p>
    <button
      type="button"
      class="btn-primary mt-4 px-4 py-2.5 text-sm font-medium"
      @click="handleOpen"
    >
      {{ $t('actions.open') }}
    </button>
  </div>
</template>
```

## TypeScript Example

```typescript
export interface Widget {
  id: number
  widgetId: string
  name: string
  config: WidgetConfig
  isActive: boolean
}

export async function createWidget(
  name: string,
  config: WidgetConfig
): Promise<Widget> {
  const data = await httpClient<{ widget: Widget }>(
    '/api/v1/widgets',
    {
      method: 'POST',
      body: JSON.stringify({ name, config })
    }
  )
  return data.widget
}
```

## Admin preview

Hide a surface from everyone except admins while it is being tested on production. The gate is code, not a setting.

1. Add the feature id to `AdminPreviewFeature` and `FEATURES` in `frontend/src/composables/useAdminPreview.ts`. Keep that list identical to `App\Service\Feature\AdminPreview::FEATURES`.
2. Gate the surface with `isAdminPreview('my-feature')` (for a `v-if` or a `computed`) or wrap it in `<AdminPreview feature="my-feature">`.
3. On the resource itself, add `<AdminPreview feature="my-feature" badge />`. The badge is a static label, not a button. Its tooltip says that other people cannot see this yet. Copy lives in `common.adminPreview` in all five locales.

`isAdminPreview` reads `useAuthStore().isAdmin` and does not change the auth store. While no feature is listed, `AdminPreviewFeature` is `never`, so a call site left behind after a release fails `vue-tsc`.

Release the feature by removing the id from both lists and every `isAdminPreview` / `<AdminPreview>` that names it, in the same change as the backend markers, then deploy.

## Commands

```bash
make -C frontend lint          # Type check
make -C frontend test          # Run tests
make -C frontend build         # Build app + widget
make -C frontend build-widget  # Build widget only
make -C frontend deps          # Install dependencies
```

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (5/11)**  
> **← Previous:** [5.4 Backend PHP Conventions](PHP_CONVENTIONS.md) · **Next:** [5.6 OpenAPI & Zod Schema Pipeline →](API_PATTERNS.md)
