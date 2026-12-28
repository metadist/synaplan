import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const WORKFLOW = readFileSync(join(ROOT, '.github/workflows/ci.yml'), 'utf8')
const SCRIPT = join(ROOT, 'scripts/relabel-image-version.sh')

const REPOSITORY = 'registry.example/app'
const SOURCE_DIGEST = `sha256:${'a'.repeat(64)}`
const PUBLISHED_DIGEST = `sha256:${'b'.repeat(64)}`
const SOURCE = `${REPOSITORY}:ci-abc-amd64@${SOURCE_DIGEST}`
const TARGET = `${REPOSITORY}:ci-abc-amd64-release`
const LAYERS = [`sha256:${'1'.repeat(64)}`, `sha256:${'2'.repeat(64)}`]

const manifest = (layers) => JSON.stringify({ layers: layers.map((digest) => ({ digest })) })
const index = () => JSON.stringify({ manifests: [{ digest: SOURCE_DIGEST }] })
const config = (...env) => JSON.stringify({ config: { Env: ['PATH=/bin', ...env] } })

// Runs the script with a fake `docker`. The fake answers the two inspect
// calls from files, and for `buildx build` it keeps the Dockerfile it was
// given and writes the metadata file the script reads. The real `jq` is used.
function relabel({
  source = manifest(LAYERS),
  published = manifest(LAYERS),
  image = config('APP_VERSION=6.4.1'),
  buildDigest = PUBLISHED_DIGEST,
  args = [SOURCE, 'linux/amd64', '6.4.1', TARGET],
} = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'relabel-image-'))
  writeFileSync(join(dir, 'source.json'), source)
  writeFileSync(join(dir, 'published.json'), published)
  writeFileSync(join(dir, 'image.json'), image)
  writeFileSync(
    join(dir, 'docker'),
    `#!/bin/sh
printf '%s\\n' "$*" >> '${dir}/calls.log'
case "$*" in
  "buildx imagetools inspect --raw "*"@${SOURCE_DIGEST}") cat '${dir}/source.json' ;;
  "buildx imagetools inspect --raw "*) cat '${dir}/published.json' ;;
  "buildx imagetools inspect "*) cat '${dir}/image.json' ;;
  "buildx build "*)
    cat > '${dir}/dockerfile'
    while [ "$#" -gt 0 ]; do
      if [ "$1" = --metadata-file ]; then
        printf '{"containerimage.digest":"%s"}' '${buildDigest}' > "$2"
      fi
      shift
    done
    ;;
esac
`
  )
  chmodSync(join(dir, 'docker'), 0o755)

  const result = spawnSync('bash', [SCRIPT, ...args], {
    encoding: 'utf8',
    env: { PATH: `${dir}:${process.env.PATH}` },
  })
  const read = (name) => (existsSync(join(dir, name)) ? readFileSync(join(dir, name), 'utf8') : '')
  const calls = read('calls.log').trim().split('\n').filter(Boolean)
  return {
    code: result.status,
    answer: result.stdout.trim(),
    error: result.stderr,
    build: calls.find((call) => call.startsWith('buildx build ')) ?? '',
    dockerfile: read('dockerfile'),
  }
}

test('the tested layers are published with the release version, and the digest is the answer', () => {
  const run = relabel()

  assert.deepEqual([run.code, run.answer], [0, PUBLISHED_DIGEST])
  for (const option of [
    '--platform linux/amd64',
    '--provenance=false',
    '--sbom=false',
    `--build-arg SOURCE_IMAGE=${SOURCE}`,
    '--build-arg APP_VERSION=6.4.1',
    `--tag ${TARGET}`,
    '--push',
  ]) {
    assert.ok(run.build.includes(option), `build should run with ${option}: ${run.build}`)
  }
})

test('the version is the only thing the build changes', () => {
  const instructions = relabel()
    .dockerfile.split('\n')
    .filter((line) => line.trim() !== '')

  assert.deepEqual(instructions, [
    'ARG SOURCE_IMAGE=scratch',
    'FROM ${SOURCE_IMAGE}',
    'ARG APP_VERSION',
    'ENV APP_VERSION=${APP_VERSION}',
    'LABEL org.opencontainers.image.version=${APP_VERSION}',
  ])
})

test('an arm64 image is relabelled for its own platform', () => {
  const run = relabel({ args: [SOURCE, 'linux/arm64', '6.4.1', TARGET] })

  assert.equal(run.code, 0)
  assert.ok(run.build.includes('--platform linux/arm64'))
})

test('a result with other layers than the tested image is refused', () => {
  const run = relabel({
    published: manifest([LAYERS[0], `sha256:${'9'.repeat(64)}`]),
  })

  assert.equal(run.code, 1)
  assert.equal(run.answer, '')
  assert.match(run.error, /does not have the layers of/)
})

