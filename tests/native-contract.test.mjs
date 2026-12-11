// The web layer runs inside a store binary that was built earlier. What it can
// call there is fixed when that binary is built: the native plugins it bundles
// and the `window.Synaplan*` bridges its bootstrap exposes. A web bundle that
// reaches for anything else finds nothing on an installed app, so such a call
// has to degrade there until a binary with the native half is out.
//
// `frontend/native-contract.json` is the list of that surface. This test keeps
// the list equal to what the code uses, so a new plugin or bridge cannot enter
// the web layer without an edit to that file. The mobile impact policy holds an
// edit to that file back until its pull request is labeled: the approval says
// the new call was checked to degrade on the binaries that are installed. The
// app repository reads the same list to tell what its binary still lacks.

import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

import { classifyFiles, loadPolicy } from '../scripts/mobile-impact.mjs'

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const SOURCE = join(ROOT, 'frontend', 'src')
const CONTRACT_PATH = 'frontend/native-contract.json'
const contract = JSON.parse(readFileSync(join(ROOT, CONTRACT_PATH), 'utf8'))

// Packages that carry native code. A plugin from another vendor has to match
// here before the scan can see it; extend the pattern in the same pull request.
const NATIVE_PACKAGE = /capacitor|capgo|cordova/i

// Globals a native plugin defines instead of the bootstrap. The purchase
// plugin is reached through one, not through an import.
const PLUGIN_GLOBALS = ['CdvPurchase']

// `window.SynaplanX`, `globalThis.SynaplanX`, and the cast form
// `(globalThis as { SynaplanX?: unknown }).SynaplanX`.
const BRIDGE_ACCESS = new RegExp(
  String.raw`(?:\b(?:window|globalThis|self)\s*\??\.|\)\s*\??\.)\s*(Synaplan[A-Z]\w*|${PLUGIN_GLOBALS.join('|')})\b`,
  'g'
)

// `window.Synaplan*` globals that the embeddable web widget defines itself.
// They exist in every browser and are not provided by the native shell.
const WEB_GLOBALS = new Set(['SynaplanWidget', 'SynaplanWidgetFull'])

const sourceFiles = (directory) =>
  readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const path = join(directory, entry.name)
    if (entry.isDirectory()) return sourceFiles(path)
    return /\.(?:ts|tsx|js|mjs|vue)$/.test(entry.name) ? [path] : []
  })

const packageName = (specifier) => {
  const parts = specifier.split('/')
  return specifier.startsWith('@') ? parts.slice(0, 2).join('/') : parts[0]
}

export const scanNativeSurface = (files) => {
  const plugins = new Map()
  const bridges = new Map()
  const remember = (map, key, file) => map.set(key, [...(map.get(key) ?? []), file])

  for (const { path, content } of files) {
    // Static imports, re-exports, dynamic imports, and `typeof import()` types.
    for (const match of content.matchAll(/(?:\bfrom\s*|\bimport\s*\(\s*|\bimport\s+)['"]([^'"]+)['"]/g)) {
      const name = packageName(match[1])
      if (!match[1].startsWith('.') && !match[1].startsWith('@/') && NATIVE_PACKAGE.test(name)) {
        remember(plugins, name, path)
      }
    }
    for (const match of content.matchAll(BRIDGE_ACCESS)) {
      if (!WEB_GLOBALS.has(match[1])) remember(bridges, match[1], path)
    }
  }

  return { plugins, bridges }
}

const scanned = scanNativeSurface(
  sourceFiles(SOURCE).map((path) => ({
    path: relative(ROOT, path),
    content: readFileSync(path, 'utf8')
  }))
)

const hint = (kind, name, files) =>
  `${kind} ${name} is used in ${[...new Set(files)].join(', ')} but is not listed in ${CONTRACT_PATH}. ` +
  'Add it there, and guard the call so that a binary without it degrades instead of breaking.'

test('the scan recognizes every import form and bridge access', () => {
  const { plugins, bridges } = scanNativeSurface([
    {
      path: 'a.ts',
      content: [
        "import { App } from '@capacitor/app'",
        "import type { X } from '@capacitor-community/apple-sign-in'",
        "const { Share } = await import('@capacitor/share')",
        "type F = typeof import('@capacitor/filesystem').Filesystem",
        "import '@capgo/capacitor-updater'",
        "export { Y } from 'cordova-plugin-example/www/y'",
        "import { z } from '@/services/api/nativeCapacitorHelper'",
        "import { local } from './capacitor-local'",
        "import { ref } from 'vue'",
        'const a = (globalThis as { SynaplanCamera?: unknown }).SynaplanCamera',
        'window.SynaplanHaptics?.impact()',
        'globalThis?.SynaplanServer',
        'window.SynaplanWidget?.open()'
      ].join('\n')
    }
  ])

  assert.deepEqual([...plugins.keys()].sort(), [
    '@capacitor-community/apple-sign-in',
    '@capacitor/app',
    '@capacitor/filesystem',
    '@capacitor/share',
    '@capgo/capacitor-updater',
    'cordova-plugin-example'
  ])
  assert.deepEqual([...bridges.keys()].sort(), ['SynaplanCamera', 'SynaplanHaptics', 'SynaplanServer'])
})

test('the contract lists every native plugin the web layer imports', () => {
  for (const [name, files] of scanned.plugins) {
    assert.ok(contract.plugins.includes(name), hint('Native plugin', name, files))
  }
})

test('the contract lists every native bridge the web layer reads', () => {
  for (const [name, files] of scanned.bridges) {
    assert.ok(contract.bridges.includes(name), hint('Native bridge', name, files))
  }
})

test('the contract lists nothing the web layer stopped using', () => {
  // A stale entry would hide the next real addition of the same name.
  assert.deepEqual(contract.plugins.filter((name) => !scanned.plugins.has(name)), [])
  assert.deepEqual(contract.bridges.filter((name) => !scanned.bridges.has(name)), [])
})

test('the contract is sorted and free of duplicates', () => {
  for (const key of ['plugins', 'bridges']) {
    assert.deepEqual(contract[key], [...new Set(contract[key])].sort(), key)
  }
  assert.equal(contract.schemaVersion, 1)
})

test('a change to the contract waits for a decision', () => {
  const change = [{ path: CONTRACT_PATH, status: 'M' }]
  const pending = classifyFiles(change, loadPolicy())
  assert.equal(pending.classification, 'store-required')
  assert.equal(pending.files[0].approval, 'required')
  assert.equal(
    classifyFiles(change, loadPolicy(), { approvedPaths: [CONTRACT_PATH] }).classification,
    'ota-candidate'
  )
})
