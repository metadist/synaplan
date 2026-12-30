import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { loadAllMessages } from '@/i18n/loadAllMessages'
import {
  BUNDLE_PANEL_I18N_NAMESPACES,
  CHROME_I18N_NAMESPACES,
  I18N_NAMESPACES,
  isI18nNamespace,
  NAMESPACE_KEYS,
  type I18nNamespace,
} from '@/i18n/namespaces'

const frontendRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../..')
const srcRoot = resolve(frontendRoot, 'src')

/**
 * de-only leftovers that predate the gated `auth.*` tree (same list as
 * namespaceMap.spec.ts). They load with the auth namespace.
 */
const EXTRA_AUTH_TOP_LEVELS = new Set([
  'login',
  'register',
  'forgotPassword',
  'verifyEmail',
  'emailVerified',
])

function topLevelToNamespace(top: string): I18nNamespace | null {
  for (const namespace of I18N_NAMESPACES) {
    if ((NAMESPACE_KEYS[namespace] as readonly string[]).includes(top)) {
      return namespace
    }
  }
  if (EXTRA_AUTH_TOP_LEVELS.has(top)) {
    return 'auth'
  }
  return null
}

// Static $t('top…') / t("top…") / t(`top…`) calls. The \b keeps DOM/storage
// lookalikes (import('vue'), createElement('div'), getItem('x')) out; the
// captured prefix also covers dynamic tails (t(`bundle.check.${c}`) → bundle).
const T_CALL = /\bt\(\s*['"`]([A-Za-z0-9_]+)/g

function isSkippedSpecifier(specifier: string): boolean {
  return (
    specifier === '@/router' ||
    specifier.startsWith('@/router/') ||
    specifier === '@/i18n' ||
    specifier.startsWith('@/i18n/') ||
    specifier.endsWith('.css')
  )
}

function resolveToFile(sourceFile: string, specifier: string): string | null {
  if (isSkippedSpecifier(specifier)) {
    return null
  }
  const base = specifier.startsWith('@/')
    ? resolve(srcRoot, specifier.slice('@/'.length))
    : resolve(dirname(sourceFile), specifier)
  const candidates = [
    base,
    `${base}.vue`,
    `${base}.ts`,
    resolve(base, 'index.ts'),
    resolve(base, 'index.vue'),
  ]
  for (const candidate of candidates) {
    if (!candidate.startsWith(srcRoot)) {
      continue
    }
    if (
      candidate.endsWith('.d.ts') ||
      candidate.endsWith('.spec.ts') ||
      candidate.includes('/tests/')
    ) {
      continue
    }
    if (existsSync(candidate) && statSync(candidate).isFile()) {
      return candidate
    }
  }
  return null
}

interface ParsedRoute {
  path: string
  componentFile: string
  declared: string[]
  isPublicNoAuth: boolean
}

function parseRoutes(): ParsedRoute[] {
  const routerDir = resolve(srcRoot, 'router')
  const routerFile = resolve(routerDir, 'index.ts')
  // Route tables live in sibling modules (settingsRoutes.ts) as well as index.
  const routerSrc = readdirSync(routerDir)
    .filter((name) => name.endsWith('.ts'))
    .map((name) => readFileSync(resolve(routerDir, name), 'utf8'))
    .join('\n')
  const staticComponents = new Map<string, string>()
  for (const match of routerSrc.matchAll(/import\s+(\w+)\s+from\s*['"]([^'"]+)['"]/g)) {
    staticComponents.set(match[1], match[2])
  }
  const routes: ParsedRoute[] = []
  const chunks = routerSrc.split(/\n(?=\s*\{?\s*path:\s*')/)
  for (const chunk of chunks) {
    const pathMatch = chunk.match(/path:\s*'([^']+)'/)
    if (!pathMatch) {
      continue
    }
    const head = chunk.slice(0, 3000)
    if (/redirect\s*:/.test(head) && !/component\s*:/.test(head)) {
      continue
    }
    let componentFile: string | null = null
    const dynamicComponent = head.match(/component:\s*\(\)\s*=>\s*import\(['"]([^'"]+)['"]\)/)
    if (dynamicComponent) {
      componentFile = resolveToFile(routerFile, dynamicComponent[1])
    } else {
      const identifier = head.match(/component:\s*(\w+)/)
      const specifier = identifier ? staticComponents.get(identifier[1]) : undefined
      if (specifier) {
        componentFile = resolveToFile(routerFile, specifier)
      }
    }
    if (!componentFile) {
      continue
    }
    const declared: string[] = []
    const i18nMatch = head.match(/i18n:\s*\[([^\]]*)\]/)
    if (i18nMatch) {
      for (const match of i18nMatch[1].matchAll(/'([^']+)'/g)) {
        declared.push(match[1])
      }
      if (i18nMatch[1].includes('BUNDLE_PANEL_I18N_NAMESPACES')) {
        declared.push(...BUNDLE_PANEL_I18N_NAMESPACES)
      }
      if (i18nMatch[1].includes('CHROME_I18N_NAMESPACES')) {
        declared.push(...CHROME_I18N_NAMESPACES)
      }
    }
    // Mirror of i18nNamespacesForRoute in router/index.ts.
    const isPublicNoAuth = /public:\s*true/.test(head) && /requiresAuth:\s*false/.test(head)
    routes.push({ path: pathMatch[1], componentFile, declared, isPublicNoAuth })
  }
  return routes
}

function loadedNamespacesFor(route: ParsedRoute): Set<I18nNamespace> {
  const loaded = new Set<I18nNamespace>(['core'])
  for (const entry of route.declared) {
    if (isI18nNamespace(entry)) {
      loaded.add(entry)
    }
  }
  if (!route.isPublicNoAuth) {
    for (const namespace of CHROME_I18N_NAMESPACES) {
      loaded.add(namespace)
    }
  }
  return loaded
}

// `import X from './X.vue'` and `import('./X.vue')`, not `import type`.
const IMPORT = /(?:\bimport\s+(?!type\b)[^'"()]*?\bfrom\s*|\bimport\(\s*)['"]([^'"]+)['"]/g

/** Sidebar, phone menu and header around a page: CHROME_I18N_NAMESPACES. */
const PAGE_FRAME = resolve(srcRoot, 'components/MainLayout.vue')

/** Most pages share most of their files, so each file is read once and not once per page. */
function oncePerFile<T>(read: (file: string) => T): (file: string) => T {
  const known = new Map<string, T>()
  return (file) => {
    if (!known.has(file)) {
      known.set(file, read(file))
    }
    return known.get(file) as T
  }
}

const directImports = oncePerFile((file) =>
  [...readFileSync(file, 'utf8').matchAll(IMPORT)]
    .map((match) => resolveToFile(file, match[1]))
    .filter((imported) => imported !== null)
)

/** The file and all it imports, as far as `follow` goes, each with its importer. */
function importsOf(start: string, follow: (file: string) => boolean): Map<string, string | null> {
  const importedBy = new Map<string, string | null>([[start, null]])
  for (const file of importedBy.keys()) {
    for (const imported of directImports(file)) {
      if (follow(imported) && !importedBy.has(imported)) {
        importedBy.set(imported, file)
      }
    }
  }
  return importedBy
}

const isComponent = (file: string): boolean => file.endsWith('.vue')

/** The view and every component it can render; the frame has a check of its own. */
const componentsOf = (view: string): Map<string, string | null> =>
  importsOf(view, (file) => isComponent(file) && file !== PAGE_FRAME)

/** The frame names many of its texts in composables, such as the links under Library. */
const frameFiles = (): Map<string, string | null> =>
  importsOf(PAGE_FRAME, (file) => isComponent(file) || file.includes('/composables/'))

const APP_SHELL = resolve(srcRoot, 'App.vue')

function importChain(file: string, importedBy: Map<string, string | null>): string {
  const chain: string[] = []
  for (let at: string | null = file; at; at = importedBy.get(at) ?? null) {
    chain.push(shortName(at))
  }
  return chain.join(' < ')
}

// A key that reaches t() by way of a variable: `label: 'config.usage.today'`.
const QUOTED_KEY = /['"`]([A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)['"`]/g

const english = loadAllMessages('en')

function isEnglishText(key: string): boolean {
  let node: unknown = english
  for (const part of key.split('.')) {
    node = (node as Record<string, unknown> | undefined)?.[part]
  }
  return typeof node === 'string'
}

/** The namespaces of the texts a file names. */
const namespacesNamedIn = oncePerFile((file): Set<I18nNamespace> => {
  const src = readFileSync(file, 'utf8')
  const topLevels = [
    ...[...src.matchAll(T_CALL)].map((match) => match[1]),
    ...[...src.matchAll(QUOTED_KEY)]
      .filter((match) => isEnglishText(match[1]))
      .map((match) => match[1].split('.')[0]),
  ]
  return new Set(topLevels.map(topLevelToNamespace).filter((namespace) => namespace !== null))
})

/** Pages that always send the visitor on to another address, so nothing of them renders. */
const NEVER_RENDERED = new Set(['/ai/routing', '/profile'])

/**
 * Texts a page does not load although one of its components names them, each
 * checked by hand. A row is right for a text the page never shows: ConfigView,
 * for example, imports many sections and renders one per route. Delete a row
 * once the page loads the namespace or the text is gone.
 */
const KNOWN_GAPS: Readonly<Record<string, string>> = {
  'src/components/UnsavedChangesBar.vue needs widgets':
    'its preview button is behind a prop that no page sets',
  '/projects/:id needs assistants': 'open: the chat inside a project names these texts',
  '/projects/:id needs config': 'open: the chat inside a project names these texts',
  '/projects/:id needs knowledge': 'open: the chat inside a project names these texts',
}

/** The same for the frame: a text of a file it uses without showing that text. */
const FRAME_GAPS: Readonly<Record<string, string>> = {
  'src/composables/usePinnedAssistant.ts needs assistants':
    'the phone menu takes only goToFreshChat from it, which shows no text',
}

/** The same for the notices App.vue lays over every page. */
const SHELL_GAPS: Readonly<Record<string, string>> = {
  'src/components/projects/ProjectExportDialog.vue needs chat':
    'opens only from a project, and that page has loaded these texts',
}

/**
 * Minimum namespaces of the routes whose texts the check over components
 * cannot see: a panel the page picks from a catalog, or a text named in a .ts
 * file. Each entry names UI its route really renders — shrinking any of them
 * reintroduces raw keys on first paint.
 */
interface ExpectedMinimum {
  path: string
  namespaces: readonly I18nNamespace[]
  reason: string
}

const EXPECTED_MINIMUM: readonly ExpectedMinimum[] = [
  {
    path: '/shared/:lang([a-z]{2})/:token',
    namespaces: ['chat', 'files', 'knowledge', 'auth'],
    reason: 'memory/feedback badges via MessageText (knowledge), demo setup CTA (auth)',
  },
  {
    path: '/shared/:token',
    namespaces: ['chat', 'files', 'knowledge', 'auth'],
    reason: 'memory/feedback badges via MessageText (knowledge), demo setup CTA (auth)',
  },
  {
    path: '/apps/:appId',
    namespaces: ['tools', 'config', 'assistants'],
    reason: 'app panels reuse connection/key labels (config) and the assistant picker (assistants)',
  },
  {
    path: '/tasks',
    namespaces: ['config', 'assistants'],
    reason: 'the card of a task says when its agent runs it, in the words of agentTriggerText.ts',
  },
  {
    path: '/ai/models',
    namespaces: ['config', 'assistants'],
    reason: 'the topics tab shows the same card of a task',
  },
]

function srcFiles(dir: string): string[] {
  const out: string[] = []
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    if (entry.name.startsWith('.')) {
      continue
    }
    const full = resolve(dir, entry.name)
    if (entry.isDirectory()) {
      out.push(...srcFiles(full))
    } else if (
      (entry.name.endsWith('.vue') || entry.name.endsWith('.ts')) &&
      !entry.name.endsWith('.d.ts') &&
      !entry.name.endsWith('.spec.ts')
    ) {
      out.push(full)
    }
  }
  return out
}

function shortName(file: string): string {
  return file.startsWith(`${frontendRoot}/`) ? file.slice(frontendRoot.length + 1) : file
}

/**
 * Dead code, excluded from the dead-key scan: 1,434-line WIP view, unrouted
 * and unimported anywhere (verified 2026-09-20). Its `neuroExplorer.*` keys
 * were never added to the catalog. When this view gets a route, delete this
 * exclusion and add the keys to all five locales + NAMESPACE_KEYS instead.
 */
const EXCLUDED_FROM_DEAD_KEY_SCAN = new Set([resolve(srcRoot, 'views/NeuroExplorerView.vue')])

const routes = parseRoutes()

describe('i18n route coverage', () => {
  it('parses every routed view (guard against router-format drift)', () => {
    const paths = routes.map((route) => route.path)
    for (const expected of ['/', '/login', '/settings/:section', '/shared/:token']) {
      expect(paths, 'route parser missed known routes').toContain(expected)
    }
    expect(paths.length, 'route parser returned suspiciously few routes').toBeGreaterThan(40)
  })

  it('declares only valid namespaces in every meta.i18n', () => {
    const invalid: string[] = []
    for (const route of routes) {
      for (const entry of route.declared) {
        if (!isI18nNamespace(entry)) {
          invalid.push(`${route.path}: ${entry}`)
        }
      }
    }
    expect(invalid, 'typo in meta.i18n — the loader silently drops unknown entries').toEqual([])
  })

  it('uses only top-level keys that exist in the EN catalog', () => {
    const unknown = new Map<string, Set<string>>()
    for (const file of srcFiles(srcRoot)) {
      if (EXCLUDED_FROM_DEAD_KEY_SCAN.has(file)) {
        continue
      }
      const src = readFileSync(file, 'utf8')
      for (const match of src.matchAll(T_CALL)) {
        const top = match[1]
        if (!topLevelToNamespace(top)) {
          if (!unknown.has(top)) {
            unknown.set(top, new Set())
          }
          unknown.get(top)?.add(shortName(file))
        }
      }
    }
    const report = [...unknown.entries()].map(
      ([top, files]) => `${top} (used in ${[...files].sort().join(', ')})`
    )
    expect(report, 'code references top-level keys absent from en — always raw keys').toEqual([])
  })

  it.each([...EXPECTED_MINIMUM])('route $path loads at least $namespaces', (expected) => {
    const route = routes.find((candidate) => candidate.path === expected.path)
    expect(route, `curated contract references unknown route ${expected.path}`).toBeDefined()
    if (!route) {
      return
    }
    const loaded = loadedNamespacesFor(route)
    const missing = expected.namespaces.filter((namespace) => !loaded.has(namespace))
    expect(missing, `route ${route.path} regressed (${expected.reason})`).toEqual([])
  })

  it('loads the texts of the frame on every page that has it', () => {
    const importedBy = frameFiles()
    const needed = new Map<I18nNamespace, string>()
    const settled = new Set(Object.keys(FRAME_GAPS))
    for (const file of importedBy.keys()) {
      for (const namespace of namespacesNamedIn(file)) {
        const gap = `${shortName(file)} needs ${namespace}`
        settled.delete(gap)
        if (!(gap in FRAME_GAPS) && !needed.has(namespace)) {
          needed.set(namespace, importChain(file, importedBy))
        }
      }
    }
    expect([...settled], 'no longer a gap: delete the row from FRAME_GAPS').toEqual([])

    const framed = routes.filter(({ componentFile }) =>
      importsOf(componentFile, isComponent).has(PAGE_FRAME)
    )
    expect(framed.length, 'found suspiciously few pages with the frame').toBeGreaterThan(40)

    const missing = framed.flatMap((route) => {
      const loaded = loadedNamespacesFor(route)
      return [...needed]
        .filter(([namespace]) => !loaded.has(namespace))
        .map(([namespace, chain]) => `${route.path} needs ${namespace} (${chain})`)
    })
    expect(
      missing,
      'raw keys in the sidebar or the phone menu on a fresh load: add the namespace to CHROME_I18N_NAMESPACES, or that list to the meta.i18n of a public page'
    ).toEqual([])
  })

  it('names only core texts in what App.vue lays over every page', () => {
    const importedBy = importsOf(APP_SHELL, isComponent)
    expect(importedBy.size, 'found suspiciously few parts of App.vue').toBeGreaterThan(10)

    const gaps = new Map<string, string>()
    for (const file of importedBy.keys()) {
      for (const namespace of namespacesNamedIn(file)) {
        if (namespace !== 'core') {
          gaps.set(`${shortName(file)} needs ${namespace}`, importChain(file, importedBy))
        }
      }
    }

    const added = [...gaps].filter(([gap]) => !(gap in SHELL_GAPS))
    expect(
      added.map(([gap, chain]) => `${gap} (${chain})`),
      'raw keys on a public page, which loads only its own texts: move these texts to core.json'
    ).toEqual([])
    const settled = Object.keys(SHELL_GAPS).filter((gap) => !gaps.has(gap))
    expect(settled, 'no longer a gap: delete the row from SHELL_GAPS').toEqual([])
  })

  it('loads the texts of every component a page can render', () => {
    const gaps = new Map<string, string>()
    for (const route of routes.filter(({ path }) => !NEVER_RENDERED.has(path))) {
      const loaded = loadedNamespacesFor(route)
      const importedBy = componentsOf(route.componentFile)
      for (const file of importedBy.keys()) {
        for (const namespace of namespacesNamedIn(file)) {
          if (loaded.has(namespace)) {
            continue
          }
          const ofComponent = `${shortName(file)} needs ${namespace}`
          const gap = ofComponent in KNOWN_GAPS ? ofComponent : `${route.path} needs ${namespace}`
          if (gaps.has(gap)) {
            continue
          }
          gaps.set(gap, importChain(file, importedBy))
        }
      }
    }

    const added = [...gaps].filter(([gap]) => !(gap in KNOWN_GAPS))
    expect(
      added.map(([gap, chain]) => `${gap} (${chain})`),
      "raw keys on a fresh load: add the namespace to the route's meta.i18n, or a row to KNOWN_GAPS if the page never shows the text"
    ).toEqual([])
    const settled = Object.keys(KNOWN_GAPS).filter((gap) => !gaps.has(gap))
    expect(settled, 'no longer a gap: delete the row from KNOWN_GAPS').toEqual([])
  })
})
