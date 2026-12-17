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
      /\n    concurrency:\n      group: (\S+)-\$\{\{ github\.ref \}\}\n      cancel-in-progress: false\n      queue: max\n/,
    )
    // Without `queue: max` GitHub keeps one waiting job per group, and a newer
    // arrival cancels it: the run then ends cancelled with every test green.
    assert.ok(lock, `${id} queues per ref, never cancels a publish, and drops no waiting one`)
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

  assert.match(
    body,
    /id: newer\n        if: github\.ref == 'refs\/heads\/main' && steps\.queue\.outputs\.later_waiting != 'true'\n/,
  )
  assert.match(body, /scripts\/release-tag-superseded\.sh "\$LATEST_IMAGE" "\$GITHUB_SHA"/)
  for (const step of ['Publish multi-arch manifest\n        id: release', 'Verify manifest and platforms']) {
    assert.ok(
      body.includes(
        `      - name: ${step}\n        if: steps.queue.outputs.later_waiting != 'true' && steps.newer.outputs.superseded != 'true'\n`,
      ),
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

const ASK = 'Ask in the background whether a later push waits to publish'
const STEP_ASIDE = 'Step aside for a later push that waits to publish'

// The shell of a step of the app image's publish job, as the runner gets it.
function stepScript(name) {
  const body = job('docker-manifest')
  const step = body.slice(body.indexOf(`      - name: ${name}\n`))
  const lines = step.slice(step.indexOf('        run: |\n') + '        run: |\n'.length).split('\n')
  const end = lines.findIndex((line) => line !== '' && !line.startsWith('          '))
  return lines
    .slice(0, end)
    .map((line) => line.slice(10))
    .join('\n')
}

// Runs both steps the way the runner does, with a fake `gh` that answers each
// URL from `answers` (a JSON body, or `null` for a failed call) after `delay`
// seconds and applies `--jq` with the real jq, as gh does. Returns the output
// of the second step and how long each step held the job.
function stepAside({ runNumber = 10, answers, delay = 0 }) {
  const dir = mkdtempSync(join(tmpdir(), 'step-aside-'))
  const output = join(dir, 'output')
  writeFileSync(output, '')
  writeFileSync(join(dir, 'answers.json'), JSON.stringify(answers))
  writeFileSync(
    join(dir, 'gh'),
    [
      '#!/bin/bash',
      `sleep ${delay}`,
      'url="$2"; filter="$4"',
      `body="$(jq -c --arg url "$url" '.[$url | sub("\\\\?.*$"; "")]' '${join(dir, 'answers.json')}')"`,
      'if [ "$body" = null ]; then echo \'{"message":"Server Error","status":"500"}\'; exit 1; fi',
      'printf \'%s\' "$body" | jq -r "$filter"',
    ].join('\n'),
  )
  chmodSync(join(dir, 'gh'), 0o755)

  const env = {
    PATH: `${dir}:${process.env.PATH}`,
    GITHUB_REPOSITORY: 'owner/repo',
    GITHUB_OUTPUT: output,
    RUNNER_TEMP: dir,
    JOB_NAME: 'Publish Multi-Arch Manifest',
    RUN_NUMBER: String(runNumber),
  }
  const started = Date.now()
  const ask = spawnSync('bash', ['-e', '-c', stepScript(ASK)], { encoding: 'utf8', env })
  const held = Date.now() - started
  assert.equal(ask.status, 0, ask.stderr)
  const readStarted = Date.now()
  const read = spawnSync('bash', ['-e', '-c', stepScript(STEP_ASIDE)], { encoding: 'utf8', env })
  const waited = Date.now() - readStarted
  assert.equal(read.status, 0, read.stderr)
  return { answer: readFileSync(output, 'utf8').trim(), held, waited }
}

const RUNS = 'repos/owner/repo/actions/workflows/ci.yml/runs'
const jobsOf = (id) => `repos/owner/repo/actions/runs/${id}/jobs`
const run = (id, runNumber, status = 'in_progress') => ({ id, run_number: runNumber, status })
const manifestJob = (status) => ({ jobs: [{ id: 1, name: 'Publish Multi-Arch Manifest', status }] })
// The run that asks is always listed, unfinished, with its own publish job running.
const ITSELF = { run: run(10, 10), jobs: manifestJob('in_progress') }

test('a run steps aside when a later push already waits to publish', () => {
  for (const status of ['queued', 'pending', 'waiting']) {
    const { answer } = stepAside({
      answers: {
        [RUNS]: { workflow_runs: [run(12, 12), run(11, 11), ITSELF.run, run(9, 9)] },
        [jobsOf(9)]: manifestJob('queued'),
        [jobsOf(10)]: ITSELF.jobs,
        [jobsOf(11)]: { jobs: [] },
        [jobsOf(12)]: manifestJob(status),
      },
    })
    assert.equal(answer, 'later_waiting=true', status)
  }
})

test('a run publishes when no later push waits to publish', () => {
  const cases = {
    'it is alone': { [RUNS]: { workflow_runs: [ITSELF.run] } },
    'only earlier runs wait': {
      [RUNS]: { workflow_runs: [ITSELF.run, run(9, 9), run(8, 8)] },
      [jobsOf(9)]: manifestJob('queued'),
      [jobsOf(8)]: manifestJob('queued'),
    },
    'the later run has not reached its publish job': {
      [RUNS]: { workflow_runs: [run(11, 11), ITSELF.run] },
      [jobsOf(11)]: { jobs: [{ id: 2, name: 'E2E Tests', status: 'in_progress' }] },
    },
    'the later run already finished its publish job': {
      [RUNS]: { workflow_runs: [run(11, 11), ITSELF.run] },
      [jobsOf(11)]: manifestJob('completed'),
    },
    'the later run is finished': {
      [RUNS]: { workflow_runs: [run(11, 11, 'completed'), ITSELF.run] },
      [jobsOf(11)]: manifestJob('queued'),
    },
    'listing the runs fails': { [RUNS]: null },
    'listing the jobs fails': {
      [RUNS]: { workflow_runs: [run(11, 11), ITSELF.run] },
      [jobsOf(11)]: null,
    },
  }
  for (const [name, answers] of Object.entries(cases)) {
    answers[jobsOf(10)] ??= ITSELF.jobs
    const { answer, waited } = stepAside({ answers })
    assert.equal(answer, 'later_waiting=false', name)
    // An answer that never comes also publishes, but only after 20 seconds.
    assert.ok(waited < 3000, `${name}: the step waited ${waited} ms for the answer`)
  }
})

test('the question does not hold up the checkout', () => {
  const { answer, held } = stepAside({
    delay: 2,
    answers: {
      [RUNS]: { workflow_runs: [run(11, 11), ITSELF.run] },
      [jobsOf(10)]: ITSELF.jobs,
      [jobsOf(11)]: manifestJob('queued'),
    },
  })
  assert.ok(held < 1500, `the first step held the job for ${held} ms`)
  assert.equal(answer, 'later_waiting=true')
})

test('a run that steps aside publishes nothing', () => {
  const body = job('docker-manifest')
  assert.match(body, /\n    name: Publish Multi-Arch Manifest\n/)
  assert.match(body, /\n          JOB_NAME: Publish Multi-Arch Manifest\n/)
  assert.match(body, /\n    permissions:\n      # .+\n      actions: read\n/)

  const steps = body.split(/\n(?=      - name: )/).slice(1)
  const names = steps.map((step) => step.split('\n')[0].replace('      - name: ', ''))
  assert.deepEqual(names.slice(0, 3), [ASK, 'Checkout', STEP_ASIDE])
  for (const step of steps.slice(0, 3).filter((step) => !step.includes('Checkout'))) {
    assert.match(step, /\n        if: github\.ref == 'refs\/heads\/main'\n/)
  }
  assert.match(steps[2], /\n        id: queue\n/)
  for (const step of steps.slice(3)) {
    assert.match(
      step,
      /\n        if: (.+ && )?steps\.queue\.outputs\.later_waiting != 'true'( && .+)?\n/,
      step.split('\n')[0],
    )
  }
})
