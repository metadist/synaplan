// The backend container does not see docs/, so the PHPUnit test of the export
// checks project.json against a copy of the published schema. Both must be the
// same file.
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8')

test('the schema the export is tested against is the published one', () => {
  assert.equal(
    read('backend/tests/Fixtures/schemas/project-export.schema.json'),
    read('docs/schemas/project-export.schema.json')
  )
})
