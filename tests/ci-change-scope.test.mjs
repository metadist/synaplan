import assert from 'node:assert/strict'
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'

import { CATALOG_PATHS } from '../scripts/read-release-version.mjs'
import {
  classifyCiChangeScope,
  isDocsOnlyChange,
  isDocsPath,
  isPinOnlyChange,
  isPinPath,
  runCli,
  decodeListedDiff,
  diffListTruncated,
  sidecarResultOk,
  sidecarsForChange,
} from '../scripts/ci-change-scope.mjs'

const catalogFiles = [...CATALOG_PATHS]

test('every catalog pin path is a thin-CI path', () => {
  for (const path of catalogFiles) {
    assert.equal(isPinPath(path), true, path)
  }
})

test('the Umbrel package prefix is a thin-CI path', () => {
  assert.equal(isPinPath('deploy/umbrel/synaplan/exports.sh'), true)
  assert.equal(isPinPath('deploy/umbrel/synaplan/data/config.json'), true)
})

test('application paths are not thin-CI paths', () => {
  assert.equal(isPinPath('backend/src/Kernel.php'), false)
  assert.equal(isPinPath('frontend/src/App.vue'), false)
  assert.equal(isPinPath('deploy/aws/cloudformation/synaplan-new-vpc.yaml'), false)
  assert.equal(isPinPath(''), false)
  assert.equal(isPinPath('__unknown__'), false)
})

test('an empty or unreadable diff is not pin-only (fail closed)', () => {
  assert.equal(isPinOnlyChange([]), false)
  assert.equal(isPinOnlyChange(['__unknown__']), false)
  assert.equal(isPinOnlyChange(['', '  ']), false)
})

test('the bot install commit is pin-only', () => {
  assert.equal(isPinOnlyChange(catalogFiles), true)
  assert.equal(
    isPinOnlyChange([...catalogFiles, 'deploy/umbrel/synaplan/exports.sh']),
    true
  )
})

test('a pin commit that also touches application code is not pin-only', () => {
  assert.equal(isPinOnlyChange([...catalogFiles, 'backend/src/Kernel.php']), false)
})

test('classifies a pin-only pull request as thin', () => {
  const result = classifyCiChangeScope({
    eventName: 'pull_request',
    ref: 'refs/pull/1753/merge',
    files: catalogFiles,
  })

  assert.deepEqual(result, {
    mode: 'thin',
    reason: 'only deployment catalog pins changed',
  })
})

test('classifies a pin-only main push as thin', () => {
  const result = classifyCiChangeScope({
    eventName: 'push',
    ref: 'refs/heads/main',
    files: catalogFiles,
  })

  assert.equal(result.mode, 'thin')
})

test('classifies a code push as heavy', () => {
  const result = classifyCiChangeScope({
    eventName: 'push',
    ref: 'refs/heads/main',
    files: ['frontend/src/App.vue'],
  })

  assert.deepEqual(result, {
    mode: 'heavy',
    reason: 'application or unlisted paths changed',
  })
})

test('promotes a plain release tag when the main image is reusable', () => {
  const result = classifyCiChangeScope({
    eventName: 'push',
    ref: 'refs/tags/v4.7.1',
    canPromote: true,
  })

  assert.equal(result.mode, 'promote')
})

test('rebuilds a plain release tag when the main image is missing', () => {
  const result = classifyCiChangeScope({
    eventName: 'push',
    ref: 'refs/tags/v4.7.1',
    canPromote: false,
    files: catalogFiles,
  })

  assert.equal(result.mode, 'heavy')
  assert.match(result.reason, /without a reusable main image/)
})

test('keeps a pre-release tag on the full publish path', () => {
  const result = classifyCiChangeScope({
    eventName: 'push',
    ref: 'refs/tags/v5.0.0-rc.1',
    canPromote: true,
  })

  assert.deepEqual(result, {
    mode: 'heavy',
    reason: 'non-plain tag; full publish path',
  })
})

// The watchdog binary ships inside the backend image, which every heavy run
// builds and main publishes. The other sidecars have images of their own.
test('a heavy run outside the sidecars tests the watchdog and no other sidecar', () => {
  for (const files of [['_devextras/planning/AGENTS.md'], ['backend/src/Kernel.php'], ['frontend/src/App.vue']]) {
    for (const [eventName, ref] of [
      ['pull_request', 'refs/pull/2651/merge'],
      ['push', 'refs/heads/main'],
    ]) {
      assert.deepEqual(
        sidecarsForChange({ eventName, ref, files, mode: 'heavy' }),
        { compute: false, watchdog: true, egress: false, transcriber: false, voice: false },
        `${eventName} ${files[0]}`
      )
    }
  }
})

