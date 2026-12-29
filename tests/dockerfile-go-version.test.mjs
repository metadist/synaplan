import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/dockerfile-go-version.sh')

const DIGEST = `sha256:${'a'.repeat(64)}`

// Each Go sidecar's job, the file its binary is built from, and the stage
// when that file builds more than the sidecar.
const SIDECARS = [
  {
    job: 'compute-sidecar',
    module: 'sidecars/synaplan-compute',
    args: ['sidecars/synaplan-compute/Dockerfile'],
  },
  {
    job: 'watchdog-sidecar',
    module: 'sidecars/synaplan-watchdog',
    args: ['_docker/backend/Dockerfile', 'watchdog'],
  },
  {
    job: 'egress-sidecar',
    module: 'sidecars/synaplan-egress',
    args: ['sidecars/synaplan-egress/Dockerfile'],
  },
]

// Started the way the workflow does it, from the repository root.
const read = (...args) => spawnSync('bash', [SCRIPT, ...args], { cwd: ROOT, encoding: 'utf8' })

const dockerfile = (text) => {
  const path = join(mkdtempSync(join(tmpdir(), 'go-version-')), 'Dockerfile')
  writeFileSync(path, text)
  return path
}

const job = (id) => {
  const body = WORKFLOW.split('\njobs:\n')[1]
  const part = body.split(/\n(?=  [a-z0-9-]+:\n)/).find((text) => text.startsWith(`  ${id}:\n`))
  assert.ok(part, `the workflow has no job ${id}`)
  return part
}

test('the release line of a golang image is printed the way setup-go takes it', () => {
  const result = read(
    dockerfile(`FROM golang:1.27-alpine@${DIGEST} AS build\nRUN go build\nFROM alpine:3.25\n`)
  )
  assert.equal(result.status, 0, result.stderr)
  assert.equal(result.stdout, '1.27.x\n')
})

test('a patch release, a platform flag and a registry prefix do not change the answer', () => {
  for (const from of [
    'FROM golang:1.27.5-bookworm AS build',
    'FROM --platform=$BUILDPLATFORM golang:1.27 AS build',
    `from docker.io/library/golang:1.27-bookworm@${DIGEST} as build`,
  ]) {
    const result = read(dockerfile(`${from}\n`))
    assert.equal(result.status, 0, `${from}: ${result.stderr}`)
    assert.equal(result.stdout, '1.27.x\n', from)
  }
})

test('a stage name picks one build stage out of a file with several', () => {
  const path = dockerfile(
    [
      'FROM php:8.5 AS base',
      'FROM golang:1.27-bookworm AS watchdog',
      'FROM golang:1.26-bookworm AS other',
      'FROM rust:1.100-bookworm AS c2patool',
      '',
    ].join('\n')
  )
  assert.equal(read(path, 'watchdog').stdout, '1.27.x\n')
  assert.equal(read(path, 'OTHER').stdout, '1.26.x\n')

  const both = read(path)
  assert.equal(both.status, 1)
  assert.equal(both.stdout, '')
  assert.match(both.stderr, /more than one Go release: 1\.26 1\.27/)

  const notGo = read(path, 'c2patool')
  assert.equal(notGo.status, 1)
  assert.match(notGo.stderr, /no golang image in stage c2patool/)
})

test('two stages on the same release are one answer', () => {
  const result = read(dockerfile('FROM golang:1.27-alpine AS a\nFROM golang:1.27-bookworm AS b\n'))
  assert.equal(result.status, 0, result.stderr)
  assert.equal(result.stdout, '1.27.x\n')
})

test('--image prints the image of the stage as the file names it, digest included', () => {
  const path = dockerfile(
    [
      'FROM php:8.5 AS base',
      `FROM --platform=$BUILDPLATFORM golang:1.27-bookworm@${DIGEST} AS watchdog`,
      `FROM docker.io/library/golang:1.26-alpine@sha256:${'b'.repeat(64)} AS other`,
      '',
    ].join('\n')
  )
  assert.equal(read('--image', path, 'watchdog').stdout, `golang:1.27-bookworm@${DIGEST}\n`)
  assert.equal(
    read('--image', path, 'other').stdout,
    `docker.io/library/golang:1.26-alpine@sha256:${'b'.repeat(64)}\n`
  )

  const both = read('--image', path)
  assert.equal(both.status, 1)
  assert.equal(both.stdout, '')
  assert.match(both.stderr, /more than one Go release/)

  const twoImages = read(
    '--image',
    dockerfile(`FROM golang:1.27-alpine@${DIGEST} AS a\nFROM golang:1.27-bookworm@${DIGEST} AS b\n`)
  )
  assert.equal(twoImages.status, 1)
  assert.equal(twoImages.stdout, '')
  assert.match(twoImages.stderr, /more than one golang image/)
})

