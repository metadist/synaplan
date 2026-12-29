import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

import {
  GOVULNCHECK,
  PINNED_IMAGE,
  describe,
  judge,
  readMessages,
  scanCommand,
} from '../scripts/go-advisory-gate.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/go-advisory-gate.mjs')

const CONFIG = {
  config: { scanner_name: 'govulncheck', scan_level: 'symbol', scan_mode: 'source' },
}

const osv = (id, summary) => ({ osv: { id, summary } })

// One finding the way govulncheck reports it: the first frame of the trace
// is the vulnerable module, package or function.
const finding = (id, frame, fixed = 'v0.3.7') => ({
  finding: { osv: id, fixed_version: fixed, trace: [frame, { module: 'example.test/app' }] },
})

const TEXT = { module: 'golang.org/x/text', version: 'v0.3.5' }
const STDLIB = { module: 'stdlib', version: 'v1.27.5' }

// The scanner writes indented objects one after the other, not one per line.
const report = (messages) => messages.map((message) => JSON.stringify(message, null, 2)).join('\n')

const IMAGE = `golang:1.27-bookworm@sha256:${'a'.repeat(64)}`

// Runs the gate with a recorded report, or in a module folder with a fake
// `go`. With an image the fake is `docker`, which is what runs the scan then.
function gate({ recorded, go, image, docker } = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'go-advisory-gate-'))
  const bin = join(dir, 'bin')
  mkdirSync(bin)
  const args = [SCRIPT]
  if (recorded !== undefined) {
    writeFileSync(join(dir, 'report.json'), recorded)
    args.push('--report', join(dir, 'report.json'))
  }
  if (image !== undefined) {
    args.push('--image', image)
  }
  for (const [name, fake] of [
    ['go', go],
    ['docker', docker],
  ]) {
    if (!fake) {
      continue
    }
    writeFileSync(join(dir, 'scan.json'), fake.output ?? '')
    writeFileSync(
      join(bin, name),
      `#!/bin/sh
printf '%s\\n' "$*" >> '${dir}/calls.log'
cat '${dir}/scan.json'
exit ${fake.status ?? 0}
`
    )
    chmodSync(join(bin, name), 0o755)
  }
  const result = spawnSync(process.execPath, args, {
    cwd: dir,
    encoding: 'utf8',
    env: { PATH: `${bin}:${process.env.PATH}` },
  })
  const calls = existsSync(join(dir, 'calls.log'))
    ? readFileSync(join(dir, 'calls.log'), 'utf8').trim().split('\n')
    : []
  return { ...result, calls, dir }
}

const job = (id) => {
  const body = WORKFLOW.split('\njobs:\n')[1]
  const part = body.split(/\n(?=  [a-z0-9-]+:\n)/).find((text) => text.startsWith(`  ${id}:\n`))
  assert.ok(part, `the workflow has no job ${id}`)
  return part
}

test('objects written one after the other are read in order', () => {
  const messages = readMessages(
    `${report([CONFIG, osv('GO-1', 'a brace } and a quote \\" in text')])}\n\n{"progress":{"message":"done {"}}\n`
  )
  assert.equal(messages.length, 3)
  assert.equal(messages[0].config.scanner_name, 'govulncheck')
  assert.equal(messages[1].osv.summary, 'a brace } and a quote \\" in text')
  assert.equal(messages[2].progress.message, 'done {')
  assert.deepEqual(readMessages(''), [])
})

test('a report that is cut off or is not JSON is refused', () => {
  const whole = report([CONFIG, osv('GO-1', 'x')])
  assert.throws(() => readMessages(whole.slice(0, -3)), /ends in the middle/)
  assert.throws(() => readMessages(`go: downloading golang.org/x/vuln\n${whole}`), /text outside/)
  assert.throws(() => readMessages('}'), /never opened/)
  assert.throws(() => readMessages('{"config": nope}'), SyntaxError)
})

