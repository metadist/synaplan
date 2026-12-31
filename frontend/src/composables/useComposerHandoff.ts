import { watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useNotification } from '@/composables/useNotification'
import { useSmartSearchStore } from '@/stores/smartSearch'
import { sanitizePastedBody, withoutSearchCommand } from '@/utils/pastedContent'

/** The part of the composer other pages hand text or a tool to. */
export interface HandoffComposer {
  armSummarize: () => void
  setInputText: (text: string) => void
  submitText: (text: string) => Promise<boolean>
}

const isSummarizeToolQuery = (tool: unknown): boolean =>
  tool === 'summarize' || (Array.isArray(tool) && tool.includes('summarize'))

/**
 * `?tool=summarize` arms the summary tool and `?prefill=` puts a draft into
 * the composer; both parameters leave the URL once used. A URL can only ever
 * produce a draft, never a sent message, and its words never ask for the web.
 * It brings no pasted block either: one could stand in front of a command.
 */
export function useComposerQueryHandoff(composer: Ref<HandoffComposer | null>) {
  const route = useRoute()
  const router = useRouter()
  let deliveringPrefill = false

  watch(
    [composer, () => route.query.tool],
    ([input, tool]) => {
      if (!input || !isSummarizeToolQuery(tool)) {
        return
      }
      input.armSummarize()
      const nextQuery = { ...route.query }
      delete nextQuery.tool
      void router.replace({ path: route.path, query: nextQuery })
    },
    { flush: 'post' }
  )

  // Smart Search fills the composer via `?prefill=` (slash commands).
  watch(
    [composer, () => route.query.prefill],
    async ([input, prefill]) => {
      if (deliveringPrefill || !input || typeof prefill !== 'string' || prefill === '') {
        return
      }
      deliveringPrefill = true
      try {
        const nextQuery = { ...route.query }
        delete nextQuery.prefill
        delete nextQuery.send
        await router.replace({ path: route.path, query: nextQuery })
        composer.value?.setInputText(withoutSearchCommand(sanitizePastedBody(prefill)))
      } finally {
        deliveringPrefill = false
      }
    },
    { flush: 'post' }
  )
}

/**
 * "Ask in chat" from Smart Search sends the question. That intent lives only
 * in the in-memory store, so a crafted link cannot send on someone's behalf.
 * `openThread` opens the chat the question goes to and returns false when
 * there is none; the text then stays as a draft.
 */
export function useSearchAskHandoff(
  composer: Ref<HandoffComposer | null>,
  openThread: () => Promise<boolean>
) {
  const { t } = useI18n()
  const { warning: notifyWarning } = useNotification()
  const smartSearchStore = useSmartSearchStore()
  let delivering = false

  async function deliver(text: string): Promise<void> {
    if (text.startsWith('/')) {
      composer.value?.setInputText(text)
      notifyWarning(t('search.palette.ask.commandDraft'))
      return
    }
    if (!(await openThread())) {
      composer.value?.setInputText(text)
      notifyWarning(t('search.palette.ask.notSent'))
      return
    }
    const sent = (await composer.value?.submitText(text)) ?? false
    if (!sent) {
      notifyWarning(t('search.palette.ask.notSent'))
    }
  }

  // A question that arrives while the previous one is still being delivered
  // stays in the store; the loop picks it up instead of dropping it, as long
  // as there is still a composer to hand it to.
  watch(
    [composer, () => smartSearchStore.pendingAsk],
    async ([input, pending]) => {
      if (delivering || !input || !pending) {
        return
      }
      delivering = true
      try {
        while (composer.value && smartSearchStore.pendingAsk) {
          const text = smartSearchStore.takePendingAsk()
          if (!text) {
            break
          }
          await deliver(text)
        }
      } finally {
        delivering = false
      }
    },
    { flush: 'post' }
  )
}
