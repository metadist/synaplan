/** Keys Synaplan writes for a topic, an agent or a widget; nobody typed them. */
const MACHINE_KEY = /^(?:TASKPROMPT|WIDGET):/

/**
 * What a knowledge folder is called. The server's label wins. Without one, a
 * folder a person named is its own name, and a machine key falls back to the
 * generic word, so the key itself never reaches the screen.
 */
export function folderLabel(
  name: string,
  label: string | null | undefined,
  fallback: string
): string {
  if (label) return label
  return MACHINE_KEY.test(name) ? fallback : name
}
