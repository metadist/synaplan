> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide**
> **See also:** [Backend PHP Conventions](PHP_CONVENTIONS.md) · [Frontend Vue & TypeScript Conventions](FRONTEND_CONVENTIONS.md) · [Backend Architecture](ARCHITECTURE.md#size-limits)

# Code Notes

> **In this guide:** The comments this code base asks for, so that a person and a model can read it: an intro on each class, module, and component, a note on each method that is not obvious, a line above each loop or block. What a note says, what it must not say, the two ledgers that keep the rule, and the script that proves a notes-only change touched no code.

A note is a short comment for the next reader. That reader has to learn what a piece of code is for and what else depends on it, without reading every caller first. Notes are English and plain sentences.

## The three kinds

| Kind | Where it stands | What it says | Form |
| --- | --- | --- | --- |
| **Intro** | Above a class, interface, trait, or enum. At the top of a `.ts` module. First thing inside `<script setup>` of a component. | What this is for. Who calls it. What it relies on: a table, a config key, another class. Two to five lines. | Doc comment, `/** … */` |
| **Method note** | Above a method or a function. | What comes back, or what changes. The unit when the type does not say it (euros, cents, seconds). The order of a list. A side effect. One or two lines. | Doc comment, `/** … */` |
| **Block note** | On a line of its own above a loop, a branch that decides about money or access, a query, or a calculation of several steps. | What the block produces. Not how it does it. | A `//` line |

## How many

1. Every class, interface, trait, and enum under `backend/src` has an intro. So has every `.vue` and `.ts` file under `frontend/src`, except `generated/`, `*.spec.ts`, and `*.d.ts`.
2. Every public method with a body of more than 5 lines has a method note. Every method or function of 30 lines or more has one, whatever its visibility.
3. Every method or function of 30 lines or more has at least one block note inside.
4. Review expects more than a machine can count: a block note on each loop, on each `match` or `if` that decides about a level, a payer, or a payment state, and on each SQL statement.

Rules 1 to 3 are checked ([The ledgers](#the-ledgers)). Lines are lines of code there: a line that holds only a comment does not count.

## Say what depends on what

A note names the other side of a contract: who writes the value this code reads, which config key switches it, which test pins it. This is what lets a reader sort the code without opening every file.

- In PHP, point with `{@see \App\Service\Other::method()}`. An editor can follow it.
- In TypeScript and Vue, name the file: `invoiceApi.ts`, `InvoiceList.vue`.

## What a note is not

- **A repeat of the line below it.** `// add one to the counter` tells nobody anything.
- **History.** Nothing about deleted code, an earlier version, a pull request, a ticket, or a date. A note says why the code is this way today.
- **A signature.** No name of a tool, a model, or a vendor that wrote the code (`AGENTS.md`, "No AI attribution").
- **A secret.** No key, no real price id, no customer's name.
- **On the same line as code.** A note has a line of its own. Only then can a change that adds notes be proven to change no code.
- **A guess.** If it is not clear what a block is for, read its callers and its tests until it is. A wrong note is worse than no note.
- **Left behind.** When the code under a note changes, the note changes in the same commit.

## Examples

The names in the examples are made up.

```php
/**
 * Hands out the next invoice number of a year, without gaps.
 *
 * Called once per invoice by {@see \App\Service\Billing\InvoiceWriter::write()},
 * inside its transaction. Relies on the unique index on (year, number) in
 * BINVOICENUMBERS: a second writer fails there and never gets the same number.
 */
final readonly class InvoiceNumberAllocator
{
    /**
     * The next free number of $year, counted from 1. The number is taken:
     * a second call returns the one after it.
     */
    public function next(int $year): int
    {
        // The highest number of the year so far, locked until the
        // transaction ends, so two writers cannot read the same one.
        $last = $this->numbers->lastOfYearForUpdate($year);
        …
    }
}
```

```ts
/**
 * Turns an amount in cents into the text an invoice row shows: "12,50 €".
 *
 * Used by `InvoiceRow.vue` and by the CSV export in `invoiceExport.ts`.
 * The currency is always euro; the locale comes from `useLocale.ts`.
 */
import { useLocale } from '@/composables/useLocale'

/** The amount with two decimals and the euro sign, in the reader's locale. */
export function formatCents(cents: number): string {
  …
}
```

```vue
<script setup lang="ts">
/**
 * One row of the invoice list: number, date, amount, and the download button.
 *
 * Gets its invoice from `InvoiceList.vue`. Downloads through `invoiceApi.ts`.
 * Not shown for an invoice that is still a draft: the list filters those out.
 */
import { computed } from 'vue'
…
</script>
```

Bad, and why:

```php
// loop over the invoices                      repeats the code
// was 14 days until the summer                history
$total = $net + $tax; // sum                   shares its line with code
```

## The ledgers

Two tests keep rules 1 to 3. Each has a ledger of the files that did not meet the rules when the rule came in.

| Test | Files | Ledger |
| --- | --- | --- |
| `backend/tests/Architecture/CodeNotesTest.php` | Every PHP file under `backend/src` | `backend/tests/Architecture/codeNotesBaseline.json` |
| `frontend/tests/unit/architecture/codeNotes.spec.ts` | Every `.ts` and `.vue` file under `frontend/src`, except `generated/`, `*.spec.ts`, and `*.d.ts` | `frontend/tests/unit/architecture/codeNotesBaseline.json` |

- **A file on a ledger is exempt** as a whole, until it leaves the ledger.
- **A file that is not on a ledger must meet the rules.** So a new file always does. So does a file that was moved or renamed: its old path leaves the ledger, and its new path was never on it.
- **A listed file that meets the rules fails the test**, which prints the line to delete.
- **A ledger only shrinks.** Do not add a line to get a file through.

To drop an entry, write the notes the test asks for, then run the test with the update switch and commit the ledger. The diff shows removed entries and nothing else. The switch never adds an entry.

```bash
docker compose exec -T -e UPDATE_CODE_NOTES=1 backend php vendor/bin/phpunit --filter '^App\\Tests\\Architecture\\CodeNotesTest'
docker compose exec -T -e UPDATE_CODE_NOTES=1 frontend npx vitest run tests/unit/architecture/codeNotes.spec.ts
```

To see what a listed file still misses, take its line out of the ledger and run the test: it names each missing note with its line. A missing ledger file is an empty ledger. When both are empty they are deleted, and the tests keep the rule for good.

What the tests take for a note:

- **An intro or a method note** is a doc comment (`/** … */`) with at least one sentence. A comment that holds only tags (`@param`, `@return`, `@template`) is not one. In PHP it stands above the declaration, with attributes and modifiers in between. In a `.ts` module it stands before the first line of code. In a component it stands before the first line of code inside `<script setup>`.
- **A note above a frontend function** is the comment directly above the statement or the property that holds the function: a doc comment, or `//` lines above a callback. `const total = computed(() => …)` is noted above `const`, a callback passed to `watch(…)` above the call. In a module without imports, one doc comment above the first function is the intro and the note of that function.
- **A block note** is a `//` comment on a line of its own inside the method or function.
- **A tool instruction or a reminder is not a note**: `@phpstan-ignore`, `eslint-disable`, `@ts-expect-error`, `TODO`.

A test can tell that a note is there. It cannot tell that the note is true. Review does that.

## Notes and the size limits

The size limits count lines of code: 800 a file, 100 a method or function, 50 a controller method, 300 a component. A line that holds only a comment is left out of every one of them, so a note never pushes code over a limit. A blank line counts. A line with code and a comment counts. The size ratchets measure it this way; see [Size limits](ARCHITECTURE.md#size-limits) and the [frontend size ratchet](FRONTEND_CONVENTIONS.md#size-ratchet).

## A notes-only change

A pull request that only adds notes changes no code, and a script proves it:

```bash
node scripts/notes-only-diff.mjs origin/main
```

It compares the working tree with the merge base of the given branch. It prints `notes only: …` and exits 0 when:

- every `.php`, `.ts`, and `.vue` file that differs does so in blank lines and comment lines only
- the two ledgers lost entries and changed in no other way
- no other file differs

Otherwise it prints `not notes only: …` with one line per problem, and exits 1. Paste its first line into the pull request body. The pull request still runs the full CI.

A comment line is decided strictly, so code cannot pass as one:

- A line whose first characters are `//`. In a `.php` file not when it holds `?>`: that ends the comment and starts output.
- A line inside a block that was opened by a line **starting** with `/*` or `<!--`. An opener in the middle of a line opens nothing: `glob($dir.'/*.php')`.
- A line that starts with `*` only inside such a block. Outside it may be a multiplication that continues on the next line.
- Text after the closing `*/` or `-->` on the same line makes that line code.
- In a `.vue` file `<!--` counts in the markup, `//` and `/*` in the script, `/*` in the style. In a `.php` and a `.ts` file `<!--` opens nothing. A `</script>` or `</style>` ends its part wherever it stands, in a comment too.
- A line inside a string of several lines is code, a blank one too: every line of a PHP heredoc or of a quoted PHP string, and every line of a template literal or of a quoted string continued with `\` in TypeScript. A string can open on the line of `<?php` or of a component's opening `<script>` tag.
- In a `.php` file every line before the opening tag `<?php` or `<?=` is code, a blank one too: PHP prints it.

The script reads lines and follows the strings; it does not parse the code. Where it cannot tell what it read (a quote or a regular expression left open at the end of a line, a PHP `?>` outside a string), every later line of that script counts as code, so the answer is `not notes only`. It reads a regular expression after `if (…)`, or at the start of a line after `return`, as a division, and a `<!--` line inside a quoted attribute value of several lines in a component's markup as a comment.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide**