test('a result that reports another version is refused', () => {
  for (const image of [config('APP_VERSION=6.4.0'), config()]) {
    const run = relabel({ image })

    assert.equal(run.code, 1)
    assert.equal(run.answer, '')
    assert.match(run.error, /expected '6\.4\.1'/)
  }
})

test('the last APP_VERSION of the image counts, as it does at runtime', () => {
  const run = relabel({
    image: config('APP_VERSION=6.4.0', 'APP_VERSION=6.4.1'),
  })

  assert.deepEqual([run.code, run.answer], [0, PUBLISHED_DIGEST])
})

test('a build that reports no digest is refused', () => {
  const run = relabel({ buildDigest: '' })

  assert.equal(run.code, 1)
  assert.match(run.error, /reported no image digest/)
})

test('a source that is an index is refused before anything is built', () => {
  const run = relabel({ source: index() })

  assert.equal(run.code, 1)
  assert.equal(run.build, '')
  assert.match(run.error, /is not a single-platform image/)
})

test('unusable arguments are refused before the registry is asked', () => {
  const cases = [
    [[`${REPOSITORY}:ci-abc-amd64`, 'linux/amd64', '6.4.1', TARGET], /pinned by digest/],
    [[SOURCE, 'linux/s390x', '6.4.1', TARGET], /Unsupported platform/],
    [[SOURCE, 'linux/amd64', 'latest', TARGET], /MAJOR\.MINOR\.PATCH/],
    [[SOURCE, 'linux/amd64', 'v6.4.1', TARGET], /MAJOR\.MINOR\.PATCH/],
    [[SOURCE, 'linux/amd64', '6.4.1', `${REPOSITORY}@${SOURCE_DIGEST}`], /must be a tag/],
  ]
  for (const [args, message] of cases) {
    const run = relabel({ args })

    assert.equal(run.code, 1, args.join(' '))
    assert.equal(run.build, '', args.join(' '))
    assert.match(run.error, message)
  }
})

// A promoted release reuses the images main built before the tag existed.
// Both architectures have to get the tag's version, from the same value.
const promoteStep = (job, next, step) => {
  const body = WORKFLOW.match(new RegExp(`\\n  ${job}:\\n([\\s\\S]*?)\\n  ${next}:\\n`))?.[1]
  assert.ok(body, `${job} job should exist`)
  const text = body.match(
    new RegExp(`      - name: ${step}\\n([\\s\\S]*?)(?=\\n      - name: |$)`)
  )?.[1]
  assert.ok(text, `${job} should have the step "${step}"`)
  return { body, text }
}

test('a promoted amd64 image is published with the version of its tag', () => {
  const { body, text } = promoteStep(
    'docker-push-amd64',
    'docker-push-arm64',
    'Reuse the already-tested amd64 image'
  )

  assert.match(text, /if: needs\.change-scope\.outputs\.mode == 'promote'/)
  assert.match(text, /APP_VERSION: \$\{\{ needs\.change-scope\.outputs\.app-version \}\}/)
  assert.match(
    text,
    /scripts\/relabel-image-version\.sh \\\n\s+"\$\{temporary_tag\}@\$\{tested_digest\}" linux\/amd64 "\$APP_VERSION" "\$release_tag"/
  )
  // The manifest job joins exactly what this step answers.
  assert.match(text, /echo "ref=\$\{release_tag\}@\$\{digest\}" >> "\$GITHUB_OUTPUT"/)
  assert.match(text, /echo "digest=\$\{digest\}" >> "\$GITHUB_OUTPUT"/)
  assert.match(
    body.slice(0, body.indexOf('- name: Reuse the already-tested amd64 image')),
    /sparse-checkout: \|\n(?: +scripts\/\S+\n)* +scripts\/relabel-image-version\.sh\n/,
    'the script should be checked out before it runs'
  )
})

test('a promoted arm64 image is published with the version of its tag', () => {
  const { body, text } = promoteStep(
    'docker-push-arm64',
    'docker-manifest',
    'Reuse the already-built arm64 image'
  )

  assert.match(text, /if: needs\.change-scope\.outputs\.mode == 'promote'/)
  assert.match(text, /APP_VERSION: \$\{\{ needs\.change-scope\.outputs\.app-version \}\}/)
  assert.match(
    text,
    /scripts\/relabel-image-version\.sh \\\n\s+"\$\{temporary_tag\}@\$\{built_digest\}" linux\/arm64 "\$APP_VERSION" "\$\{temporary_tag\}-release"/
  )
  assert.match(text, /echo "digest=\$\{digest\}" >> "\$GITHUB_OUTPUT"/)
  assert.match(
    body.slice(0, body.indexOf('- name: Reuse the already-built arm64 image')),
    /sparse-checkout: scripts\/relabel-image-version\.sh\n/,
    'the script should be checked out before it runs'
  )
})

test('the version of a release tag run is the tag itself', () => {
  assert.match(
    WORKFLOW,
    /version="\$\(node scripts\/resolve-app-version\.mjs --ref "\$GITHUB_REF_NAME"\)"/
  )
})
