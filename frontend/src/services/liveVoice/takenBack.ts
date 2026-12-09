/**
 * An empty transcript means the sidecar took back what the assistant had
 * started to say: it was only a sentence to bridge a wait, not the answer.
 * Removes the open bubble of that speaker. Returns true for an empty text,
 * so the caller shows nothing for it.
 */
export function dropTakenBackTurn(
  open: { user?: string; assistant?: string },
  role: 'user' | 'assistant',
  text: string,
  remove: (id: string) => void
): boolean {
  if (text.trim() !== '') return false
  const id = open[role]
  if (id) {
    remove(id)
    delete open[role]
  }
  return true
}
