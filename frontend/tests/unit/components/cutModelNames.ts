/** Classes that end a text with an ellipsis or keep it on one line. */
const CUTTING_CLASS = /\b(truncate|line-clamp-\d+|whitespace-nowrap|text-ellipsis)\b/

/**
 * The model names a menu does not show whole: missing, or inside an element
 * that cuts its text. Models of one family differ only at the end of their
 * names, so a cut name reads the same for all of them. jsdom has no layout,
 * so this reads the classes.
 */
export function cutModelNames(root: Element, names: readonly string[]): string[] {
  const leaves = [...root.querySelectorAll('*')].filter((element) => element.children.length === 0)
  return names.filter((name) => {
    const shown = leaves.filter((leaf) => leaf.textContent?.trim() === name)
    return shown.length === 0 || shown.some((leaf) => isCut(leaf, root))
  })
}

function isCut(leaf: Element, root: Element): boolean {
  for (let node: Element | null = leaf; node && node !== root; node = node.parentElement) {
    if (CUTTING_CLASS.test(node.getAttribute('class') ?? '')) return true
  }
  return false
}
