import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test from 'node:test'

/**
 * A message routed to a queue no worker reads waits forever, and nothing
 * fails: a project file would sit on "Reading…" for good. Every queue that
 * `messenger.yaml` routes to, or that code names on a hand-over, is
 * therefore on the worker's list in each place that starts a worker.
 */

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (path) => readFileSync(join(root, path), 'utf8')

/** Queues code names itself (a TransportNamesStamp), not through routing. */
const NAMED_IN_CODE = ['async_project_files', 'async_project_files_bulk']

/** The test environment runs these inside the request; `chat_runs` has its own worker in docker-compose.worker.yml. */
const NOT_CONSUMED = new Set(['sync', 'chat_runs'])

function routedQueues() {
  const yaml = read('backend/config/packages/messenger.yaml')
  const queues = new Set(NAMED_IN_CODE)
  for (const match of yaml.matchAll(/^\s+'App\\Message\\\w+':\s*(\w+)\s*$/gm)) {
    if (!NOT_CONSUMED.has(match[1])) {
      queues.add(match[1])
    }
  }
  return [...queues].sort()
}

function consumeList(path) {
  const match = read(path).match(/messenger:consume \\\n((?:\s+async_[\w ]+\\\n)+)/)
  assert.ok(match, `${path} starts no worker this test can read`)
  return match[1].replace(/\\/g, ' ').split(/\s+/).filter(Boolean)
}

function runtimeDefault() {
  const match = read('_docker/backend/lib/container-runtime.sh').match(
    /SYNAPLAN_WORKER_TRANSPORTS="\$\{SYNAPLAN_WORKER_TRANSPORTS:-([^}]+)\}"/
  )
  assert.ok(match, 'the container runtime has no default worker list')
  return match[1].split(/\s+/).filter(Boolean)
}

test('the routing names the queues this test expects', () => {
  const queues = routedQueues()
  for (const known of ['async_ai_high', 'async_index', 'async_project_files']) {
    assert.ok(queues.includes(known), `routing parser missed ${known}`)
  }
})

for (const [name, list] of [
  ['docker-compose.yml', () => consumeList('docker-compose.yml')],
  ['docker-compose-minimal.yml', () => consumeList('docker-compose-minimal.yml')],
  ['the container runtime default', runtimeDefault],
]) {
  test(`${name} reads every routed queue`, () => {
    const consumed = list()
    const missing = routedQueues().filter((queue) => !consumed.includes(queue))
    assert.deepEqual(missing, [], `no worker reads ${missing.join(', ')}`)
  })

  test(`${name} reads the fast project queue before the bulk one`, () => {
    const consumed = list()
    const fast = consumed.indexOf('async_project_files')
    const bulk = consumed.indexOf('async_project_files_bulk')
    assert.ok(fast >= 0 && bulk > fast, 'the bulk queue must come after the fast one')
  })
}

test('every queue named in code is a configured transport', () => {
  const yaml = read('backend/config/packages/messenger.yaml')
  for (const queue of NAMED_IN_CODE) {
    assert.match(yaml, new RegExp(`^\\s+${queue}:\\s*$`, 'm'), `${queue} is not a transport`)
    assert.match(yaml, new RegExp(`^\\s+${queue}: 'in-memory://'`, 'm'), `${queue} is not in-memory in tests`)
  }
})
