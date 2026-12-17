import { computed, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useIncognitoStore } from '@/stores/incognito'
import { pickEmptyGreetingKey } from '@/utils/emptyGreeting'

/**
 * Heading and hint of the empty chat. The greeting is chosen once per call
 * (once per visit of the chat view): a refresh picks again, but later store
 * updates must not swap the heading while the person is looking at it.
 */
export function useEmptyLanding(
  pinnedAgentId: Ref<number | null>,
  pinnedAssistantName: Ref<string | null | undefined>
) {
  const { t } = useI18n()
  const incognitoStore = useIncognitoStore()
  const greetingKey = pickEmptyGreetingKey(Math.random())

  const pinnedName = computed(() =>
    pinnedAgentId.value && pinnedAssistantName.value ? pinnedAssistantName.value : null
  )

  const title = computed(() => {
    if (incognitoStore.active) {
      return t('incognito.emptyTitle')
    }
    if (pinnedName.value) {
      return pinnedName.value
    }
    return t(`companionLinks.greetings.${greetingKey}`)
  })

  const hint = computed(() => {
    if (incognitoStore.active) {
      return t('incognito.emptyHint')
    }
    if (pinnedName.value) {
      return t('assistants.emptyHint', { name: pinnedName.value })
    }
    return t('chatInput.placeholder')
  })

  return { title, hint }
}
