import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test from 'node:test'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')

function quoted(block) {
  return [...block.matchAll(/'([a-z_]+)'/g)].map((m) => m[1])
}

function backendSources() {
  const php = readFileSync(join(root, 'backend/src/Entity/File.php'), 'utf8')
  const block = php.match(/public const SOURCES = \[(.*?)\];/s)
  assert.ok(block, 'File::SOURCES not found in backend/src/Entity/File.php')
  return quoted(block[1].replace(/\/\/.*$/gm, ''))
}

function frontendSources() {
  const ts = readFileSync(join(root, 'frontend/src/services/fileSources.ts'), 'utf8')
  const block = ts.match(/fileSourceSchema = z\.enum\(\[(.*?)\]\)/s)
  assert.ok(block, 'fileSourceSchema not found in frontend/src/services/fileSources.ts')
  return quoted(block[1])
}

function uploadSources() {
  const php = readFileSync(join(root, 'backend/src/Controller/FileController.php'), 'utf8')
  const block = php.match(/property: 'source', type: 'string', enum: \[(.*?)\]/)
  assert.ok(block, 'the upload source enum was not found in FileController')
  return quoted(block[1])
}

// The file list is parsed with fileSourceSchema. A source the backend stores
// and the schema does not know fails the whole parse, and the Library and the
// chat file picker then show no files at all.
test('the frontend file source enum lists exactly File::SOURCES', () => {
  assert.deepEqual(
    frontendSources().sort(),
    backendSources().sort(),
    'frontend/src/services/fileSources.ts and File::SOURCES must list the same values'
  )
})

test('every upload source the API documents is a File::SOURCES value', () => {
  const known = backendSources()
  for (const source of uploadSources()) {
    assert.ok(known.includes(source), `${source} is documented for upload but is not in File::SOURCES`)
  }
})

test('every file source has a label in every locale', () => {
  for (const locale of ['en', 'de', 'es', 'fr', 'tr']) {
    const files = JSON.parse(
      readFileSync(join(root, `frontend/src/i18n/locales/${locale}/files.json`), 'utf8')
    )
    const labels = findKey(files, 'sourceLabel')
    assert.ok(labels, `${locale}/files.json has no sourceLabel block`)
    for (const source of backendSources()) {
      assert.ok(labels[source], `${locale}/files.json has no sourceLabel.${source}`)
    }
  }
})

function findKey(node, key) {
  if (node === null || typeof node !== 'object') return null
  if (key in node) return node[key]
  for (const child of Object.values(node)) {
    const found = findKey(child, key)
    if (found) return found
  }
  return null
}
