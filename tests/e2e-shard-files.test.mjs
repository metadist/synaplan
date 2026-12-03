import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

import { parseShard, partition, weightsFromReports } from '../frontend/scripts/e2e-shard-files.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const E2E = join(ROOT, 'frontend/tests/e2e')
const WEIGHTS = JSON.parse(readFileSync(join(E2E, 'shard-weights.json'), 'utf8'))
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const PACKAGE = JSON.parse(readFileSync(join(ROOT, 'frontend/package.json'), 'utf8'))

const load = (files, weights) => files.reduce((sum, file) => sum + weights[file], 0)

test('every file lands in exactly one shard', () => {
  const files = Object.keys(WEIGHTS)
  for (const count of [1, 2, 5, 8]) {
    const shards = partition(files, WEIGHTS, count)
    assert.equal(shards.length, count)
    assert.deepEqual(shards.flat().sort(), [...files].sort())
  }
})

test('the same input gives the same shards, whatever the order', () => {
  const files = Object.keys(WEIGHTS)
  const reversed = [...files].reverse()
  assert.deepEqual(partition(reversed, WEIGHTS, 5), partition(files, WEIGHTS, 5))
  assert.deepEqual(partition([...files, files[0]], WEIGHTS, 5), partition(files, WEIGHTS, 5))
})

test('the committed weights spread evenly over the five CI shards', () => {
  const loads = partition(Object.keys(WEIGHTS), WEIGHTS, 5).map((files) => load(files, WEIGHTS))
  const mean = loads.reduce((sum, value) => sum + value, 0) / loads.length
  for (const value of loads) {
    assert.ok(Math.abs(value - mean) / mean < 0.1, `shard loads ${loads.join(', ')}`)
  }
})

test('a file without a weight still runs, at the median weight', () => {
  const weights = { 'a.spec.ts': 10, 'b.spec.ts': 30, 'c.spec.ts': 50 }
  const shards = partition(['a.spec.ts', 'b.spec.ts', 'c.spec.ts', 'new.spec.ts'], weights, 2)
  assert.deepEqual(shards, [
    ['a.spec.ts', 'c.spec.ts'],
    ['b.spec.ts', 'new.spec.ts'],
  ])
})

test('more shards than files leaves a shard empty instead of repeating a file', () => {
  const shards = partition(['a.spec.ts'], { 'a.spec.ts': 5 }, 3)
  assert.deepEqual(shards, [['a.spec.ts'], [], []])
})

test('a shard argument outside N/M is rejected', () => {
  assert.deepEqual(parseShard('2/5'), { index: 2, count: 5 })
  for (const bad of ['', '0/5', '6/5', '2', '2/0', 'a/b', '1/5 ']) {
    assert.throws(() => parseShard(bad), /shard/)
  }
  assert.throws(() => partition(['a.spec.ts'], {}, 0), /shard count/)
})

test('weights are the median over runs, and a retry counts into its run', () => {
  const report = (file, ...durations) => ({
    suites: [
      {
        specs: [{ file, tests: [{ results: durations.map((duration) => ({ duration })) }] }],
        suites: [{ specs: [{ file, tests: [{ results: [{ duration: 1000 }] }] }] }],
      },
    ],
  })
  const weights = weightsFromReports([
    report('b.spec.ts', 9000),
    report('a.spec.ts', 4000),
    report('a.spec.ts', 59000),
    report('a.spec.ts', 2000, 6000),
    report('c.spec.ts', 100),
  ])
  assert.deepEqual(weights, { 'a.spec.ts': 9, 'b.spec.ts': 10, 'c.spec.ts': 1 })
  assert.deepEqual(Object.keys(weights), ['a.spec.ts', 'b.spec.ts', 'c.spec.ts'])
})

test('every weight belongs to a spec file that exists', () => {
  for (const [file, seconds] of Object.entries(WEIGHTS)) {
    assert.ok(existsSync(join(E2E, 'tests', file)), `${file} has a weight but no spec file`)
    assert.ok(Number.isInteger(seconds) && seconds > 0, `${file}: ${seconds}`)
  }
})

test('the sharded CI job lists files with the filters of the test:e2e script', () => {
  const filters = WORKFLOW.match(/^ +FILTERS=\((.+)\)$/m)?.[1]
  assert.ok(filters, 'the e2e job must define FILTERS')
  const script = PACKAGE.scripts['test:e2e']
  const flags = script.replace(/^playwright test --config=\S+ /, '')
  assert.ok(filters.startsWith(`${flags} `), `FILTERS '${filters}' must start with '${flags}'`)
  assert.match(WORKFLOW, /node scripts\/e2e-shard-files\.mjs "\$SHARD" -- "\$\{FILTERS\[@\]\}"/)
  assert.match(WORKFLOW, /playwright test --config=\S+ "\$\{FILTERS\[@\]\}" "\$\{FILES\[@\]\}"/)
  assert.doesNotMatch(WORKFLOW, /--shard=/)
})
