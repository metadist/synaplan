/** Fields whose text is no text the person wrote for the page: a search, a tick, a number. */
const WRITTEN = 'textarea, input[type="text"], [contenteditable="true"]'

/**
 * What stands typed in the fields of a part of the page and was not sent,
 * in the order of the page. A field that cannot be changed is not counted. One
 * opened to change what is stored is: whether its text was changed only the
 * component around it knows, and a text too many is better than one lost.
 */
export function unsentTextIn(root: HTMLElement | null): string[] {
  if (!root) return []
  const found: string[] = []
  for (const field of root.querySelectorAll<HTMLElement>(WRITTEN)) {
    let text = field.textContent ?? ''
    if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) {
      if (field.readOnly || field.disabled) continue
      text = field.value
    }
    const written = text.trim()
    if (written !== '' && !found.includes(written)) found.push(written)
  }
  return found
}
