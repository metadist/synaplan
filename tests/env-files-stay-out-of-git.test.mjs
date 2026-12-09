import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { dirname, isAbsolute, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test from 'node:test'

/**
 * AGENTS.md, "No secrets in git". Keys live in env files, so git holds none
 * of them and no copy of one. This test pins the rules of the root
 * `.gitignore`, lists the few env-named files git may hold, and reads those
 * for a value that looks like a real key.
 */

const root = join(dirname(fileURLToPath(import.meta.url)), '..')

/**
 * The env-named files in git: templates with placeholders, and the two files
 * CI reads. A new template is added here by name, in the pull request that
 * adds it. A file with real values never is.
 */
const TEMPLATES = [
  '.env.example',
  '_devextras/screenvideo/.env.example',
  'backend/.env.example',
  'backend/.env.minimal',
  'backend/.env.test',
  'deploy/quickstart/.env.example',
  'deploy/selfhost.env.example',
  'frontend/.env.example',
  'sidecars/synaplan-transcriber/install/opentalk-docker/synaplan.env.example',
]

/** Names a person or a tool gives an env file or a copy of one. */
const MUST_BE_IGNORED = [
  '.env',
  '.env.local',
  '.env.bak-202612042117',
  '.envrc',
  'backend/.env',
  'backend/.env.bak-202612042117',
  'backend/.env.bak.1',
  'backend/.env.old',
  'backend/.env.orig',
  'backend/.env copy',
  'backend/.env.production',
  'backend/.env.test.local',
  'backend/.env-20261204',
  'frontend/.env.staging',
  'deploy/quickstart/.env',
  'deploy/prod.env',
  'deploy/prod.env.bak',
  'plugins/synascriber/.env.backup',
  'sidecars/synaplan-transcriber/install/opentalk-docker/synaplan.env',
  'docker-compose.yml.bak',
  'docker-compose.yml.bak-20261204',
  'backend/config/services.yaml.orig',
]

const basename = (path) => path.slice(path.lastIndexOf('/') + 1)

const isEnvFile = (path) => /^\.env|\.env$|\.env\./.test(basename(path))

const isBackupCopy = (path) => /\.bak($|[-._])|\.orig$/i.test(basename(path))

/**
 * Shapes of keys that work: a provider's prefix followed by the random part.
 * A placeholder (`sk_test_your_key_here`, `changeme`) matches none of them.
 */
const LIVE_KEY_SHAPES = [
  ['an Anthropic key', /sk-ant-[A-Za-z0-9_-]{20,}/],
  ['an OpenAI key', /\bsk-[A-Za-z0-9_-]*[A-Za-z0-9]{24,}/],
  ['a Groq key', /gsk_[A-Za-z0-9]{30,}/],
  ['a Google key', /AIza[0-9A-Za-z_-]{35}/],
  ['an xAI key', /xai-[A-Za-z0-9]{30,}/],
  ['a Stripe live key', /[spr]k_live_[0-9A-Za-z]{16,}/],
  ['a Stripe test-mode key', /[spr]k_test_[0-9A-Za-z]{16,}/],
  ['a Stripe webhook secret', /whsec_[A-Za-z0-9]{32,}/],
  ['an AWS access key', /AKIA[0-9A-Z]{16}/],
  ['a GitHub token', /gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{20,}/],
  ['a Hugging Face token', /hf_[A-Za-z0-9]{30,}/],
  ['a Slack token', /xox[baprs]-[A-Za-z0-9-]{10,}/],
  ['a Meta access token', /EAA[A-Za-z0-9]{50,}/],
  ['a private key', /-----BEGIN [A-Z ]*PRIVATE KEY-----/],
  ['a signed token', /eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\./],
]

/**
 * The made-up values in the templates that have the shape of a real one,
 * each by its exact text. A word inside a value excuses nothing: a generated
 * secret can hold "Key" by chance, and the test-mode keys Stripe issues start
 * with sk_test_ as these do. A new placeholder is better written so that it
 * cannot be taken for a key (`<your key>`, `changeme`); only when a test
 * needs the shape is its value added here.
 */
const KNOWN_FAKES = new Set([
  'sk_test_fakeKeyForTestSuite000000000000',
  'pk_test_fakeKeyForTestSuite000000000000',
])

/**
 * A value that is one long run of letters and digits: what a generated
 * secret looks like, whoever issued it.
 */
const looksGenerated = (value) =>
  /^[A-Za-z0-9+/_=-]{32,}$/.test(value) && /[0-9]/.test(value) && /[A-Za-z]/.test(value)

/**
 * The value of a dotenv assignment without its quotes and without the
 * comment after it: `"abc" # note` and `abc # note` are both `abc`. A comment
 * must not hide the value in front of it, nor lend it a placeholder word.
 *
 * @param {string} raw everything after the `=`
 */
function dotenvValue(raw) {
  const text = raw.trim()
  const quote = text[0]
  if (quote === '"' || quote === "'") {
    const end = text.indexOf(quote, 1)
    return end === -1 ? text.slice(1) : text.slice(1, end)
  }
  return text.replace(/\s+#.*$/, '')
}

/**
 * What in a template's text looks like a real key, as `line N: what`. The
 * value itself is never part of the message.
 *
 * @param {string} text
 * @returns {string[]}
 */
function liveKeysIn(text) {
  const found = []
  text.split('\n').forEach((line, index) => {
    const assignment = /^\s*#?\s*(?:export\s+)?[A-Za-z_][A-Za-z0-9_]*=(.*)$/.exec(line)
    const value = assignment ? dotenvValue(assignment[1]) : null
    if (value !== null && KNOWN_FAKES.has(value)) {
      return
    }
    for (const [what, shape] of LIVE_KEY_SHAPES) {
      if (shape.test(line)) {
        found.push(`line ${index + 1}: ${what}`)
        return
      }
    }
    if (value !== null && looksGenerated(value)) {
      found.push(`line ${index + 1}: a generated value`)
    }
  })
  return found
}

const trackedFiles = () =>
  execFileSync('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8' })
    .split('\0')
    .filter(Boolean)

/**
 * The ignore rule that decides a path, whether git holds the path or not:
 * `{ source, pattern }`, or null when no rule matches.
 *
 * @param {string} path
 */
function decidingRule(path) {
  const result = spawnSync('git', ['check-ignore', '--no-index', '-v', '--', path], {
    cwd: root,
    encoding: 'utf8',
  })
  const line = result.stdout.trim()
  if (line === '') {
    return null
  }
  const [rule] = line.split('\t')
  const [source, , ...pattern] = rule.split(':')
  return { source, pattern: pattern.join(':') }
}

const isIgnored = (path) => {
  const rule = decidingRule(path)
  return rule !== null && !rule.pattern.startsWith('!')
}

/**
 * Does this ignore file travel with the repository? Only a `.gitignore` that
 * git holds does. The excludes file of this machine, `.git/info/exclude` and
 * a `.gitignore` nobody committed protect this checkout and no other.
 *
 * @param {string} source the file `git check-ignore -v` names
 * @param {Set<string>} tracked the paths git holds
 */
const shipsWithTheRepository = (source, tracked) =>
  !isAbsolute(source) && basename(source) === '.gitignore' && tracked.has(source)

test('an env file and every copy of one is ignored, in any folder', () => {
  const tracked = new Set(trackedFiles())
  for (const path of MUST_BE_IGNORED) {
    const rule = decidingRule(path)
    assert.ok(rule !== null && !rule.pattern.startsWith('!'), `${path} is not ignored`)
    assert.ok(
      shipsWithTheRepository(rule.source, tracked),
      `${path} is ignored only on this machine (${rule.source}), not by a .gitignore that git holds`
    )
  }
})

test('only a .gitignore that git holds counts as a rule of the repository', () => {
  const tracked = new Set(['.gitignore', 'backend/.gitignore'])
  assert.equal(shipsWithTheRepository('.gitignore', tracked), true)
  assert.equal(shipsWithTheRepository('backend/.gitignore', tracked), true)
  // The excludes file of one machine, whatever it is called.
  assert.equal(shipsWithTheRepository('/Users/somebody/.gitignore', tracked), false)
  assert.equal(shipsWithTheRepository('/Users/somebody/.config/git/ignore', tracked), false)
  // In the checkout, and never committed.
  assert.equal(shipsWithTheRepository('scratch/.gitignore', tracked), false)
  assert.equal(shipsWithTheRepository('.git/info/exclude', tracked), false)
})

test('the templates stay in git', () => {
  const tracked = new Set(trackedFiles())
  for (const path of TEMPLATES) {
    assert.ok(tracked.has(path), `${path} is listed as a template and is not in git`)
    assert.ok(!isIgnored(path), `${path} is a template and an ignore rule hides it`)
  }
})

test('git holds no env file besides the templates', () => {
  const held = trackedFiles().filter(isEnvFile).sort()
  assert.deepEqual(
    held,
    [...TEMPLATES].sort(),
    'An env file is in git that is not a listed template. If it holds real values: take it out, ' +
      'rotate every key in it, and tell the owner. If it is a new template: list it in TEMPLATES.'
  )
})

test('git holds no backup copy', () => {
  assert.deepEqual(trackedFiles().filter(isBackupCopy), [])
})

test('no template holds a value that looks like a real key', () => {
  for (const path of TEMPLATES) {
    const found = liveKeysIn(readFileSync(join(root, path), 'utf8'))
    assert.deepEqual(
      found,
      [],
      `${path} holds what looks like a real key. A template has placeholders only. A placeholder ` +
        'that is none: write it so that it cannot be taken for a key (<your key>, changeme).'
    )
  }
})

test('a copied env file is recognised by its values, a template is not', () => {
  // Made up here, in the shape of a real one: no provider issued these.
  const generated = (length) => 'aB3dE6gH9jK2mN5pQ8sT1vW4xY7z'.repeat(4).slice(0, length)
  const copied = [
    'APP_ENV=prod',
    `OPENAI_API_KEY=${['sk', 'proj', generated(40)].join('-')}`,
    `REALTIME_API_KEY=${generated(64)}`,
    `STRIPE_SECRET_KEY=${['sk', 'live', generated(24)].join('_')}`,
    // A comment after the value hides nothing, quoted or not.
    `APP_SECRET=${generated(48)} # change this key before you go live`,
    `JWT_PASSPHRASE="${generated(40)}" # your secret`,
    `WIDGET_SALT='${generated(36)}'   # example`,
    // A word inside a value excuses nothing.
    `REALTIME_API_KEY=${generated(20)}Key${generated(20)}`,
    `WEBHOOK_SIGNING=${generated(18)}test${generated(18)}`,
    // The test-mode keys Stripe issues are keys too.
    `STRIPE_SECRET_KEY=${['sk', 'test', generated(28)].join('_')}`,
    `STRIPE_PUBLISHABLE_KEY=${['pk', 'test', generated(28)].join('_')}`,
  ].join('\n')
  assert.deepEqual(liveKeysIn(copied), [
    'line 2: an OpenAI key',
    'line 3: a generated value',
    'line 4: a Stripe live key',
    'line 5: a generated value',
    'line 6: a generated value',
    'line 7: a generated value',
    'line 8: a generated value',
    'line 9: a generated value',
    'line 10: a Stripe test-mode key',
    'line 11: a Stripe test-mode key',
  ])

  const template = [
    'APP_SECRET=changeme_in_production',
    'OPENAI_API_KEY=',
    'STRIPE_SECRET_KEY=sk_test_your_key_here',
    'STRIPE_SECRET_KEY=sk_test_fakeKeyForTestSuite000000000000',
    'STRIPE_PUBLISHABLE_KEY="pk_test_fakeKeyForTestSuite000000000000" # the fake of the test suite',
    'STRIPE_WEBHOOK_SECRET=whsec_fakeWebhookSecretForTests',
    '#   C2PA_SIGNER_TOKEN=<a long random token>',
    'OIDC_DISCOVERY_URL=http://host.docker.internal:8080/realms/synaplan',
    'APP_SECRET=changeme_in_production # at least 32 characters',
    'REDIS_URL="redis://redis:6379" # the compose service',
  ].join('\n')
  assert.deepEqual(liveKeysIn(template), [])
})