// A tag moves. Only a digest says which Go patch the binary is built with.
test('--image refuses an image that is not pinned by digest', () => {
  for (const from of ['FROM golang:1.27-bookworm AS build', 'FROM golang:1.27.5 AS build']) {
    const result = read('--image', dockerfile(`${from}\n`))
    assert.equal(result.status, 1, from)
    assert.equal(result.stdout, '', from)
    assert.match(result.stderr, /is not pinned by digest/, from)
  }
})

test('an image that is not golang is no answer', () => {
  for (const from of [
    'FROM node:26-alpine',
    'FROM example.test/notgolang:1.27',
    'FROM tinygolang:1.27',
  ]) {
    const result = read(dockerfile(`${from}\n`))
    assert.equal(result.status, 1, from)
    assert.equal(result.stdout, '', from)
    assert.match(result.stderr, /no golang image/, from)
  }
})

test('a missing file or a wrong call is refused before anything is printed', () => {
  for (const args of [
    [],
    [join(tmpdir(), 'no-such-dockerfile')],
    ['a', 'b', 'c'],
    ['--image'],
    ['--image', 'a', 'b', 'c'],
  ]) {
    const result = read(...args)
    assert.equal(result.status, 2, args.join(' ') || '(no arguments)')
    assert.equal(result.stdout, '')
    assert.notEqual(result.stderr, '')
  }
})

test('every Go sidecar job sets up the Go its image is built with', () => {
  for (const { job: id, args } of SIDECARS) {
    const body = job(id)
    assert.ok(
      body.includes(`version="$(bash scripts/dockerfile-go-version.sh ${args.join(' ')})"`),
      `${id} must read the release from ${args.join(' ')}`
    )
    assert.ok(
      body.includes('go-version: ${{ steps.go.outputs.version }}'),
      `${id} must give that release to setup-go`
    )
    assert.ok(
      body.includes(`image="$(bash scripts/dockerfile-go-version.sh --image ${args.join(' ')})"`),
      `${id} must read the image from ${args.join(' ')}`
    )
    assert.ok(
      body.includes('echo "image=${image}" >> "$GITHUB_OUTPUT"'),
      `${id} must hand the image on`
    )
    assert.ok(!body.includes('go-version-file'), `${id} must not take its Go from go.mod`)
    assert.ok(
      body.indexOf('scripts/dockerfile-go-version.sh') < body.indexOf('actions/setup-go@'),
      `${id} must read the release before it sets Go up`
    )
  }
})

test('the files the jobs read name a Go that go.mod accepts', () => {
  for (const { module, args } of SIDECARS) {
    const result = read(...args)
    assert.equal(result.status, 0, `${args.join(' ')}: ${result.stderr}`)
    const image = read('--image', ...args)
    assert.equal(image.status, 0, `--image ${args.join(' ')}: ${image.stderr}`)
    assert.match(image.stdout, /^golang:\d+\.\d+[^@\s]*@sha256:[0-9a-f]{64}\n$/)
    const built = result.stdout.trim().match(/^(\d+)\.(\d+)\.x$/)
    assert.ok(built, `${args.join(' ')} printed ${JSON.stringify(result.stdout)}`)

    const wanted = readFileSync(join(ROOT, module, 'go.mod'), 'utf8').match(/^go (\d+)\.(\d+)/m)
    assert.ok(wanted, `${module}/go.mod has no go line`)
    const [builtMajor, builtMinor] = [Number(built[1]), Number(built[2])]
    const [wantedMajor, wantedMinor] = [Number(wanted[1]), Number(wanted[2])]
    assert.ok(
      builtMajor > wantedMajor || (builtMajor === wantedMajor && builtMinor >= wantedMinor),
      `${module}/go.mod wants Go ${wanted[1]}.${wanted[2]}, the image builds with ${built[1]}.${built[2]}`
    )
  }
})
