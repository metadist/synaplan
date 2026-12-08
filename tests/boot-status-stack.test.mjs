import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import vm from 'node:vm'

// The boot page is one file mounted by both dev compose files. Collabora
// starts with the standard checkout and stays behind the office profile on
// the minimal file, so the page must take its label from BOOT_STATUS_STACK.

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const read = (...parts) => readFileSync(join(ROOT, ...parts), 'utf8')

const MINIMAL_OFFICE_START = 'docker compose -f docker-compose-minimal.yml --profile office up -d'

const pageBlocks = () => {
  const html = read('_docker/frontend/boot-status/index.html')
  const start = html.indexOf('const MINIMAL_OFFICE_START')
  const end = html.indexOf('const kbd =')
  assert.ok(start > 0 && end > start, 'boot page is missing the stack-specific Collabora copy')
  const source = html.slice(start, end)
  const run = (stack) => vm.runInNewContext(
    `${source}\nblockForStack(BLOCKS.find((block) => block.id === 'collabora'), ${JSON.stringify(stack)})`,
  )
  return { standard: run('standard'), minimal: run('minimal'), absent: run(undefined) }
}

test('standard boot page lists Collabora as on by default', () => {
  const { standard, absent } = pageBlocks()
  assert.equal(standard.defaultOn, true)
  assert.equal(standard.secondWave, true)
  assert.equal(standard.stop, 'docker compose stop collabora')
  assert.equal(absent.defaultOn, true)
})

test('minimal boot page lists Collabora as opt-in with the minimal compose command', () => {
  const { minimal } = pageBlocks()
  assert.equal(minimal.defaultOn, false)
  assert.equal(minimal.secondWave, undefined)
  assert.equal(minimal.stop, undefined)
  assert.equal(minimal.start, MINIMAL_OFFICE_START)
})

test('each dev compose file names its boot stack', () => {
  assert.match(read('docker-compose.yml'), /BOOT_STATUS_STACK:\s*standard/)
  assert.match(read('docker-compose-minimal.yml'), /BOOT_STATUS_STACK:\s*minimal/)
  assert.match(
    read('docker-compose-minimal.yml'),
    /collabora:[\s\S]*?profiles:\s*\[office\]/,
  )
})

test('boot status feed reports the stack the page branches on', () => {
  const server = read('_docker/frontend/boot-status/server.mjs')
  assert.match(server, /BOOT_STATUS_STACK === 'minimal' \? 'minimal' : 'standard'/)
  assert.match(server, /stack:\s*STACK/)
})

const blockOn = (id, stack) => {
  const html = read('_docker/frontend/boot-status/index.html')
  const start = html.indexOf('const MINIMAL_OFFICE_START')
  const end = html.indexOf('const kbd =')
  const source = html.slice(start, end)
  return vm.runInNewContext(
    `${source}\nblockForStack(BLOCKS.find((block) => block.id === ${JSON.stringify(id)}), ${JSON.stringify(stack)})`,
  )
}

test('spoken answers are on by default on the standard stack and opt-in on minimal', () => {
  const standard = blockOn('tts', 'standard')
  const minimal = blockOn('tts', 'minimal')
  assert.equal(standard.defaultOn, true)
  assert.equal(standard.stop, 'docker compose stop tts')
  assert.equal(minimal.defaultOn, false)
  assert.equal(minimal.start, 'docker compose -f docker-compose-minimal.yml --profile tts up -d')
})

test('search, memories and sidecars are named for a first start', () => {
  for (const id of ['documents', 'searxng', 'brave', 'qdrant', 'compute', 'docling', 'transcriber', 'voice']) {
    const block = blockOn(id, 'standard')
    assert.equal(block.id, id)
  }
  assert.equal(blockOn('qdrant', 'standard').name, 'Agent memories')
  assert.equal(blockOn('brave', 'standard').kind, 'key')
  assert.equal(blockOn('you', 'standard').kind, 'optional')
  assert.match(blockOn('you', 'standard').role, /without a key/)
  assert.match(blockOn('you', 'standard').role, /optional/)
  assert.equal(blockOn('compute', 'minimal').notInStack, true)
  assert.equal(blockOn('searxng', 'minimal').notInStack, true)
})

test('meeting notes and live voice say what they need before they are started', () => {
  const transcriber = blockOn('transcriber', 'standard')
  const voice = blockOn('voice', 'standard')
  assert.match(transcriber.hint, /TRANSCRIBER_AUTH_TOKEN/)
  assert.match(transcriber.hint, /SYNAPLAN_TRANSCRIBER_SECRET/)
  assert.equal(transcriber.guide, 'https://docs.synaplan.com/meeting-notes')
  assert.match(voice.hint, /LIVE_VOICE_GATEWAY_SECRET/)
  assert.match(voice.hint, /LIVE_VOICE_GATEWAY_URL=http:\/\/voice:8096/)
  assert.match(voice.hint, /32 characters/)
  const page = read('_docker/frontend/boot-status/index.html')
  assert.match(page, /\.pill\.on\s*\{[^}]*color:\s*var\(--text\)/)
  assert.match(page, /\.tile-cmd \.kbd\s*\{[^}]*white-space:\s*normal/)
  assert.match(page, /row\.dataset\.paint === signature/)
  assert.equal(blockOn('tts', 'standard').restart, 'docker compose up -d tts')
  assert.equal(blockOn('qdrant', 'minimal').restart, 'docker compose -f docker-compose-minimal.yml up -d qdrant')
  assert.equal(blockOn('centrifugo', 'minimal').restart, 'docker compose -f docker-compose-minimal.yml up -d')
})

test('the standard boot page probes search, memories and sidecars', () => {
  const companions = read('docker-compose.yml').match(/BOOT_STATUS_COMPANIONS:.*$/m)?.[0] ?? ''
  for (const id of ['qdrant', 'searxng', 'docling', 'compute', 'transcriber', 'voice']) {
    assert.match(companions, new RegExp(`${id}=`))
  }
  const minimal = read('docker-compose-minimal.yml').match(/BOOT_STATUS_COMPANIONS:.*$/m)?.[0] ?? ''
  assert.doesNotMatch(minimal, /compute=/)
  assert.doesNotMatch(minimal, /searxng=/)
})
