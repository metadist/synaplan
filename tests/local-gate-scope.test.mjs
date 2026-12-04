import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

import {
  carriesOpenApi,
  classifyLocalGate,
  contentBefore,
  e2eGrep,
  runCli,
  sideOf,
} from '../scripts/local-gate-scope.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const MAKEFILE = readFileSync(join(ROOT, 'Makefile'), 'utf8')
const RUNNER = readFileSync(join(ROOT, 'scripts/local-gate.sh'), 'utf8')

const scope = (files, openApi = []) =>
  classifyLocalGate(files, { touchesOpenApi: (path) => openApi.includes(path) })

test('nothing to compare runs everything', () => {
  for (const files of [[], [''], undefined]) {
    const result = classifyLocalGate(files)
    assert.equal(result.backend, true)
    assert.equal(result.frontend, true)
    assert.equal(result.e2e, 'full')
  }
})

test('a path nobody listed runs everything', () => {
  for (const path of [
    'Makefile',
    'docker-compose.yml',
    '_docker/backend/Dockerfile',
    'scripts/clone-test-databases.sh',
    'plugins/synaform/backend/Service.php',
    'package-lock.json',
    '.nvmrc',
    'something-new/file.txt',
  ]) {
    assert.equal(sideOf(path), 'both', path)
    const result = scope([path])
    assert.deepEqual([result.backend, result.frontend, result.e2e], [true, true, 'full'], path)
  }
})

test('a backend change runs the backend side and the full browser suite', () => {
  const result = scope(['backend/src/Service/Memory/MemoryEmbeddingModelResolver.php'])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [true, false, 'full'])
})

test('a backend file with OpenAPI annotations also runs the frontend side', () => {
  const path = 'backend/src/Controller/ChatController.php'
  const result = scope([path], [path])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [true, true, 'full'])
  assert.equal(sideOf('backend/config/packages/nelmio_api_doc.yaml'), 'both')
})

test('OpenAPI is detected from the file, and a missing file counts', () => {
  const root = mkdtempSync(join(tmpdir(), 'gate-scope-'))
  mkdirSync(join(root, 'backend/src/Controller'), { recursive: true })
  mkdirSync(join(root, 'backend/src/Service'), { recursive: true })
  writeFileSync(
    join(root, 'backend/src/Controller/A.php'),
    '<?php\nuse OpenApi\\Attributes as OA;\n'
  )
  writeFileSync(join(root, 'backend/src/Service/B.php'), '<?php\nfinal class B {}\n')
  assert.equal(carriesOpenApi('backend/src/Controller/A.php', root), true)
  assert.equal(carriesOpenApi('backend/src/Service/B.php', root), false)
  assert.equal(carriesOpenApi('backend/src/Service/Deleted.php', root), true)
  assert.equal(carriesOpenApi('backend/tests/Unit/ATest.php', root), false)
  assert.equal(carriesOpenApi('frontend/src/App.vue', root), false)
})

test('a file that lost its OpenAPI attributes still counts for both sides', () => {
  const root = mkdtempSync(join(tmpdir(), 'gate-scope-'))
  const git = (...args) => execFileSync('git', args, { cwd: root, stdio: 'ignore' })
  const file = join(root, 'backend/src/Controller/A.php')
  mkdirSync(dirname(file), { recursive: true })
  writeFileSync(file, '<?php\nuse OpenApi\\Attributes as OA;\n')
  git('init', '-q', '-b', 'main')
  git('add', '.')
  git('-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'base')
  writeFileSync(file, '<?php\nfinal class A {}\n')
  writeFileSync(join(root, 'backend/src/Controller/New.php'), '<?php\nfinal class N {}\n')

  const before = contentBefore('main', root)
  assert.equal(carriesOpenApi('backend/src/Controller/A.php', root), false)
  assert.equal(carriesOpenApi('backend/src/Controller/A.php', root, before), true)
  assert.equal(carriesOpenApi('backend/src/Controller/New.php', root, before), false)
  assert.equal(contentBefore('no-such-ref', root)('backend/src/Controller/A.php'), '')
})

test('backend tests alone need no browser run', () => {
  const result = scope(['backend/tests/Unit/Service/FooTest.php'])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [true, false, 'none'])
})

test('a frontend screen runs the frontend side and a targeted browser run', () => {
  const result = scope([
    'frontend/src/components/widgets/ChatWidget.vue',
    'frontend/src/i18n/locales/en/chat.json',
    'frontend/tests/unit/components/widgets/ChatWidgetDoneMarker.spec.ts',
  ])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [false, true, 'targeted'])
  assert.equal(e2eGrep(result), '@smoke')
  assert.equal(e2eGrep(result, ['widget.spec.ts']), '@smoke|widget.spec.ts')
})

test('frontend code with a wide reach runs the full browser suite', () => {
  for (const path of [
    'frontend/src/router/index.ts',
    'frontend/src/stores/auth.ts',
    'frontend/src/services/api/httpClient.ts',
    'frontend/src/composables/useLiveVoice.ts',
    'frontend/src/style.css',
    'frontend/src/main.ts',
    'frontend/tests/e2e/helpers/chat.ts',
    'frontend/tests/e2e/playwright.config.ts',
    'frontend/package.json',
    'frontend/vite.config.ts',
  ]) {
    const result = scope([path, 'frontend/src/components/ChatInput.vue'])
    assert.deepEqual([result.backend, result.frontend, result.e2e], [false, true, 'full'], path)
  }
})

