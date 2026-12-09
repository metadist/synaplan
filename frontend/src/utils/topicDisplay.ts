/**
 * Map a topic slug to a heroicon. Falls back to a generic chat icon.
 * Topics get distinct visuals so the list scans well at a glance.
 */
export function topicIcon(topic: string): string {
  const t = topic.toLowerCase()
  if (t.includes('image')) return 'heroicons:photo'
  if (t.includes('video')) return 'heroicons:film'
  if (t.includes('audio') || t.includes('sound') || t.includes('voice')) {
    return 'heroicons:musical-note'
  }
  if (t.includes('code') || t.includes('coding') || t.includes('dev')) {
    return 'heroicons:code-bracket-square'
  }
  if (t.includes('office') || t.includes('excel') || t.includes('word') || t.includes('ppt')) {
    return 'heroicons:table-cells'
  }
  if (t.includes('summary') || t.includes('docsummary') || t.includes('summarize')) {
    return 'heroicons:document-arrow-down'
  }
  if (t.includes('search') || t.includes('rag') || t.includes('knowledge')) {
    return 'heroicons:magnifying-glass-circle'
  }
  if (t.includes('mail') || t.includes('email')) return 'heroicons:envelope'
  if (t.includes('translate') || t.includes('language')) return 'heroicons:language'
  if (t.startsWith('w_')) return 'heroicons:rectangle-group'
  if (t.includes('chat') || t === 'general') {
    return 'heroicons:chat-bubble-left-right'
  }
  return 'heroicons:sparkles'
}

/**
 * What a topic is called on screen: its short description. The key is a slug a
 * person never reads, and the System / Custom badge already says where it came from.
 */
export function topicTitle(prompt: { topic: string; shortDescription?: string | null }): string {
  return prompt.shortDescription?.trim() || prompt.topic
}