test('outside a heavy run the watchdog goes by its own paths', () => {
  const base = { eventName: 'pull_request', ref: 'refs/pull/1/merge' }
  assert.equal(sidecarsForChange({ ...base, files: ['docs/ADMIN.md'], mode: 'docs' }).watchdog, false)
  assert.equal(sidecarsForChange({ ...base, files: ['docs/ADMIN.md'] }).watchdog, false)
  assert.equal(sidecarsForChange({ ...base, files: ['sidecars/synaplan-watchdog/go.mod'] }).watchdog, true)
  assert.equal(sidecarsForChange({ ...base, files: ['backend/src/Kernel.php'], mode: 'thin' }).watchdog, false)
})

test('each sidecar runs only for its own paths', () => {
  assert.equal(
    sidecarsForChange({
      eventName: 'pull_request',
      ref: 'refs/pull/1/merge',
      files: ['sidecars/synaplan-compute/main.go'],
      mode: 'heavy',
    }).compute,
    true
  )
  assert.equal(
    sidecarsForChange({
      eventName: 'pull_request',
      ref: 'refs/pull/1/merge',
      files: ['sidecars/synaplan-transcriber/src/index.js'],
      mode: 'heavy',
    }).transcriber,
    true
  )
  assert.equal(
    sidecarsForChange({
      eventName: 'pull_request',
      ref: 'refs/pull/1/merge',
      files: ['frontend/src/App.vue', 'sidecars/synaplan-voice/src/index.js'],
      mode: 'heavy',
    }).voice,
    true
  )
  const watchdog = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['sidecars/synaplan-watchdog/cmd/synaplan-watchdog/main.go'],
    mode: 'heavy',
  })
  assert.equal(watchdog.watchdog, true)
  assert.equal(watchdog.compute, false)
  assert.equal(watchdog.egress, false)
  // The watchdog binary is built in a stage of the backend image.
  const backendImage = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['_docker/backend/Dockerfile'],
    mode: 'heavy',
  })
  assert.equal(backendImage.watchdog, true)
  assert.equal(backendImage.compute, false)
  assert.equal(backendImage.egress, false)
  const egress = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['sidecars/synaplan-egress/internal/proxy/server.go'],
    mode: 'heavy',
  })
  assert.equal(egress.egress, true)
  assert.equal(egress.compute, false)
})

test('an unknown diff, a CI rule change or a changed sidecar gate script tests every sidecar', () => {
  for (const files of [
    [],
    ['__unknown__'],
    ['.github/workflows/ci.yml'],
    ['scripts/dockerfile-go-version.sh'],
    ['scripts/go-advisory-gate.mjs'],
    ['scripts/npm-audit-gate.sh'],
  ]) {
    assert.deepEqual(
      sidecarsForChange({ eventName: 'pull_request', ref: 'refs/pull/1/merge', files, mode: 'heavy' }),
      { compute: true, watchdog: true, egress: true, transcriber: true, voice: true },
      files.join(',') || '(empty)'
    )
  }
})

test('a listed diff is decoded from text, and a capped one is unknown', () => {
  const renamed = decodeListedDiff(
    'pull_request',
    'F\tarchive/transcriber-index.js\nP\tsidecars/synaplan-transcriber/src/index.js\n'
  )
  assert.equal(renamed.truncated, false)
  assert.deepEqual(renamed.paths, [
    'archive/transcriber-index.js',
    'sidecars/synaplan-transcriber/src/index.js',
  ])

  const capped = decodeListedDiff('push', Array.from({ length: 300 }, (_, i) => `F\tfile-${i}.txt`).join('\n'))
  assert.equal(capped.truncated, true)
  assert.deepEqual(capped.paths, ['__unknown__'])
})

test('a file list at the GitHub cap is incomplete', () => {
  assert.equal(diffListTruncated('pull_request', 2999), false)
  assert.equal(diffListTruncated('pull_request', 3000), true)
  assert.equal(diffListTruncated('push', 299), false)
  assert.equal(diffListTruncated('push', 300), true)
  assert.equal(diffListTruncated('workflow_dispatch', 1), true)
})