test('only a called function of a required module blocks', () => {
  const verdict = judge([
    CONFIG,
    osv('GO-2021-0113', 'Out-of-bounds read in golang.org/x/text/language'),
    osv('GO-2022-1059', 'Denial of service via crafted Accept-Language header'),
    finding('GO-2021-0113', TEXT),
    finding('GO-2022-1059', TEXT, 'v0.3.8'),
    finding('GO-2021-0113', { ...TEXT, package: 'golang.org/x/text/language' }),
    finding('GO-2022-1059', { ...TEXT, package: 'golang.org/x/text/language' }, 'v0.3.8'),
    finding('GO-2021-0113', { ...TEXT, package: 'golang.org/x/text/language', function: 'Parse' }),
  ])
  assert.deepEqual(verdict.blocking, [
    {
      id: 'GO-2021-0113',
      module: 'golang.org/x/text',
      version: 'v0.3.5',
      fixed: 'v0.3.7',
      symbol: 'golang.org/x/text/language.Parse',
      summary: 'Out-of-bounds read in golang.org/x/text/language',
    },
  ])
  assert.deepEqual(verdict.toolchain, [])
  // GO-2022-1059 is required and imported, and never called.
  assert.equal(verdict.uncalled, 1)
})

test('a called function of the standard library is a warning, not a block', () => {
  const verdict = judge([
    CONFIG,
    osv('GO-2026-0001', 'Request smuggling in net/http'),
    finding(
      'GO-2026-0001',
      { ...STDLIB, package: 'net/http', receiver: '*Server', function: 'Serve' },
      'v1.27.6'
    ),
    // The same advisory reached through a second call site is one entry.
    finding(
      'GO-2026-0001',
      { ...STDLIB, package: 'net/http', receiver: '*Server', function: 'Serve' },
      'v1.27.6'
    ),
  ])
  assert.deepEqual(verdict.blocking, [])
  assert.equal(verdict.toolchain.length, 1)
  assert.equal(verdict.toolchain[0].symbol, 'net/http.*Server.Serve')
  assert.equal(verdict.uncalled, 0)
})

test('a finding says what to move to', () => {
  assert.equal(
    describe({
      id: 'GO-2021-0113',
      module: 'golang.org/x/text',
      version: 'v0.3.5',
      fixed: 'v0.3.7',
      symbol: 'golang.org/x/text/language.Parse',
      summary: 'Out-of-bounds read',
    }),
    'GO-2021-0113 in golang.org/x/text@v0.3.5, fixed in v0.3.7: Out-of-bounds read (the code calls golang.org/x/text/language.Parse)'
  )
  assert.match(
    describe({ id: 'GO-1', module: 'm', version: 'v1', fixed: '', symbol: 'm.F', summary: '' }),
    /^GO-1 in m@v1, no fixed version yet \(the code calls m\.F\)$/
  )
})

test('text that is not a scanner report is not judged clean', () => {
  assert.throws(() => judge([]), /no config message/)
  assert.throws(() => judge([{ progress: { message: 'x' } }]), /no config message/)
  assert.throws(
    () => judge([CONFIG, { finding: { osv: 'GO-1', trace: [] } }]),
    /GO-1 names no module/
  )
})

test('a recorded report decides the exit status', () => {
  const clean = gate({ recorded: report([CONFIG, finding('GO-2022-1059', TEXT)]) })
  assert.equal(clean.status, 0, clean.stderr)
  assert.match(clean.stdout, /never called: 1\./)
  assert.match(clean.stdout, /No reachable advisory in a required module\./)

  const reachable = gate({
    recorded: report([
      CONFIG,
      osv('GO-2021-0113', 'Out-of-bounds read'),
      finding('GO-2021-0113', {
        ...TEXT,
        package: 'golang.org/x/text/language',
        function: 'Parse',
      }),
      finding('GO-2026-0001', { ...STDLIB, package: 'net/http', function: 'Serve' }, 'v1.27.6'),
    ]),
  })
  assert.equal(reachable.status, 1)
  assert.match(
    reachable.stdout,
    /^::error::GO-2021-0113 in golang\.org\/x\/text@v0\.3\.5, fixed in v0\.3\.7/m
  )
  assert.match(
    reachable.stdout,
    /^::warning::Go standard library: GO-2026-0001 in stdlib@v1\.27\.5/m
  )
  assert.match(reachable.stdout, /Reachable advisories in required modules: 1\./)

  const toolchainOnly = gate({
    recorded: report([
      CONFIG,
      finding('GO-2026-0001', { ...STDLIB, package: 'net/http', function: 'Serve' }),
    ]),
  })
  assert.equal(toolchainOnly.status, 0, toolchainOnly.stderr)
  assert.match(toolchainOnly.stdout, /^::warning::Go standard library/m)

  const broken = gate({ recorded: 'not a report' })
  assert.equal(broken.status, 2)
  assert.match(broken.stderr, /go-advisory-gate: /)
})

