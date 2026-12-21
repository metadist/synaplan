import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// The backend image copies `backend/` as a whole, and the root .dockerignore
// decides what that is. Test code and test data stay out of it: a published
// image is scanned for malware, and a fixture that imitates an attack is
// reported as one. `backend/tests/Fixtures/mail` holds a mail with an
// executable attached, and that single file had AWS Marketplace reject every
// release that shipped it.
//
// Two folders are the exception, because the application reads them at
// runtime. These tests keep both sides honest: nothing else under
// `backend/tests` reaches the image, what does is plain text, and every
// `tests/` path the application names is one the image has.

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (...parts) => readFileSync(join(ROOT, ...parts), 'utf8')

/** The folders of `backend/tests` the image keeps, and who reads each. */
const SHIPPED = [
  // Corpora of the evaluation commands (`app:search:eval` and its siblings).
  'backend/tests/Eval/',
  // Search results and pages of a research run in the test environment
  // (`when@test` in backend/config/services.yaml); the E2E stack runs it from
  // the built image.
  'backend/tests/Fixtures/research/',
]

/**
 * `tests/` paths in the application that do not have to exist in the image,
 * each with its reason. Keyed by file, then by the path as written.
 */
const NOT_READ_FROM_THE_IMAGE = new Map([
  // Writes a new provider's test into a developer's checkout.
  ['backend/src/AI/Catalog/Scaffold/ProviderScaffolder.php', ['tests/Unit/AI/Provider/']],
])

/** A .dockerignore pattern as a regular expression over a whole path. */
const patternToRegExp = (pattern) => {
  const body = pattern
    .replace(/\/+$/, '')
    .split('**')
    .map((part) =>
      part
        .replace(/[.+^${}()|[\]\\]/g, '\\$&')
        .replace(/\*/g, '[^/]*')
        .replace(/\?/g, '[^/]'),
    )
    .join('.*')
  return new RegExp(`^${body}$`)
}

const parseRules = (text) =>
  text
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '' && !line.startsWith('#'))
    .map((line) => {
      const keep = line.startsWith('!')
      return { keep, pattern: patternToRegExp(keep ? line.slice(1) : line) }
    })

/**
 * Docker's own rule: every pattern is tried in order against the path and
 * each of its parent folders, and the last one that matches decides.
 */
const isIgnored = (rules, path) => {
  const parts = path.split('/')
  const candidates = parts.map((_, index) => parts.slice(0, index + 1).join('/'))
  let ignored = false
  for (const rule of rules) {
    if (candidates.some((candidate) => rule.pattern.test(candidate))) ignored = !rule.keep
  }
  return ignored
}

const tracked = (...paths) =>
  execFileSync('git', ['ls-files', '-z', '--', ...paths], { cwd: ROOT, encoding: 'utf8' })
    .split('\0')
    .filter(Boolean)

const rules = parseRules(read('.dockerignore'))
const shippedTestFiles = tracked('backend/tests').filter((path) => !isIgnored(rules, path))

test('the matcher reads .dockerignore the way Docker does', () => {
  const sample = parseRules(['a/*', '!a/keep', 'a/keep/*', '!a/keep/this', '*.log', '**/tmp'].join('\n'))
  assert.equal(isIgnored(sample, 'a/drop/file.txt'), true)
  assert.equal(isIgnored(sample, 'a/file.txt'), true)
  assert.equal(isIgnored(sample, 'a/keep/other/file.txt'), true)
  assert.equal(isIgnored(sample, 'a/keep/this/deep/file.txt'), false)
  assert.equal(isIgnored(sample, 'b/file.txt'), false)
  // A pattern without a slash is anchored at the context root.
  assert.equal(isIgnored(sample, 'top.log'), true)
  assert.equal(isIgnored(sample, 'b/nested.log'), false)
  assert.equal(isIgnored(sample, 'b/c/tmp/file'), true)
})

test('the image keeps only the test folders the application reads', () => {
  const stray = shippedTestFiles.filter((path) => !SHIPPED.some((prefix) => path.startsWith(prefix)))
  assert.deepEqual(stray, [], 'ignore these in .dockerignore, or list the folder in SHIPPED with its reader')

  for (const prefix of SHIPPED) {
    assert.ok(
      shippedTestFiles.some((path) => path.startsWith(prefix)),
      `${prefix} is listed as shipped but .dockerignore keeps nothing of it`,
    )
  }
})

test('the mail corpus and its attached executable stay out of the image', () => {
  const corpus = tracked('backend/tests/Fixtures/mail')
  assert.ok(corpus.length > 0, 'the mail corpus moved; point this test at its new place')
  assert.deepEqual(
    corpus.filter((path) => !isIgnored(rules, path)),
    [],
  )
})

test('no plugin ships its tests', () => {
  const pluginTests = tracked('plugins').filter((path) => /\/tests?\//i.test(path))
  assert.ok(pluginTests.length > 0, 'no plugin has tests any more; drop this test and its rule')
  assert.deepEqual(
    pluginTests.filter((path) => !isIgnored(rules, path)),
    [],
    'the image copies plugins/ whole; ignore this folder in .dockerignore',
  )
})

test('every test file in the image is plain text', () => {
  // A NUL byte is what separates an executable, an archive or an office file
  // from text, whatever its name says.
  const binary = shippedTestFiles.filter((path) => readFileSync(join(ROOT, path)).includes(0))
  assert.deepEqual(binary, [], 'a binary fixture belongs in a folder the image does not ship')
})

test('every tests/ path the application names exists in the image', () => {
  const sources = tracked('backend/src', 'backend/config', 'backend/bin', 'backend/public').filter((path) =>
    /\.(php|ya?ml)$/.test(path),
  )

  const missing = []
  let named = 0
  for (const file of sources) {
    // Quoted strings only: prose in a comment may name any test it likes.
    for (const [, literal] of read(file).matchAll(/['"]([^'"\n]*)['"]/g)) {
      const found = /(?:^|\/)(tests\/[A-Za-z0-9_./-]*)/.exec(literal)
      if (!found) continue
      const path = found[1]
      if ((NOT_READ_FROM_THE_IMAGE.get(file) ?? []).includes(path)) continue
      named += 1
      const inImage = SHIPPED.some((prefix) => `backend/${path}/`.startsWith(prefix))
      if (!inImage) missing.push(`${file}: ${path}`)
    }
  }

  assert.deepEqual(missing, [], 'the image does not ship these; move the data under a shipped folder')
  // Guards the scan itself: a pattern that stops matching would pass in silence.
  assert.ok(named >= 10, `expected the eval corpora and research fixtures to be found, got ${named}`)
})
