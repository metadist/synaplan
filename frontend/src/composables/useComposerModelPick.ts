import { computed, watch, type Ref, type WritableComputedRef } from 'vue'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { useChatModelPickStore, type PickPlace } from '@/stores/chatModelPick'
import { useChatsStore } from '@/stores/chats'
import { useIncognitoStore } from '@/stores/incognito'
import { useIncomingStore } from '@/stores/incoming'
import { useProjectChatsStore } from '@/stores/projectChats'

/**
 * The model the person picked in the composer, for the chat on screen; null
 * is the default.
 *
 * Only a pick made here is remembered, never the model that answered: without
 * a pick the server decides, and that stays so. In a project chat and in an
 * incognito session a pick holds only until the person leaves it. A model the
 * person can no longer use is forgotten without a word; the default answers.
 *
 * @param held the app is replacing the chat on screen with an empty one: a
 *             pick made meanwhile is for the chat being opened
 */
export function useComposerModelPick(held: Ref<boolean>): WritableComputedRef<number | null> {
  const picks = useChatModelPickStore()
  const chats = useChatsStore()
  const auth = useAuthStore()
  const incognito = useIncognitoStore()
  const projectChats = useProjectChatsStore()
  const incoming = useIncomingStore()
  const aiConfig = useAiConfigStore()

  const place = computed<PickPlace>(() => {
    if (incognito.active) return 'incognito'
    return held.value ? 'new' : (chats.activeChatId ?? 'new')
  })
  const modelId = computed(() =>
    picks.current?.place === place.value ? picks.current.modelId : null
  )
  const usable = computed(() => new Set((aiConfig.models.CHAT ?? []).map((model) => model.id)))

  // A chat of somebody else that takes messages lies in a project of theirs.
  const isInProject = (chatId: number) =>
    projectChats.projectIdOfChat.has(chatId) || incoming.chatIds.has(chatId)

  function choose(picked: number | null): void {
    const at = place.value
    picks.current = { place: at, modelId: picked }
    if (typeof at === 'number' && !isInProject(at)) picks.remember(at, picked)
  }

  function isNew(chatId: number): boolean {
    const chat = chats.chats.find((entry) => entry.id === chatId)
    return chat ? !chat.messageCount : projectChats.isCreatedHere(chatId)
  }

  function enter(at: PickPlace): void {
    const before = picks.current
    if (before?.place === at) return
    if (at === 'incognito') {
      // Started over the chat on screen, the session goes on with what was just
      // picked there. What the browser remembers for that chat stays outside.
      const stays = before?.place === (chats.activeChatId ?? 'new') && !before.recalled
      picks.current = { place: at, modelId: stays ? before.modelId : null }
    } else if (at === 'new') {
      picks.current = null
    } else if (before?.place === 'new' && before.modelId !== null && isNew(at)) {
      choose(before.modelId)
    } else {
      const recalled = isInProject(at) ? null : picks.remembered(at)
      picks.current = { place: at, modelId: recalled, recalled: true }
    }
  }

  enter(place.value)
  watch([place, () => auth.user?.id], ([at, userId], [, userIdBefore]) => {
    if (userId !== userIdBefore) picks.current = null
    enter(at)
  })

  // The models load after the page. Until then the pick stands: the server
  // falls back by itself when the model is gone.
  watch(
    [usable, modelId],
    ([ids, picked]) => {
      if (picked !== null && ids.size > 0 && !ids.has(picked)) choose(null)
    },
    { immediate: true }
  )

  // The projects load after the page too, and an open chat can be moved into
  // one: the pick on screen stays, the chat no longer brings it back.
  watch(
    () => typeof place.value === 'number' && isInProject(place.value),
    (inProject) => {
      if (inProject && typeof place.value === 'number') picks.remember(place.value, null)
    },
    { immediate: true }
  )

  return computed({ get: () => modelId.value, set: choose })
}
