import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')

function jobs() {
  const body = WORKFLOW.split('\njobs:\n')[1]
  assert.ok(body)
  const found = new Map()
  for (const part of body.split(/\n(?=  [a-z0-9-]+:\n)/)) {
    const id = part.match(/^  ([a-z0-9-]+):\n/)?.[1]
    if (!id) continue
    const needs = part.match(/^    needs: \[([^\]]*)\]$/m)?.[1] ?? ''
    found.set(id, {
      body: part,
      needs: needs
        .split(',')
        .map((name) => name.trim())
        .filter(Boolean),
    })
  }
  return found
}

const SCAN = 'run: bash scripts/campaign-guard.sh'

test('change-scope scans its checkout before it runs anything from the tree', () => {
  const scope = jobs().get('change-scope')
  assert.ok(scope)
  const runs = [...scope.body.matchAll(/^ {8}(?=run: )/gm)].map(
    (match) => match.index + match[0].length
  )
  assert.ok(runs.length > 1)
  assert.equal(scope.body.indexOf(SCAN), runs[0], 'the scan must be the first run step')
})

test('every job starts behind a scan of the checkout', () => {
  const all = jobs()
  assert.ok(all.size > 20, `expected the CI jobs, found ${all.size}`)
  const scanned = new Set(['campaign-guard', 'change-scope'])
  for (const id of scanned) {
    assert.ok(all.get(id).body.includes(SCAN), `${id} must scan the checkout`)
  }
  const behindScan = (id, seen = new Set()) => {
    if (scanned.has(id)) return true
    if (seen.has(id)) return false
    seen.add(id)
    return all.get(id).needs.some((need) => behindScan(need, seen))
  }
  for (const id of all.keys()) {
    assert.ok(behindScan(id), `${id} must need campaign-guard or change-scope`)
  }
})

test('nothing is published or deployed before the static analysis passed', () => {
  const all = jobs()
  for (const id of [
    'docker-push-amd64',
    'docker-manifest',
    'cloudflare-deploy',
    'all-checks-passed',
  ]) {
    assert.ok(all.get(id).needs.includes('backend-static'), `${id} must need backend-static`)
  }
  for (const id of ['docker-push-amd64', 'docker-manifest']) {
    assert.match(all.get(id).body, /needs\.backend-static\.result == 'success'/)
  }
  const gate = all.get('all-checks-passed').body
  assert.match(gate, /require "Backend Static Analysis \(PHPStan\/deptrac\)" "\$BACKEND_STATIC"/)
})

test('nothing is published or deployed before the frontend unit tests passed', () => {
  const all = jobs()
  for (const id of [
    'docker-push-amd64',
    'docker-manifest',
    'cloudflare-deploy',
    'all-checks-passed',
  ]) {
    assert.ok(all.get(id).needs.includes('frontend-tests'), `${id} must need frontend-tests`)
    assert.ok(all.get(id).needs.includes('frontend-checks'), `${id} must need frontend-checks`)
  }
  for (const id of ['docker-push-amd64', 'docker-manifest']) {
    assert.match(all.get(id).body, /needs\.frontend-tests\.result == 'success'/)
    assert.match(all.get(id).body, /needs\.frontend-checks\.result == 'success'/)
  }
  const gate = all.get('all-checks-passed').body
  assert.match(gate, /require "Frontend Unit Tests \(Vitest\)" "\$FRONTEND_TESTS"/)
  assert.match(gate, /require "Frontend \(Vue\/TypeScript\)" "\$FRONTEND_CHECKS"/)
})

test('lint, type check and Vitest still run, once each', () => {
  assert.equal(WORKFLOW.match(/run: npm run format:check$/gm)?.length, 1)
  assert.equal(WORKFLOW.match(/run: npm run check:types$/gm)?.length, 1)
  assert.equal(
    jobs()
      .get('frontend-checks')
      .body.match(/run: npm run lint$/gm)?.length,
    1
  )
  assert.equal(
    jobs()
      .get('frontend-tests')
      .body.match(/run: npm run test$/gm)?.length,
    1
  )
  assert.doesNotMatch(jobs().get('frontend-checks').body, /run: npm run test$/m)
})

test('PHPStan and deptrac still run, once', () => {
  assert.equal(WORKFLOW.match(/run: composer phpstan$/gm)?.length, 1)
  assert.equal(WORKFLOW.match(/run: composer deptrac$/gm)?.length, 1)
  const analysis = jobs().get('backend-static').body
  assert.match(analysis, /run: composer phpstan$/m)
  assert.match(analysis, /run: composer deptrac$/m)
})

test('only main writes the caches a pull request reads', () => {
  const all = jobs()
  const save = all
    .get('backend-static')
    .body.match(/- name: Save the PHPStan result cache\n(.*)\n/)?.[1]
  assert.equal(save?.trim(), "if: github.event_name == 'push' && github.ref == 'refs/heads/main'")
  assert.match(
    all.get('docker-build').body,
    /cache-to: \$\{\{ github\.event_name != 'pull_request' && 'type=gha,mode=max,scope=amd64' \|\| '' \}\}/
  )
})

test('PHPUnit gets one database copy per worker, the same number as make test', () => {
  const backend = jobs().get('backend').body
  const copies = backend.match(/sh -s -- (\d+) < scripts\/clone-test-databases\.sh/)?.[1]
  const workers = backend.match(/run: php vendor\/bin\/paratest --processes=(\d+)$/m)?.[1]
  assert.ok(copies, 'the backend job copies the test database')
  assert.equal(workers, copies)
  assert.ok(
    backend.indexOf('clone-test-databases.sh') < backend.indexOf('vendor/bin/paratest'),
    'the copies exist before the workers start'
  )
  const makefile = readFileSync(new URL('../backend/Makefile', import.meta.url), 'utf8')
  assert.equal(makefile.match(/^TEST_PROCESSES \?= (\d+)$/m)?.[1], workers)
})
