// The cases of `scripts/notes-only-diff.mjs`: what counts as a comment line,
// what a ledger may lose, and the answer for a checkout that differs from its
// base in notes only, in code, or in a file the script cannot judge.

import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { chmodSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

import { LEDGERS, codeChange, codeLines, judge, ledgerLoss } from '../scripts/notes-only-diff.mjs'

const SCRIPT = join(dirname(fileURLToPath(import.meta.url)), '../scripts/notes-only-diff.mjs')
const [BACKEND_LEDGER, FRONTEND_LEDGER] = LEDGERS

/** The numbers of the lines the script reads as code, counted from 1. */
const codeAt = (lines, path) => codeLines(lines.join('\n'), path).map((line) => line.number)

const ledger = (files, comment = 'ledger') =>
  `${JSON.stringify({ _comment: comment, files }, null, 2)}\n`

test('a line that starts with // is a comment, a // after code is not', () => {
  const lines = [
    '<?php',
    '// a note at the margin',
    '    // an indented note',
    '$total = $a + $b; // sum',
    '$url = "https://example.test";',
  ]

  assert.deepEqual(codeAt(lines, 'src/A.php'), [1, 4, 5])
})

test('a block opened by a line that starts with /* is a comment to its closing line', () => {
  const lines = [
    '/**',
    ' * An intro.',
    '',
    ' * Its second paragraph.',
    ' */',
    'export const a = 1',
    '  /* one line */',
    'export const b = 2',
  ]

  assert.deepEqual(codeAt(lines, 'src/a.ts'), [6, 8])
})

test('a /* in the middle of a line opens nothing', () => {
  const lines = [
    '<?php',
    "$files = glob($dir.'/*.php');",
    '$count = count($files);',
    "$pattern = '*/';",
  ]

  assert.deepEqual(codeAt(lines, 'src/A.php'), [1, 2, 3, 4])
})

test('a line that starts with * is a comment only inside a block', () => {
  const lines = ['<?php', '$area = $width', '    * $height;', '/*', ' * inside the block', ' */']

  assert.deepEqual(codeAt(lines, 'src/A.php'), [1, 2, 3])
})

test('text after the closing */ makes the line code', () => {
  const lines = [
    '/* a note */ export const a = 1',
    '/*',
    ' * a note',
    ' */ export const b = 2',
    '/* a note */',
    '/* one */ /* two',
    'export const c = 3',
  ]

  assert.deepEqual(codeAt(lines, 'src/a.ts'), [1, 4, 6, 7])
})

test('a blank line is never code', () => {
  assert.deepEqual(codeAt(['', '   ', '\t', 'export const a = 1', ''], 'src/a.ts'), [4])
})

test('every line of a PHP heredoc is code, a blank one and one that looks like a note too', () => {
  const lines = [
    '<?php',
    '$prompt = <<<TXT',
    '    // Not a note: the model reads this line.',
    '',
    '    /* nor this */',
    '    TXTURE is no end',
    "    TXT.' and more';",
    '// a note again',
    "$sql = <<<'SQL'",
    '',
    'SQL;',
    '',
    '// a note',
  ]

  assert.deepEqual(codeAt(lines, 'src/A.php'), [1, 2, 3, 4, 5, 6, 7, 9, 10, 11])
  assert.deepEqual(codeAt(['const a = b <<<TXT', '', '// a note'], 'src/a.ts'), [1])
})

test('a PHP line comment that holds ?> is code, and so is every line after it', () => {
  const lines = ['<?php', '// A note. ?>EXPOSED<?php', '// a note', '$a = 1;', "$xml = '<?xml ?>';"]

  assert.deepEqual(codeAt(lines, 'src/A.php'), [1, 2, 3, 4, 5])
  assert.deepEqual(codeAt(['<?php', "$xml = '<?xml ?>';", '// a note'], 'src/A.php'), [1, 2])
  assert.deepEqual(codeAt(['<?php', '/* ?> */', '// a note'], 'src/A.php'), [1])
  assert.notEqual(
    codeChange(
      '<?php\n// A note.\n$a = 1;\n',
      '<?php\n// A note. ?>EXPOSED<?php\n$a = 1;\n',
      'A.php'
    ),
    null
  )
})

test('every line inside a template literal is code, a blank one and one that looks like a note too', () => {
  const lines = [
    'const page = `',
    '// Not a note: the page shows this line.',
    '',
    '  /* nor this */',
    '${total(',
    '  // a note inside the code of the template',
    '  items,',
    ')}`',
    '// a note again',
    "const tick = '`' // a quoted backtick opens nothing",
    '// a note',
    'const re = /[`\'"]/g // nor does one in a regular expression',
    '// a note',
    'const half = total / 2 + `${a / b}` / 3',
    '// a note',
  ]

  assert.deepEqual(codeAt(lines, 'src/a.ts'), [1, 2, 3, 4, 5, 7, 8, 10, 12, 14])
  assert.notEqual(
    codeChange('const a = `\n// one\n`\n', 'const a = `\n// two\n`\n', 'src/a.ts'),
    null
  )
  assert.notEqual(codeChange('const a = `\nx\n`\n', 'const a = `\n\nx\n`\n', 'src/a.ts'), null)
})

test('a line inside a quoted string of several lines is code', () => {
  assert.deepEqual(
    codeAt(['<?php', "$sql = 'SELECT 1", '', '// not a note', "FROM t';", '// a note'], 'a.php'),
    [1, 2, 3, 4, 5]
  )
  assert.deepEqual(
    codeAt(["const a = 'one \\", '// not a note \\', "two'", '// a note'], 'a.ts'),
    [1, 2, 3]
  )
  assert.deepEqual(
    codeAt(['<?php', '#[Attribute]', "# it's a note", '// a note'], 'a.php'),
    [1, 2, 3]
  )
})

test('where the strings cannot be followed, every later line is code', () => {
  assert.deepEqual(
    codeAt(["const a = 'open", '// a note', '', 'const b = 1'], 'src/a.ts'),
    [1, 2, 3, 4]
  )
  assert.deepEqual(codeAt(['const re = /open', '// a note'], 'src/a.ts'), [1, 2])
})

test('a component reads <!-- in its markup, // and /* in its script, /* in its style', () => {
  const lines = [
    '<!-- a note above the template -->',
    '<template>',
    '  <!--',
    '    a note of several lines',
    '  -->',
    '  <p>',
    '    // text a visitor reads',
    '    /* text a visitor reads */',
    '  </p>',
    '  <!-- a note --> <span>code</span>',
    '</template>',
    '<script setup lang="ts">',
    '/**',
    ' * The intro.',
    ' */',
    '// a note',
    '<!-- not a comment in a script -->',
    'const a = 1',
    '</script>',
    '<style scoped>',
    '/* a note */',
    '// not a comment in CSS',
    '.a { color: red; }',
    '</style>',
  ]

  assert.deepEqual(
    codeAt(lines, 'src/A.vue'),
    [2, 6, 7, 8, 9, 10, 11, 12, 17, 18, 19, 20, 22, 23, 24]
  )
})

test('a script that opens and closes on one line does not change what the next lines are', () => {
  const lines = [
    '<script setup lang="ts">const a = 1</script>',
    '// text, not a note',
    '<!-- a note -->',
  ]

  assert.deepEqual(codeAt(lines, 'src/A.vue'), [1, 2])
})

test('every line before the PHP opening tag is code: PHP prints it', () => {
  assert.deepEqual(
    codeAt(['// Intro', '', '<?php', '// a note', '$a = 1;'], 'src/A.php'),
    [1, 2, 3, 5]
  )
  assert.deepEqual(codeAt(['<p>', '<?= $a ?>', '// printed'], 'src/A.php'), [1, 2, 3])
  assert.notEqual(codeChange('<?php\n$a = 1;\n', '// Intro\n<?php\n$a = 1;\n', 'src/A.php'), null)
  assert.notEqual(codeChange('<?php\n$a = 1;\n', '\n<?php\n$a = 1;\n', 'src/A.php'), null)
  // The opening tag starts code on its own line: a string opened there runs on.
  assert.deepEqual(
    codeAt(["<?php $sql = 'SELECT 1", '// not a note', "';"], 'src/A.php'),
    [1, 2, 3]
  )
})

test('a string opened on the line of the opening script tag runs on', () => {
  const before = '<script setup lang="ts">const text = `\n// one\n`\n</script>\n'
  const after = '<script setup lang="ts">const text = `\n// two\n`\n</script>\n'

  assert.notEqual(codeChange(before, after, 'src/A.vue'), null)
  assert.deepEqual(
    codeAt(
      ['<script setup lang="ts" generic="T extends Array<string>">', '// a note'],
      'src/A.vue'
    ),
    [1]
  )
})

test('a closing script tag ends the script part wherever it stands', () => {
  const lines = [
    '<script setup lang="ts">',
    '// a note </script>',
    '// text a visitor reads',
    '<script setup lang="ts">',
    'const a = `',
    '</script>',
    '<!-- a note -->',
  ]

  assert.deepEqual(codeAt(lines, 'src/A.vue'), [1, 2, 3, 4, 5, 6])
})

test('<!-- opens no comment in a .php or a .ts file', () => {
  assert.deepEqual(codeAt(['<!-- markup -->', '<?php'], 'src/a.php'), [1, 2])
  assert.deepEqual(codeAt(['<!-- markup -->', 'export {}'], 'src/a.ts'), [1, 2])
})

test('added, changed and removed notes leave the code as it was', () => {
  const before = ['<?php', '// old note', 'function a() {', '    return 1;', '}'].join('\n')
  const after = [
    '<?php',
    '',
    '/**',
    ' * What a() returns.',
    ' */',
    'function a() {',
    '    // new note',
    '    return 1;',
    '}',
  ].join('\n')

  assert.equal(codeChange(before, after, 'src/a.php'), null)
})

test('a changed, removed, added, moved or re-indented code line is found', () => {
  const before = ['const a = 1', 'const b = 2', 'const c = 3'].join('\n')
  const changed = (lines) => codeChange(before, lines.join('\n'), 'src/a.ts')

  assert.deepEqual(changed(['const a = 1', 'const b = 20', 'const c = 3']), {
    before: { number: 2, text: 'const b = 2' },
    after: { number: 2, text: 'const b = 20' },
  })
  assert.deepEqual(changed(['const a = 1', 'const b = 2']), {
    before: { number: 3, text: 'const c = 3' },
    after: null,
  })
  assert.deepEqual(
    changed(['// note', 'const a = 1', 'const b = 2', 'const c = 3', 'const d = 4']),
    {
      before: null,
      after: { number: 5, text: 'const d = 4' },
    }
  )
  assert.notEqual(changed(['const b = 2', 'const a = 1', 'const c = 3']), null)
  assert.notEqual(changed(['const a = 1', '  const b = 2', 'const c = 3']), null)
})

test('a note moved onto a code line, and code swallowed by a new block, change the code', () => {
  const before = ['// the sum', '$total = $a + $b;', '$count = 2;'].join('\n')

  assert.notEqual(
    codeChange(before, '$total = $a + $b; // the sum\n$count = 2;', 'src/a.php'),
    null
  )
  assert.notEqual(
    codeChange(
      before,
      ['// the sum', '/*', '$total = $a + $b;', '*/', '$count = 2;'].join('\n'),
      'a.php'
    ),
    null
  )
})

test('a ledger may lose entries and nothing else', () => {
  const before = ledger(['src/A.php', 'src/B.php', 'src/C.php'])

  assert.equal(ledgerLoss(before, before), 0)
  assert.equal(ledgerLoss(before, ledger(['src/A.php', 'src/C.php'])), 1)
  assert.equal(ledgerLoss(before, ledger([])), 3)
  assert.throws(() => ledgerLoss(before, ledger(['src/A.php', 'src/D.php'])), /src\/D\.php/)
  assert.throws(() => ledgerLoss(before, ledger(['src/B.php', 'src/A.php'])), /order/)
  assert.throws(() => ledgerLoss(before, ledger(['src/A.php'], 'reworded')), /_comment/)
  assert.throws(() => ledgerLoss(before, '{"files": "src/A.php"}'), /list/)
  assert.throws(() => ledgerLoss(before, 'not json'), /JSON/)
})

test('the verdict counts the files and names each problem', () => {
  const verdict = judge([
    {
      path: 'backend/src/A.php',
      status: 'M',
      before: '<?php\n$a = 1;\n',
      after: '<?php\n// one\n$a = 1;\n',
    },
    { path: BACKEND_LEDGER, status: 'M', before: ledger(['a', 'b']), after: ledger(['b']) },
    { path: FRONTEND_LEDGER, status: 'D', before: ledger(['a', 'b']), after: null },
  ])

  assert.deepEqual(verdict, { problems: [], files: 1, lost: 3 })

  const problems = (change) => judge([change]).problems
  assert.match(
    problems({
      path: 'backend/src/A.php',
      status: 'M',
      before: '<?php\n$a = 1;\n',
      after: '<?php\n$a = 2;\n',
    })[0],
    /^backend\/src\/A\.php:2: code changed/
  )
  assert.match(
    problems({ path: 'frontend/src/new.ts', status: 'A', before: null, after: '// x\n' })[0],
    /added/
  )
  assert.match(
    problems({ path: 'frontend/src/old.vue', status: 'D', before: '', after: null })[0],
    /deleted/
  )
  assert.match(
    problems({
      path: 'backend/src/A.php',
      status: 'M',
      modeChanged: true,
      before: 'a',
      after: 'a',
    })[0],
    /mode/
  )
  assert.match(
    problems({ path: BACKEND_LEDGER, status: 'A', before: null, after: ledger([]) })[0],
    /added/
  )
  assert.match(
    problems({
      path: BACKEND_LEDGER,
      status: 'M',
      before: ledger(['a']),
      after: ledger(['a', 'b']),
    })[0],
    /gained/
  )
  for (const path of [
    'README.md',
    'backend/config/services.yaml',
    'scripts/a.mjs',
    'frontend/src/a.tsx',
  ]) {
    assert.match(
      problems({ path, status: 'M', before: 'a', after: 'b' })[0],
      /cannot be read as notes/
    )
  }
})

/** A scratch repository with one commit on `main` and a work branch checked out. */
const repository = (files) => {
  const root = mkdtempSync(join(tmpdir(), 'notes-only-'))
  const git = (...args) => execFileSync('git', args, { cwd: root, stdio: 'ignore' })
  const write = (path, contents) => {
    mkdirSync(dirname(join(root, path)), { recursive: true })
    writeFileSync(join(root, path), contents)
  }
  const commit = (message) => {
    git('add', '.')
    git('-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', message)
  }
  const run = (...args) => {
    const result = spawnSync(process.execPath, [SCRIPT, ...args], { cwd: root, encoding: 'utf8' })
    return {
      status: result.status,
      lines: result.stdout.trimEnd().split('\n'),
      stderr: result.stderr,
    }
  }

  git('init', '-q', '-b', 'main')
  for (const [path, contents] of Object.entries(files)) {
    write(path, contents)
  }
  commit('base')
  git('switch', '-q', '-c', 'work')

  return { root, git, write, commit, run }
}

const BASE_FILES = {
  'backend/src/Service/Sum.php': '<?php\n\nfinal class Sum\n{\n    public int $total = 0;\n}\n',
  'frontend/src/sum.ts': 'export const sum = (a: number, b: number) => a + b\n',
  'frontend/src/Sum.vue': '<template>\n  <p>{{ total }}</p>\n</template>\n',
  [BACKEND_LEDGER]: ledger(['src/Service/Sum.php', 'src/Service/Other.php']),
  'README.md': '# Sum\n',
}

test('a checkout that added notes and shrank a ledger is notes only', (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  repo.write(
    'backend/src/Service/Sum.php',
    '<?php\n\n/**\n * Adds up.\n */\nfinal class Sum\n{\n    public int $total = 0;\n}\n'
  )
  repo.write(BACKEND_LEDGER, ledger(['src/Service/Other.php']))
  repo.commit('notes')
  repo.write(
    'frontend/src/sum.ts',
    '/** Adds two numbers. */\nexport const sum = (a: number, b: number) => a + b\n'
  )
  repo.write(
    'frontend/src/Sum.vue',
    '<template>\n  <!-- the total -->\n  <p>{{ total }}</p>\n</template>\n'
  )

  const result = repo.run('main')

  assert.equal(result.status, 0, result.stderr)
  assert.equal(result.lines.length, 1)
  assert.match(
    result.lines[0],
    /^notes only: 3 files differ from [0-9a-f]{12} in comments and blank lines, the ledgers lost 1 entry$/
  )
})

test('a checkout that matches its base is notes only, and commits on the base do not count', (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  repo.git('switch', '-q', 'main')
  repo.write('README.md', '# Sum, changed on main\n')
  repo.commit('main moves on')
  repo.git('switch', '-q', 'work')

  const result = repo.run('main')

  assert.equal(result.status, 0, result.stderr)
  assert.match(result.lines[0], /^notes only: nothing differs from [0-9a-f]{12}$/)
})

test('a changed code line fails with its file and line', (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  repo.write(
    'frontend/src/sum.ts',
    '// Adds.\nexport const sum = (a: number, b: number) => a - b\n'
  )

  const result = repo.run('main')

  assert.equal(result.status, 1)
  assert.match(result.lines[0], /^not notes only: 1 problem against [0-9a-f]{12}$/)
  assert.match(result.lines[1], /^frontend\/src\/sum\.ts:2: code changed/)
})

test('a new, a deleted, an untracked and an unreadable file each fail', (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  repo.write('backend/src/Service/Committed.php', '<?php\n// only a note\n')
  repo.git('rm', '-q', 'frontend/src/Sum.vue')
  repo.commit('add and delete')
  repo.write('frontend/src/untracked.ts', '// only a note\n')
  repo.write('README.md', '# Sum, reworded\n')
  repo.write(
    BACKEND_LEDGER,
    ledger(['src/Service/Sum.php', 'src/Service/Other.php', 'src/Service/New.php'])
  )

  const result = repo.run('main')
  const problems = result.lines.slice(1).join('\n')

  assert.equal(result.status, 1)
  assert.match(result.lines[0], /^not notes only: 5 problems against /)
  assert.match(problems, /^backend\/src\/Service\/Committed\.php: added$/m)
  assert.match(problems, /^frontend\/src\/Sum\.vue: deleted$/m)
  assert.match(problems, /^frontend\/src\/untracked\.ts: added$/m)
  assert.match(problems, /^README\.md: cannot be read as notes/m)
  assert.match(problems, /codeNotesBaseline\.json: gained src\/Service\/New\.php$/m)
})

test('a changed file mode fails', { skip: process.platform === 'win32' }, (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  chmodSync(join(repo.root, 'frontend/src/sum.ts'), 0o755)

  const result = repo.run('main')

  assert.equal(result.status, 1)
  assert.match(result.lines[1], /^frontend\/src\/sum\.ts: file mode changed$/)
})

test('no base, or a base git does not know, is an error and not an answer', (t) => {
  const repo = repository(BASE_FILES)
  t.after(() => rmSync(repo.root, { recursive: true, force: true }))

  const missing = repo.run()
  assert.equal(missing.status, 2)
  assert.match(missing.stderr, /usage: node scripts\/notes-only-diff\.mjs BASE/)

  const unknown = repo.run('no-such-branch')
  assert.equal(unknown.status, 2)
  assert.match(unknown.stderr, /no-such-branch/)
  assert.doesNotMatch(unknown.lines[0], /notes only/)
})
