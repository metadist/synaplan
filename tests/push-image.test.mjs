import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/push-image.sh')

const REPOSITORY = 'registry.example/app'
const IMAGE = `${REPOSITORY}:ci-abc-amd64`
const DIGEST = `sha256:${'a'.repeat(64)}`
const PUSHED = `ci-abc-amd64: digest: ${DIGEST} size: 2580`

// Runs the script with a fake `docker`: the first `failedPushes` pushes break
// off, and the registry answers "not found" to the first `notFound` lookups.
function push({ failedPushes = 0, notFound = 0, report = PUSHED, timeout = 30 } = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'push-image-'))
  writeFileSync(join(dir, 'report'), `The push refers to repository [${REPOSITORY}]\n${report}\n`)
  writeFileSync(
    join(dir, 'docker'),
    `#!/bin/sh
printf '%s\\n' "$*" >> '${dir}/calls.log'
case "$*" in
  "push "*)
    if [ "$(grep -c '^push ' '${dir}/calls.log')" -le ${failedPushes} ]; then
      echo 'unknown blob' >&2
      exit 1
    fi
    cat '${dir}/report'
    ;;
  "buildx imagetools inspect "*)
    if [ "$(grep -c '^buildx ' '${dir}/calls.log')" -le ${notFound} ]; then
      echo 'ERROR: not found' >&2
      exit 1
    fi
    echo '{"layers":[]}'
    ;;
esac
`
  )
  chmodSync(join(dir, 'docker'), 0o755)

  // Started the way the workflow does it, so a lost executable bit fails here.
  const result = spawnSync(SCRIPT, [IMAGE], {
    encoding: 'utf8',
    env: {
      PATH: `${dir}:${process.env.PATH}`,
      PUSH_RETRY_DELAY_SECONDS: '0',
      PUSHED_IMAGE_POLL_INTERVAL_SECONDS: '0',
      PUSHED_IMAGE_TIMEOUT_SECONDS: String(timeout),
    },
  })
  const calls = existsSync(join(dir, 'calls.log'))
    ? readFileSync(join(dir, 'calls.log'), 'utf8').trim().split('\n')
    : []
  return {
    code: result.status,
    answer: result.stdout,
    error: result.stderr,
    pushes: calls.filter((call) => call.startsWith('push ')).length,
    lookups: calls.filter((call) => call.startsWith('buildx ')),
  }
}

test('the answer is the pushed digest alone, asked for once when the registry has it', () => {
  const run = push()

  assert.deepEqual([run.code, run.answer], [0, `${DIGEST}\n`])
  assert.equal(run.pushes, 1)
  assert.deepEqual(run.lookups, [`buildx imagetools inspect --raw ${REPOSITORY}@${DIGEST}`])
})

test('a registry that does not serve the pushed image yet is asked again', () => {
  const run = push({ notFound: 3 })

  assert.deepEqual([run.code, run.answer], [0, `${DIGEST}\n`])
  assert.equal(run.pushes, 1)
  assert.equal(run.lookups.length, 4)
})

test('a registry that never serves the image fails the job and says why', () => {
  const run = push({ notFound: 1_000_000, timeout: 1 })

  assert.deepEqual([run.code, run.answer], [1, ''])
  assert.match(run.error, /::error::.*does not serve it after 1s: ERROR: not found/)
})

test('a push that breaks off is repeated, three attempts at most', () => {
  const recovered = push({ failedPushes: 2 })
  assert.deepEqual([recovered.code, recovered.answer, recovered.pushes], [0, `${DIGEST}\n`, 3])

  const failed = push({ failedPushes: 3 })
  assert.deepEqual([failed.code, failed.answer, failed.pushes], [1, '', 3])
  assert.match(failed.error, /::error::docker push of .* failed after 3 attempts/)
  assert.deepEqual(failed.lookups, [])
})

test('a push that reports no digest, or two, is refused', () => {
  for (const report of ['ci-abc-amd64: done', `${PUSHED}\n${PUSHED}`]) {
    const run = push({ report })

    assert.deepEqual([run.code, run.answer], [1, ''])
    assert.match(run.error, /reported no single digest/)
  }
})

// The publish jobs run on main and on release tags only. A checkout that
// leaves the script out would pass every pull request and publish nothing.
test('every image CI pushes goes through the script, which its job checks out first', () => {
  assert.doesNotMatch(WORKFLOW, /docker push "/)

  const jobs = WORKFLOW.split(/\n(?=  [a-z0-9-]+:\n)/).filter((job) =>
    job.includes('scripts/push-image.sh "$temporary_tag"')
  )
  assert.deepEqual(
    jobs.map((job) => job.match(/^  ([a-z0-9-]+):/)[1]),
    ['transcriber-push-amd64', 'transcriber-push-arm64', 'docker-push-amd64']
  )
  for (const job of jobs) {
    const steps = job.split(/\n(?=      - name: )/)
    const condition = (step) => step.match(/^        if: (.+)$/m)?.[1]
    const pushes = steps.findIndex((step) =>
      step.includes('scripts/push-image.sh "$temporary_tag"')
    )
    const delivers = steps.slice(0, pushes).some((step) => {
      if (!step.includes('uses: actions/checkout@')) return false
      const runs = [undefined, condition(steps[pushes])].includes(condition(step))
      const whole = !step.includes('sparse-checkout:')
      return runs && (whole || /^ +(sparse-checkout: )?scripts\/push-image\.sh$/m.test(step))
    })
    assert.ok(delivers, `${steps[0].trim().split('\n')[0]} should check out scripts/push-image.sh`)
  }
})
