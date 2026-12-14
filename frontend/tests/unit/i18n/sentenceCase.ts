/**
 * English sentence case (D14, UX polish UP5).
 *
 * A label is short copy with no sentence inside it: two to eight words (a
 * number or a placeholder counts as one), no quotes, no markup. It is Title
 * Case when every word that is not a small word (a, of, the, ...) starts
 * with a capital, or when every word does ("Sign In", "7 Days").
 * `toSentenceCase` returns what that label reads in sentence case: the first
 * word keeps its capital, every later capitalised word is lowercased unless
 * it is a proper name, a key name, or part of a product phrase. A word after
 * `→`, `·`, `|` or a full stop starts again, so "Settings → AI models" keeps
 * both crumbs. "Open Users" names a page and keeps the page's first capital.
 *
 * Plural branches (`a | b`) are checked one by one. Running text is not a
 * label and is never changed: "Turn it on in Features" names a section.
 */
export interface ProperNames {
  words: string[]
  phrases: string[]
}

const SMALL = new Set(
  'a an the and or nor but of in on at to for with by from as per via vs vs. into onto over up out off e.g. e.g., i.e. etc.'.split(
    ' '
  )
)
const KEYS = new Set(
  'Enter Tab Esc Escape Shift Ctrl Alt Cmd Option Space Backspace Return Home End'.split(' ')
)
const START = /[.!?:…]["'”’)]?$|^[→←·|•]$/
const PAGE_REF = /^(Open in |Open |Go to |Back to )/
const CAPITALISED = /^[A-Z][a-z]+(['’]s)?$/

const withoutPlaceholders = (value: string): string => value.replace(/\{[^}]*\}/g, ' ')
const core = (token: string): string => token.replace(/^[("'„“‘«]+|[)"'.,!?:;…“”’»]+$/g, '')

export function isTitleCaseLabel(branch: string): boolean {
  // Copy with markup in it is running text ("before the closing </body> tag").
  if (/[<>]/.test(branch)) return false
  // A number or a placeholder counts as a word: "7 Days", "{count} Chats".
  const words = branch
    .trim()
    .split(/\s+/)
    .filter((word) => /[A-Za-z0-9]|\{[^}]*\}/.test(word))
  if (words.length < 2 || words.length > 8) return false
  const prose = withoutPlaceholders(branch)
  if (/[.!?:;]\s+\S/.test(prose) || /["“„‘]/.test(prose)) return false
  const capitalised = (word: string): boolean => /^[A-Z]/.test(word)
  const letters = words.map(core).filter((word) => /^[A-Za-z]/.test(word))
  if (letters.length === 0) return false
  const significant = letters.filter((word) => !SMALL.has(word.toLowerCase()))
  return letters.every(capitalised) || (significant.length > 0 && significant.every(capitalised))
}

export function createSentenceCase(names: ProperNames): (value: string) => string {
  const words = new Set(names.words)
  const phrases = new Set(names.phrases)

  const lowerWords = (text: string): string => {
    const parts = text.split(/(\s+)/)
    const cores = parts.map((part) => (part.trim() === '' ? null : core(part)))
    const nextCore = (index: number): string =>
      cores.slice(index + 1).find((value): value is string => value !== null) ?? ''
    let atStart = true
    let previous = ''
    parts.forEach((part, index) => {
      const word = cores[index]
      if (word === null) return
      const kept =
        atStart ||
        /^\{/.test(part) ||
        !CAPITALISED.test(word) ||
        words.has(word) ||
        KEYS.has(word) ||
        phrases.has(`${previous} ${word}`) ||
        phrases.has(`${word} ${nextCore(index)}`)
      if (!kept) {
        const at = part.indexOf(word)
        parts[index] =
          part.slice(0, at) + word[0].toLowerCase() + word.slice(1) + part.slice(at + word.length)
      }
      previous = word
      if (/[A-Za-z0-9{]/.test(part)) atStart = START.test(part)
      else if (START.test(part)) atStart = true
    })
    return parts.join('')
  }

  const branch = (text: string): string => {
    if (!isTitleCaseLabel(text)) return text
    const page = text.match(PAGE_REF)
    return page ? page[0] + lowerWords(text.slice(page[0].length)) : lowerWords(text)
  }

  return (value: string): string => value.split(' | ').map(branch).join(' | ')
}