test('a rename out of a sidecar still selects it when the old path is listed', () => {
  const destinationOnly = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['archive/transcriber-index.js'],
    mode: 'heavy',
  })
  assert.equal(destinationOnly.transcriber, false)

  const withPreviousPath = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['archive/transcriber-index.js', 'sidecars/synaplan-transcriber/src/index.js'],
    mode: 'heavy',
  })
  assert.equal(withPreviousPath.transcriber, true)
  assert.equal(withPreviousPath.compute, false)
  assert.equal(withPreviousPath.voice, false)
})

test('a compose or socket-guard change does not pull in the Go suite', () => {
  const result = sidecarsForChange({
    eventName: 'pull_request',
    ref: 'refs/pull/1/merge',
    files: ['docker-compose.yml', 'deploy/compose.yaml'],
    mode: 'heavy',
  })

  assert.equal(result.compute, false)
})

test('a required sidecar must succeed; a skipped one is only ok when it was not required', () => {
  assert.equal(sidecarResultOk(true, 'success'), true)
  assert.equal(sidecarResultOk('true', 'skipped'), false)
  assert.equal(sidecarResultOk('true', 'cancelled'), false)
  assert.equal(sidecarResultOk('true', 'failure'), false)
  assert.equal(sidecarResultOk('false', 'skipped'), true)
  assert.equal(sidecarResultOk(false, 'success'), true)
  assert.equal(sidecarResultOk('', 'cancelled'), false)
})

test('thin and promote skip sidecars; a rebuild tag does not', () => {
  assert.deepEqual(
    sidecarsForChange({ eventName: 'push', ref: 'refs/heads/main', files: ['frontend/src/App.vue'], mode: 'thin' }),
    { compute: false, watchdog: false, egress: false, transcriber: false, voice: false }
  )
  assert.equal(
    sidecarsForChange({ eventName: 'push', ref: 'refs/tags/v4.7.1', mode: 'promote' }).compute,
    false
  )
  assert.equal(
    sidecarsForChange({ eventName: 'push', ref: 'refs/tags/v4.7.1', mode: 'heavy' }).compute,
    true
  )
})

test('the CLI writes mode and reason for a pin-only diff', () => {
  const list = join(mkdtempSync(join(tmpdir(), 'ci-scope-')), 'files.txt')
  writeFileSync(list, `${catalogFiles.join('\n')}\n`)

  const output = runCli([
    '--event',
    'push',
    '--ref',
    'refs/heads/main',
    '--can-promote',
    'false',
    '--files-from',
    list,
  ])
  assert.match(output, /^mode=thin\n/)
  assert.match(output, /reason=only deployment catalog pins changed\n/)

  const promoted = runCli([
    '--event',
    'push',
    '--ref',
    'refs/tags/v4.7.1',
    '--can-promote',
    'true',
  ])
  assert.match(promoted, /^mode=promote\n/)
})

const pullRequest = (files) =>
  classifyCiChangeScope({ eventName: 'pull_request', ref: 'refs/pull/1/merge', files })

test('documentation is docs/, a root Markdown file, or the licence', () => {
  for (const path of [
    'docs/E2E_TESTING.md',
    'docs/images/tour/chat.png',
    './docs/README.md',
    'README.md',
    'AGENTS.md',
    'SECURITY.md',
    'LICENSE',
  ]) {
    assert.equal(isDocsPath(path), true, path)
  }
})

// Markdown next to code can be read by that code: a deployment guide a test
// checks, a prompt file, a fixture. Only the two listed places are safe.
test('Markdown below another directory is not documentation', () => {
  for (const path of [
    'backend/README.md',
    'frontend/README.md',
    'deploy/README.md',
    'deploy/coolify/README.md',
    'sidecars/synaplan-compute/README.md',
    '_devextras/planning/AGENTS.md',
    '.github/pull_request_template.md',
    'plugins/demo/README.md',
    'docs',
    'docsx/guide.md',
    'docs/../backend/src/Kernel.php',
    '../README.md',
    'Makefile',
    'package-lock.json',
    'install.sh',
    'LICENSE.txt',
    '',
    '__unknown__',
  ]) {
    assert.equal(isDocsPath(path), false, path)
  }
})

