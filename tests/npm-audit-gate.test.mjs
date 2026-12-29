import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/npm-audit-gate.sh')

const OUTAGE = 'npm error audit endpoint returned an error'
const FINDING = '3 vulnerabilities (1 moderate, 2 high)'

// Runs the gate in a folder with a lockfile and a fake `npm`. The fake's
// answers are taken in order; the last one repeats.
function audit({ answers, lockfile = true }) {
  const dir = mkdtempSync(join(tmpdir(), 'npm-audit-gate-'))
  const bin = join(dir, 'bin')
  const project = join(dir, 'project')
  spawnSync('mkdir', ['-p', bin, project])
  if (lockfile) {
    writeFileSync(join(project, 'package-lock.json'), '{"lockfileVersion":3,"packages":{}}\n')
  }
  answers.forEach(({ output, status }, index) => {
    writeFileSync(join(dir, `answer-${index + 1}`), `${output}\n`)
    writeFileSync(join(dir, `status-${index + 1}`), `${status}\n`)
  })
  writeFileSync(
    join(bin, 'npm'),
    `#!/bin/sh
printf '%s\\n' "$*" >> '${dir}/calls.log'
n="$(grep -c '' '${dir}/calls.log')"
[ "$n" -le ${answers.length} ] || n=${answers.length}
cat "${dir}/answer-$n"
exit "$(cat "${dir}/status-$n")"
`
  )
  chmodSync(join(bin, 'npm'), 0o755)

  // Started the way the workflow does it, so a lost executable bit or a
  // bashism that `bash <script>` hides would show here.
  const result = spawnSync('bash', [SCRIPT], {
    cwd: project,
    encoding: 'utf8',
    env: { PATH: `${bin}:${process.env.PATH}`, NPM_AUDIT_RETRY_PAUSE_SECONDS: '0' },
  })
  const calls = existsSync(join(dir, 'calls.log'))
    ? readFileSync(join(dir, 'calls.log'), 'utf8').trim().split('\n')
    : []
  return { ...result, calls }
}

const job = (id) => {
  const body = WORKFLOW.split('\njobs:\n')[1]
  const part = body.split(/\n(?=  [a-z0-9-]+:\n)/).find((text) => text.startsWith(`  ${id}:\n`))
  assert.ok(part, `the workflow has no job ${id}`)
  return part
}

test('a clean lockfile passes after one question', () => {
  const result = audit({ answers: [{ output: 'found 0 vulnerabilities', status: 0 }] })
  assert.equal(result.status, 0, result.stderr)
  assert.deepEqual(result.calls, ['audit --omit=dev --audit-level=high'])
  assert.match(result.stdout, /found 0 vulnerabilities/)
})

test('a finding fails at once, with npm’s own status', () => {
  const result = audit({ answers: [{ output: FINDING, status: 1 }] })
  assert.equal(result.status, 1)
  assert.equal(result.calls.length, 1)
  assert.match(result.stdout, /2 high/)
})

test('an advisory API that is down is asked again, and a finding after that still fails', () => {
  const clean = audit({
    answers: [
      { output: OUTAGE, status: 1 },
      { output: 'npm error 503 Service Unavailable', status: 1 },
      { output: 'found 0 vulnerabilities', status: 0 },
    ],
  })
  assert.equal(clean.status, 0, clean.stderr)
  assert.equal(clean.calls.length, 3)

  const finding = audit({
    answers: [
      { output: OUTAGE, status: 1 },
      { output: FINDING, status: 1 },
    ],
  })
  assert.equal(finding.status, 1)
  assert.equal(finding.calls.length, 2)
})

// An advisory is free text. One that names a network error is still a finding.
test('a finding whose advisory names a network error fails at once', () => {
  const report = [
    '# npm audit report',
    '',
    'some-lib  <1.2.3',
    'Severity: high',
    'An unhandled ECONNRESET ends the server - https://github.com/advisories/GHSA-0000-0000-0000',
    'npm warn audit 503 Service Unavailable is how the advisory describes the outcome',
    'node_modules/some-lib',
    '',
    '1 high severity vulnerability',
  ].join('\n')
  const result = audit({ answers: [{ output: report, status: 1 }] })
  assert.equal(result.status, 1)
  assert.equal(result.calls.length, 1)
  assert.doesNotMatch(result.stdout, /registry unavailable/)

  const summaryOnly = audit({
    answers: [{ output: `npm warn audit ETIMEDOUT\n${FINDING}`, status: 1 }],
  })
  assert.equal(summaryOnly.status, 1)
  assert.equal(summaryOnly.calls.length, 1)
})

test('only npm’s own lines say that the advisory API is down', () => {
  const result = audit({
    answers: [{ output: 'postinstall: connect ECONNRESET 10.0.0.1:443', status: 1 }],
  })
  assert.equal(result.status, 1)
  assert.equal(result.calls.length, 1)

  for (const line of [
    'npm error code ECONNRESET',
    'npm ERR! code ETIMEDOUT',
    'npm warn audit 503 Service Unavailable - POST https://registry.npmjs.org/-/npm/v1/security/advisories/bulk',
  ]) {
    const outage = audit({ answers: [{ output: line, status: 1 }] })
    assert.equal(outage.status, 0, line)
    assert.equal(outage.calls.length, 3, line)
  }
})

test('an advisory API that stays down passes with a warning', () => {
  const result = audit({ answers: [{ output: OUTAGE, status: 1 }] })
  assert.equal(result.status, 0, result.stderr)
  assert.equal(result.calls.length, 3)
  assert.match(result.stdout, /^::warning::npm audit registry unavailable after 3 attempts/m)
})

test('a failure that is neither a finding nor an outage fails', () => {
  const result = audit({ answers: [{ output: 'npm error code EJSONPARSE', status: 1 }] })
  assert.equal(result.status, 1)
  assert.equal(result.calls.length, 1)
})

test('a folder without a lockfile is refused before npm is asked', () => {
  const result = audit({
    answers: [{ output: 'found 0 vulnerabilities', status: 0 }],
    lockfile: false,
  })
  assert.equal(result.status, 2)
  assert.deepEqual(result.calls, [])
  assert.match(result.stderr, /no package-lock\.json/)
})

test('the frontend and both Node sidecars run the gate on their own lockfile', () => {
  const run = 'run: bash "$GITHUB_WORKSPACE/scripts/npm-audit-gate.sh"'
  for (const [id, folder] of [
    ['frontend-checks', 'frontend'],
    ['transcriber-sidecar', 'sidecars/synaplan-transcriber'],
    ['voice-sidecar', 'sidecars/synaplan-voice'],
  ]) {
    const body = job(id)
    const step = body
      .split(/\n(?= {6}- name: )/)
      .find((text) => text.startsWith('      - name: Security audit\n'))
    assert.ok(step, `${id} must have a Security audit step`)
    assert.ok(step.includes(`working-directory: ${folder}\n`), `${id} must audit ${folder}`)
    assert.ok(step.includes(run), `${id} must run the gate script`)
    assert.ok(existsSync(join(ROOT, folder, 'package-lock.json')), `${folder} has no lockfile`)
  }
})

test('no job asks npm for advisories outside the gate', () => {
  const lines = WORKFLOW.split('\n').filter(
    (line) => /\bnpm audit\b/.test(line) && !line.trimStart().startsWith('#')
  )
  assert.deepEqual(lines, [])
})
