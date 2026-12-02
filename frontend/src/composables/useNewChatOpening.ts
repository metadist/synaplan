import { computed, ref } from 'vue'

const opening = ref(false)

/**
 * True while New Chat is replacing the chat on screen with an empty one. The
 * composer keeps what is typed meanwhile for that empty chat, and Send waits.
 */
export const newChatOpening = computed(() => opening.value)

/** Runs one New Chat at a time; a click while one is opening is ignored. */
export async function openNewChat(open: () => Promise<void>): Promise<void> {
  if (opening.value) return
  opening.value = true
  try {
    await open()
  } finally {
    opening.value = false
  }
}
