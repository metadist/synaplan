import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/release-tag-superseded.sh')

const THIS = 'a'.repeat(40)
const OTHER = 'b'.repeat(40)
const IMAGE = 'registry.example/app:latest'

function image(...revisions) {
  const platforms = ['linux/amd64', 'linux/arm64']
  return JSON.stringify(
    Object.fromEntries(
      revisions.map((revision, index) => [
        platforms[index],
        { config: { Labels: revision ? { 'org.opencontainers.image.revision': revision } : {} } },
      ]),
    ),
  )
}

// Runs the script with a fake `docker` that prints the given image JSON and a
// fake `gh` that prints the given compare status. The real `jq` is used.
function superseded({ inspect, inspectExit = 0, status = '', ghExit = 0, commit = THIS }) {
  const dir = mkdtempSync(join(tmpdir(), 'tag-superseded-'))
  const ghLog = join(dir, 'gh.log')
  writeFileSync(join(dir, 'inspect.json'), inspect ?? '')
  writeFileSync(
    join(dir, 'docker'),
    `#!/bin/sh\ncat '${join(dir, 'inspect.json')}'\nexit ${inspectExit}\n`,
  )
  writeFileSync(
    join(dir, 'gh'),
    `#!/bin/sh\nprintf '%s\\n' "$*" >> '${ghLog}'\nprintf '%s\\n' '${status}'\nexit ${ghExit}\n`,
  )
  chmodSync(join(dir, 'docker'), 0o755)
  chmodSync(join(dir, 'gh'), 0o755)

  const result = spawnSync('bash', [SCRIPT, IMAGE, commit], {
    encoding: 'utf8',
    env: { PATH: `${dir}:${process.env.PATH}`, GITHUB_REPOSITORY: 'owner/repo' },
  })
  return {
    code: result.status,
    answer: result.stdout.trim(),
    ghCalls: existsSync(ghLog) ? readFileSync(ghLog, 'utf8').trim().split('\n') : [],
  }
}

test('a tag built from a commit ahead of this one is superseded', () => {
  const run = superseded({ inspect: image(OTHER, OTHER), status: 'ahead' })
  assert.deepEqual([run.code, run.answer], [0, 'true'])
  assert.equal(run.ghCalls.length, 1)
  assert.match(run.ghCalls[0], new RegExp(`repos/owner/repo/compare/${THIS}\\.\\.\\.${OTHER}`))
})

test('a tag built from an older or unrelated commit is not superseded', () => {
  for (const status of ['behind', 'diverged', 'identical']) {
    const run = superseded({ inspect: image(OTHER, OTHER), status })
    assert.deepEqual([run.code, run.answer], [0, 'false'], status)
  }
})

test('a tag this commit already holds is not superseded, and GitHub is not asked', () => {
  const run = superseded({ inspect: image(THIS, THIS), status: 'ahead' })
  assert.deepEqual([run.code, run.answer, run.ghCalls], [0, 'false', []])
})

test('every doubt about the tag publishes as before', () => {
  const doubts = {
    'no such tag': { inspect: '', inspectExit: 1 },
    'not JSON': { inspect: '<html>registry error</html>' },
    'no revision label': { inspect: image('', '') },
    'platforms disagree': { inspect: image(OTHER, 'c'.repeat(40)) },
    'label is not a commit': { inspect: image('main', 'main') },
  }
  for (const [name, doubt] of Object.entries(doubts)) {
    const run = superseded({ ...doubt, status: 'ahead' })
    assert.deepEqual([run.code, run.answer, run.ghCalls], [0, 'false', []], name)
  }
})

test('a failed or empty GitHub answer publishes as before', () => {
  for (const failure of [{ ghExit: 1 }, { status: '' }, { status: 'ahead', ghExit: 1 }]) {
    const run = superseded({ inspect: image(OTHER, OTHER), ...failure })
    assert.deepEqual([run.code, run.answer], [0, 'false'], JSON.stringify(failure))
  }
})

function job(id) {
  const start = WORKFLOW.indexOf(`\n  ${id}:\n`)
  assert.notEqual(start, -1, `${id} exists`)
  const rest = WORKFLOW.slice(start + 1)
  const end = rest.search(/\n  [a-z0-9-]+:\n/)
  return end === -1 ? rest : rest.slice(0, end)
}

test('only one run at a time moves a release tag, and none is cut off', () => {
  const groups = new Set()
  for (const id of ['docker-manifest', 'transcriber-manifest']) {
    const lock = job(id).match(
      /\n    concurrency:\n      group: (\S+)-\$\{\{ github\.ref \}\}\n      cancel-in-progress: false\n/,
    )
    assert.ok(lock, `${id} queues per ref and never cancels a publish in progress`)
    groups.add(lock[1])
  }
  assert.equal(groups.size, 2, 'the two images do not wait for each other')
})

test('the app image leaves latest alone when a newer commit holds it', () => {
  const body = job('docker-manifest')
  const names = [...body.matchAll(/\n      - name: (.+)\n/g)].map((match) => match[1])
  const guard = names.indexOf('Leave latest alone when a newer commit already holds it')
  const publish = names.indexOf('Publish multi-arch manifest')
  const verify = names.indexOf('Verify manifest and platforms')
  assert.ok(guard !== -1 && guard < publish && publish < verify, names.join(' | '))

  assert.match(body, /id: newer\n        if: github\.ref == 'refs\/heads\/main'\n/)
  assert.match(body, /scripts\/release-tag-superseded\.sh "\$LATEST_IMAGE" "\$GITHUB_SHA"/)
  for (const step of ['Publish multi-arch manifest\n        id: release', 'Verify manifest and platforms']) {
    assert.ok(
      body.includes(`      - name: ${step}\n        if: steps.newer.outputs.superseded != 'true'\n`),
      `${step.split('\n')[0]} is skipped when superseded`,
    )
  }
})

test('the transcriber image carries its commit and leaves latest alone like the app image', () => {
  const label = '--label "org.opencontainers.image.revision=${GITHUB_SHA}"'
  for (const id of ['transcriber-sidecar', 'transcriber-push-arm64']) {
    assert.ok(job(id).includes(label), `${id} builds the image with its revision`)
  }

  const body = job('transcriber-manifest')
  const names = [...body.matchAll(/\n      - name: (.+)\n/g)].map((match) => match[1])
  const guard = names.indexOf('Leave latest alone when a newer commit already holds it')
  const publish = names.indexOf('Publish the multi-arch manifest')
  assert.ok(guard !== -1 && guard < publish, names.join(' | '))

  assert.match(body, /id: newer\n        if: github\.ref == 'refs\/heads\/main'\n/)
  assert.match(body, /synaplan-transcriber:latest\n/)
  assert.match(body, /scripts\/release-tag-superseded\.sh "\$LATEST_IMAGE" "\$GITHUB_SHA"/)
  assert.ok(
    body.includes(
      "      - name: Publish the multi-arch manifest\n        if: steps.newer.outputs.superseded != 'true'\n",
    ),
    'the publish step is skipped when superseded',
  )
})