test('without a report the pinned scanner runs on the module in the folder', () => {
  const clean = gate({ go: { output: report([CONFIG]) } })
  assert.equal(clean.status, 0, clean.stderr)
  assert.deepEqual(clean.calls, [`run ${GOVULNCHECK} -format json ./...`])
  assert.match(GOVULNCHECK, /^golang\.org\/x\/vuln\/cmd\/govulncheck@v\d+\.\d+\.\d+$/)

  const reachable = gate({
    go: { output: report([CONFIG, finding('GO-2021-0113', { ...TEXT, function: 'Parse' })]) },
  })
  assert.equal(reachable.status, 1)
})

// The job's own Go is the newest patch of the release. The image the binary
// is built from can be an older one, and that is the standard library that
// ships.
test('with an image the scanner runs inside it, on the module mounted read-only', () => {
  const clean = gate({ image: IMAGE, docker: { output: report([CONFIG]) } })
  assert.equal(clean.status, 0, clean.stderr)
  assert.deepEqual(clean.calls, [
    `run --rm --volume ${clean.dir}:/module:ro --workdir /module ${IMAGE} go run ${GOVULNCHECK} -format json ./...`,
  ])

  const old = gate({
    image: IMAGE,
    docker: { output: report([CONFIG, finding('GO-2026-9999', { ...STDLIB, function: 'Parse' })]) },
  })
  assert.equal(old.status, 0, old.stderr)
  assert.match(old.stdout, /^::warning::Go standard library: GO-2026-9999 /m)

  const failed = gate({ image: IMAGE, docker: { output: '', status: 125 } })
  assert.equal(failed.status, 2)
  assert.match(failed.stderr, /govulncheck ended with status 125/)

  assert.deepEqual(scanCommand(undefined, '/module'), [
    'go',
    ['run', GOVULNCHECK, '-format', 'json', './...'],
  ])
})

test('an image that is not named by its digest is refused before anything runs', () => {
  for (const image of [
    'golang:1.27-bookworm',
    '',
    'golang@sha256:abc',
    `--privileged golang@sha256:${'a'.repeat(64)}`,
  ]) {
    const result = gate({ image, docker: { output: report([CONFIG]) } })
    assert.equal(result.status, 2, image)
    assert.deepEqual(result.calls, [], image)
    assert.match(result.stderr, /is not an image named by its digest/, image)
  }
  assert.match(IMAGE, PINNED_IMAGE)
  assert.match(`docker.io/library/golang:1.27-alpine@sha256:${'0'.repeat(64)}`, PINNED_IMAGE)
})

test('a scan that did not run fails the gate', () => {
  const failed = gate({ go: { output: report([CONFIG]), status: 1 } })
  assert.equal(failed.status, 2)
  assert.match(failed.stderr, /govulncheck ended with status 1/)

  const silent = gate({ go: { output: '' } })
  assert.equal(silent.status, 2)
  assert.match(silent.stderr, /no config message/)
})

test('a wrong call is refused', () => {
  for (const args of [
    ['--report'],
    ['report.json'],
    ['--report', 'a', 'b'],
    ['--image'],
    ['--scan', 'x'],
  ]) {
    const result = spawnSync(process.execPath, [SCRIPT, ...args], { encoding: 'utf8' })
    assert.equal(result.status, 2, args.join(' '))
    assert.match(result.stderr, /usage: go-advisory-gate\.mjs/)
  }
})

test('every Go sidecar job runs the gate in its module, after the tests', () => {
  for (const [id, folder] of [
    ['compute-sidecar', 'sidecars/synaplan-compute'],
    ['watchdog-sidecar', 'sidecars/synaplan-watchdog'],
    ['egress-sidecar', 'sidecars/synaplan-egress'],
  ]) {
    const body = job(id)
    const step = body
      .split(/\n(?= {6}- name: )/)
      .find((text) => text.startsWith('      - name: Advisory check\n'))
    assert.ok(step, `${id} must have an Advisory check step`)
    assert.ok(step.includes(`working-directory: ${folder}\n`), `${id} must check ${folder}`)
    assert.ok(
      step.includes(
        'run: node "$GITHUB_WORKSPACE/scripts/go-advisory-gate.mjs" --image "$GO_IMAGE"'
      ),
      `${id} must run the gate script in the image the binary is built from`
    )
    assert.ok(
      step.includes('GO_IMAGE: ${{ steps.go.outputs.image }}\n'),
      `${id} must take that image from the step that read the Dockerfile`
    )
    assert.ok(existsSync(join(ROOT, folder, 'go.mod')), `${folder} is not a Go module`)
    assert.ok(body.indexOf('actions/setup-go@') < body.indexOf('- name: Advisory check'))
  }
})
