<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { EyeIcon } from '@heroicons/vue/24/outline'
import MessageText from '@/components/MessageText.vue'
import { httpClient } from '@/services/api/httpClient'
import {
  GetApiRagChunkResponseSchema,
  GetChatRagChunkResponseSchema,
} from '@/generated/api-schemas'
import { useChatsStore } from '@/stores/chats'
import type { RagSourceRef } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useSharedChatStore } from '@/stores/sharedChat'
import { citedSourceNumbers } from '@/utils/citationLinks'

const props = withDefaults(
  defineProps<{
    sources: RagSourceRef[]
    showLibraryLink?: boolean
    loadPassage?: (chunkId: string) => Promise<string>
    answer?: string
  }>(),
  { showLibraryLink: true, loadPassage: undefined, answer: '' }
)

// A chat shared with me, or one several people write in: its passages come through the chat, not my library.
// An incognito session on top of it shows my own answers, from my knowledge.
const chats = useChatsStore()
const incognito = useIncognitoStore()
const shared = useSharedChatStore()
const sharedChatId = computed(() => {
  const foreign = chats.conversationAccess !== null && chats.conversationAccess !== 'owner'
  return !incognito.active && (foreign || shared.active) ? chats.activeChatId : null
})

const { t } = useI18n()
const openId = ref<string | null>(null)
const passage = ref('')
const loading = ref(false)
const failed = ref(false)
const showAll = ref(false)

const citedNumbers = computed(() =>
  citedSourceNumbers(props.answer, Math.max(0, ...props.sources.map((source) => source.n)))
)

// An answer that cites none of its sources keeps the whole list in view.
const cited = computed(() => props.sources.filter((source) => citedNumbers.value.has(source.n)))
const others = computed(() =>
  cited.value.length > 0 ? props.sources.filter((source) => !citedNumbers.value.has(source.n)) : []
)
const visible = computed(() => {
  if (cited.value.length === 0) return props.sources
  return showAll.value ? [...cited.value, ...others.value] : cited.value
})

// Folding the list away closes a passage that is open in the folded part.
const toggleOthers = () => {
  showAll.value = !showAll.value
  if (!showAll.value && others.value.some((source) => source.chunkId === openId.value)) {
    openId.value = null
    passage.value = ''
    failed.value = false
  }
}

const load = async (chunkId: string): Promise<string> => {
  if (props.loadPassage) {
    return props.loadPassage(chunkId)
  }
  const chunk = encodeURIComponent(chunkId)
  if (sharedChatId.value) {
    const data = await httpClient(`/api/v1/chats/${sharedChatId.value}/rag/chunks/${chunk}`, {
      schema: GetChatRagChunkResponseSchema,
    })
    return data.text
  }
  try {
    const data = await httpClient(`/api/v1/rag/chunks/${chunk}`, {
      schema: GetApiRagChunkResponseSchema,
    })
    return data.text
  } catch (error) {
    // My copy of a shared chat cites the original owner's files: the chat reads them for me.
    if (incognito.active || !chats.activeChatId) throw error
    const data = await httpClient(`/api/v1/chats/${chats.activeChatId}/rag/chunks/${chunk}`, {
      schema: GetChatRagChunkResponseSchema,
    })
    return data.text
  }
}

// A slow answer for a source that is no longer the open one is dropped.
const toggle = async (source: RagSourceRef) => {
  if (openId.value === source.chunkId) {
    openId.value = null
    passage.value = ''
    failed.value = false
    return
  }
  openId.value = source.chunkId
  passage.value = ''
  failed.value = false
  loading.value = true
  try {
    const text = await load(source.chunkId)
    if (openId.value !== source.chunkId) return
    passage.value = text
  } catch {
    if (openId.value !== source.chunkId) return
    failed.value = true
  }
  loading.value = false
}
</script>

<template>
  <div
    v-if="sources.length > 0"
    class="mt-4 pt-3 border-t border-light-border/20 dark:border-dark-border/20 space-y-2"
    data-testid="knowledge-sources"
  >
    <p class="text-sm font-medium txt-secondary">{{ t('knowledgeSources.title') }}</p>
    <ul class="space-y-2">
      <li v-for="source in visible" :key="source.chunkId" class="space-y-2">
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-xs txt-secondary">[{{ source.n }}]</span>
          <span class="text-sm txt-primary">{{ source.fileName || source.groupKey }}</span>
          <span v-if="source.startLine > 0" class="text-xs txt-secondary">
            {{ t('knowledgeSources.lines', { start: source.startLine, end: source.endLine }) }}
          </span>
          <button
            type="button"
            class="btn-secondary inline-flex items-center gap-1 px-3 py-2 rounded-xl text-xs font-medium"
            data-testid="knowledge-source-open"
            @click="toggle(source)"
          >
            <EyeIcon class="w-4 h-4" />
            {{
              openId === source.chunkId
                ? t('knowledgeSources.hidePassage')
                : t('knowledgeSources.showPassage')
            }}
          </button>
          <RouterLink
            v-if="showLibraryLink && !sharedChatId && source.fileId > 0"
            :to="{ path: '/files', query: { file: String(source.fileId) } }"
            class="btn-secondary inline-flex items-center px-3 py-2 rounded-xl text-xs font-medium"
          >
            {{ t('knowledgeSources.openInLibrary') }}
          </RouterLink>
        </div>
        <div
          v-if="openId === source.chunkId"
          class="surface-card p-3 rounded-xl"
          data-testid="knowledge-source-passage"
        >
          <p v-if="loading" class="text-sm txt-secondary">…</p>
          <p v-else-if="failed" class="text-sm text-red-600 dark:text-red-400">
            {{ t('knowledgeSources.unavailable') }}
          </p>
          <MessageText v-else-if="passage" :content="passage" readonly />
        </div>
      </li>
    </ul>
    <button
      v-if="others.length > 0"
      type="button"
      class="btn-secondary inline-flex items-center px-3 py-2 rounded-xl text-xs font-medium"
      :aria-expanded="showAll"
      data-testid="knowledge-sources-more"
      @click="toggleOthers"
    >
      {{
        showAll
          ? t('knowledgeSources.hideOthers')
          : t('knowledgeSources.showOthers', { count: others.length }, others.length)
      }}
    </button>
  </div>
</template>