test('an empty or unreadable diff is not docs-only (fail closed)', () => {
  assert.equal(isDocsOnlyChange([]), false)
  assert.equal(isDocsOnlyChange(['__unknown__']), false)
  assert.equal(isDocsOnlyChange(['docs/ADMIN.md', '__unknown__']), false)
  assert.equal(isDocsOnlyChange(['', '  ']), false)
})

test('classifies a documentation pull request as docs', () => {
  assert.deepEqual(pullRequest(['docs/ADMIN.md', 'README.md', 'docs/images/admin.png']), {
    mode: 'docs',
    reason: 'only documentation changed in this pull request',
  })
})

test('one path outside the documentation keeps the full run', () => {
  for (const extra of [
    'backend/src/Kernel.php',
    'frontend/src/App.vue',
    '.github/workflows/ci.yml',
    'scripts/ci-change-scope.mjs',
    'deploy/README.md',
    'docker-compose.yml',
  ]) {
    assert.equal(pullRequest(['docs/ADMIN.md', extra]).mode, 'heavy', extra)
  }
})

test('a file renamed out of the code into docs/ keeps the full run', () => {
  const { paths } = decodeListedDiff(
    'pull_request',
    'F\tdocs/OLD_SERVICE.md\nP\tbackend/src/Service/OldService.php\n'
  )

  assert.equal(pullRequest(paths).mode, 'heavy')
})

test('documentation mixed with a catalog pin keeps the full run', () => {
  assert.equal(pullRequest(['docs/ADMIN.md', catalogFiles[0]]).mode, 'heavy')
})

// Main publishes the ci-<sha> images a release tag promotes, and a tag ships
// a release. Neither may skip the build because the diff was documentation.
test('only a pull request gets the docs mode', () => {
  for (const [eventName, ref] of [
    ['push', 'refs/heads/main'],
    ['push', 'refs/tags/v4.2.0'],
    ['push', 'refs/tags/v4.2.0-rc.1'],
    ['workflow_dispatch', 'refs/heads/main'],
    ['merge_group', 'refs/heads/gh-readonly-queue/main/pr-1'],
    [undefined, undefined],
  ]) {
    const result = classifyCiChangeScope({ eventName, ref, files: ['docs/ADMIN.md'] })
    assert.equal(result.mode, 'heavy', `${eventName} ${ref}`)
  }
})

test('a docs run asks for no sidecar', () => {
  assert.deepEqual(
    sidecarsForChange({
      eventName: 'pull_request',
      ref: 'refs/pull/1/merge',
      files: ['docs/ADMIN.md', 'README.md'],
      mode: 'docs',
    }),
    { compute: false, watchdog: false, egress: false, transcriber: false, voice: false }
  )
})

test('the CLI writes the docs mode for a documentation pull request', () => {
  const dir = mkdtempSync(join(tmpdir(), 'ci-scope-docs-'))
  const list = join(dir, 'files.txt')
  writeFileSync(list, 'docs/ADMIN.md\nCONTRIBUTING.md\n')

  const out = runCli(['--event', 'pull_request', '--ref', 'refs/pull/1/merge', '--files-from', list])

  assert.match(out, /^mode=docs$/m)
  assert.match(out, /^transcriber=false$/m)
})

// The gate must know every mode the script can return, or a docs run ends in
// "unknown CI change scope". It accepts docs on a pull request only, and no
// job that publishes or deploys may start from a docs run.
test('the workflow gate accepts the docs mode on a pull request only', () => {
  const workflow = readFileSync(new URL('../.github/workflows/ci.yml', import.meta.url), 'utf8')
  const gate = workflow.slice(workflow.indexOf('\n  all-checks-passed:'))
  const docsCase = gate.slice(gate.indexOf('\n            docs)'), gate.indexOf('\n            promote)'))

  assert.match(docsCase, /\[ "\$EVENT" = pull_request \] \|\| fail /)
  for (const mode of ['heavy', 'thin', 'docs', 'promote']) {
    assert.match(gate, new RegExp(`\\n            ${mode}\\)\\n`), mode)
  }
})

test('no job runs because the mode is docs', () => {
  const workflow = readFileSync(new URL('../.github/workflows/ci.yml', import.meta.url), 'utf8')

  assert.doesNotMatch(workflow, /outputs\.mode == 'docs'/)
  for (const line of workflow.split('\n').filter((row) => /outputs\.mode != '/.test(row))) {
    assert.match(line, /mode != '(thin|promote)'/, line.trim())
  }
})