test('changed spec files alone run exactly those specs', () => {
  const result = scope([
    'frontend/tests/e2e/tests/redirects.spec.ts',
    'frontend/tests/e2e/tests/redirects-dedicated.spec.ts',
    'docs/E2E_TESTING.md',
  ])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [false, true, 'specs'])
  assert.equal(e2eGrep(result), 'redirects-dedicated.spec.ts|redirects.spec.ts')
})

test('a changed spec joins the smoke tests of a targeted run', () => {
  const result = scope([
    'frontend/src/views/FilesView.vue',
    'frontend/tests/e2e/tests/files.spec.ts',
  ])
  assert.equal(result.e2e, 'targeted')
  assert.equal(e2eGrep(result, ['hub.spec.ts', 'files.spec.ts']), '@smoke|files.spec.ts|hub.spec.ts')
})

test('docs, workflows, sidecars and root tests run neither side', () => {
  const result = scope([
    'docs/E2E_TESTING.md',
    'AGENTS.md',
    '.github/workflows/ci.yml',
    'sidecars/synaplan-voice/src/session.js',
    'deploy/aws/cloudformation/synaplan-new-vpc.yaml',
    'tests/ci-graph.test.mjs',
    '_devextras/planning/notes.md',
  ])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [false, false, 'none'])
  assert.equal(e2eGrep(result), '')
})

test('a markdown file inside a side belongs to that side', () => {
  assert.equal(sideOf('frontend/README.md'), 'frontend')
  assert.equal(sideOf('backend/README.md'), 'backend')
  assert.equal(sideOf('README.md'), 'none')
})

test('one wide path in a mixed change wins', () => {
  const result = scope(['docs/a.md', 'frontend/src/components/A.vue', 'docker-compose.yml'])
  assert.deepEqual([result.backend, result.frontend, result.e2e], [true, true, 'full'])
})

test('only a spec file name may enter the grep expression', () => {
  const targeted = scope(['frontend/src/views/FilesView.vue'])
  for (const bad of ['$(rm -rf x).spec.ts', 'a b.spec.ts', "x'.spec.ts", 'files.ts', '@ci']) {
    assert.throws(() => e2eGrep(targeted, [bad]), /not a spec file name/, bad)
  }
  assert.equal(e2eGrep(scope(['backend/src/A.php']), ['files.spec.ts']), '')
})

test('the command line prints one decision per line', () => {
  const dir = mkdtempSync(join(tmpdir(), 'gate-scope-'))
  const list = join(dir, 'files.txt')
  writeFileSync(list, 'frontend/src/views/FilesView.vue\n\n')
  const output = runCli(['--files-from', list], { E2E_SPECS: 'files.spec.ts, hub.spec.ts' })
  assert.deepEqual(output.split('\n').slice(0, 4), [
    'backend=false',
    'frontend=true',
    'e2e=targeted',
    'e2e_grep=@smoke|files.spec.ts|hub.spec.ts',
  ])
  assert.match(output, /^reason=.+$/m)
})

test('outside a git checkout the script decides for everything', () => {
  const dir = mkdtempSync(join(tmpdir(), 'gate-scope-'))
  const output = execFileSync('node', [join(ROOT, 'scripts/local-gate-scope.mjs')], {
    cwd: dir,
    encoding: 'utf8',
    env: { ...process.env, GIT_CEILING_DIRECTORIES: dirname(dir) },
  })
  assert.match(output, /^backend=true$/m)
  assert.match(output, /^frontend=true$/m)
  assert.match(output, /^e2e=full$/m)
})

test('the make targets cover what the single gate ran before', () => {
  const recipe = (target) =>
    MAKEFILE.match(new RegExp(`^${target}:.*\\n((?:\\t.*\\n)+)`, 'm'))?.[1] ?? ''
  assert.match(recipe('ci-local'), /scripts\/local-gate\.sh ci/)
  assert.match(recipe('ci-local-full'), /SCOPE=all bash scripts\/local-gate\.sh ci/)
  for (const step of ['-C backend lint', '-C backend phpstan', '-C backend deptrac', '-C backend test']) {
    assert.ok(recipe('ci-local-backend').includes(step), step)
  }
  for (const step of ['-C frontend lint', '-C frontend test', '-C frontend check-types']) {
    assert.ok(recipe('ci-local-frontend').includes(step), step)
  }
  assert.match(recipe('test-e2e-scope'), /scripts\/local-gate\.sh e2e/)
})

test('the runner falls back to everything when the script cannot decide', () => {
  assert.match(RUNNER, /backend=true frontend=true reason="could not classify/)
  assert.match(RUNNER, /mode=full grep="" reason="could not classify/)
  assert.match(RUNNER, /\*\) "\$MAKE" test-e2e ;;/)
})
