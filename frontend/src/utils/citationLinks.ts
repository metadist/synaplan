// No class with a `[`: the markdown renderer breaks brackets in attribute values
// (placeholderGuard.ts), and the class would match no rule.
const SOURCE_REF_CLASSES =
  'source-ref inline-flex items-center justify-center w-5 h-5 rounded-full bg-(--brand-alpha-light) text-brand dark:text-brand-light text-xs font-bold hover:bg-brand hover:text-on-brand dark:hover:text-on-brand transition-all mx-0.5 no-underline'

/**
 * Replaces citation markers like [1], [1†source], [1↑source], [1‡source] in
 * AI-generated text with clickable badge anchors pointing to a source by index.
 *
 * OpenAI and other providers sometimes append a suffix such as `†source`,
 * `↑source`, or `‡source` inside the brackets. The suffix is stripped from the
 * visible badge; only the numeric index is displayed.
 *
 * @param content       Raw text content from the AI response.
 * @param sourceCount   Number of available search result sources.
 * @returns             Content with citation markers replaced by anchor markup.
 */
export function replaceCitationMarkers(content: string, sourceCount: number): string {
  return content.replace(/\[(\d+)(?:[†↑‡][^\]]*)?\]/g, (match, num: string) => {
    const index = parseInt(num) - 1
    if (index >= 0 && index < sourceCount) {
      return `<a href="#" class="${SOURCE_REF_CLASSES}" data-source-index="${index}">${num}</a>`
    }
    return match
  })
}

const BRACKETS = /\[([^[\]\n]{1,80})\](?!\()/g
const CITED_ITEM = String.raw`(?:sources?\s*)?\d+(?:\s*[-–]\s*\d+)?(?:[†↑‡][^,;]*)?`
const CITED_LIST = new RegExp(String.raw`^\s*${CITED_ITEM}(?:\s*[,;]\s*${CITED_ITEM})*\s*$`, 'i')
const CODE = /```[\s\S]*?```|`[^`\n]*`/g

/**
 * The source numbers an answer cites, from 1 to `highest`. Reads [3], [3][18],
 * [3, 18], [3-5], [Source 3] and [3†source]. Code and Markdown links are
 * skipped, so `rows[1]` and `[1](https://…)` cite nothing.
 *
 * @param answer   Raw answer text.
 * @param highest  Highest source number the answer was given.
 */
export function citedSourceNumbers(answer: string, highest: number): Set<number> {
  const cited = new Set<number>()
  for (const [, inside] of answer.replace(CODE, ' ').matchAll(BRACKETS)) {
    if (!CITED_LIST.test(inside)) continue
    for (const item of inside.split(/[,;]/)) {
      const numbers = item.match(/(\d+)(?:\s*[-–]\s*(\d+))?/)
      if (!numbers) continue
      const first = Number(numbers[1])
      const last = Math.min(Number(numbers[2] ?? numbers[1]), highest)
      for (let n = Math.max(first, 1); n <= last; n++) {
        cited.add(n)
      }
    }
  }
  return cited
}
