<template>
  <ChatGateModals :gates="gates" />

  <MemoryToast
    :memories="memories.suggestions"
    @dismiss="memories.dismiss"
    @discard="memories.discard"
    @edit="memories.edit"
  />

  <FalsePositiveModal
    :is-open="feedback.open"
    :segments="feedback.segments"
    :full-text="feedback.fullText"
    :user-message="feedback.userMessage"
    :is-submitting="feedback.submitting"
    :is-preview-loading="feedback.previewLoading"
    :step="feedback.step"
    :classification="feedback.classification"
    :summary-options="feedback.summaryOptions"
    :correction-options="feedback.correctionOptions"
    @close="feedback.close"
    @preview="feedback.preview"
    @save="feedback.save"
    @back="feedback.back"
    @regenerate="feedback.regenerate"
  />

  <ReportContentModal
    :is-open="report.open"
    :is-submitting="report.submitting"
    :kind="reportKind"
    @close="report.close"
    @submit="report.submit"
  />

  <ContradictionModal
    :is-open="feedback.contradictionOpen"
    :contradictions="feedback.contradictions"
    :new-statement-summary="feedback.pending?.summary ?? ''"
    :new-statement-correction="feedback.pending?.correction ?? ''"
    :classification="feedback.pending?.classification ?? 'feedback'"
    :is-submitting="feedback.submitting"
    @close="feedback.closeContradiction"
    @resolve="feedback.resolveContradiction"
  />

  <!-- Memory Edit Dialog (opens in-place, stays in chat) -->
  <MemoryFormDialog
    :is-open="memories.editDialogOpen"
    :memory="memories.editingMemory"
    :available-categories="memories.categories"
    @close="memories.closeEdit"
    @save="memories.saveEdit"
    @save-multiple="memories.saveEasy"
  />

  <MemoryDeleteDialog
    :is-open="memories.deleteDialogOpen"
    :memory="memories.deleting"
    @close="memories.keep"
    @confirm="memories.remove"
  />
</template>

<script setup lang="ts">
import type { UnwrapNestedRefs } from 'vue'
import ChatGateModals from '@/components/chat/ChatGateModals.vue'
import MemoryToast from '@/components/MemoryToast.vue'
import FalsePositiveModal from '@/components/feedback/FalsePositiveModal.vue'
import ReportContentModal from '@/components/feedback/ReportContentModal.vue'
import ContradictionModal from '@/components/feedback/ContradictionModal.vue'
import MemoryFormDialog from '@/components/MemoryFormDialog.vue'
import MemoryDeleteDialog from '@/components/memories/MemoryDeleteDialog.vue'
import type { ChatGates } from '@/composables/useChatGates'
import type { useChatMemories } from '@/composables/useChatMemories'
import type { useAnswerFeedback } from '@/composables/useAnswerFeedback'
import type { useMessageReport } from '@/composables/useMessageReport'
import type { ReportKind } from '@/services/api/moderationApi'

/**
 * The dialogs a chat opens over itself: limits and sign-up, memory
 * suggestions and edits, answer feedback and reports. Each state object is
 * created once by the chat and read here; the dialogs act through its methods.
 */
defineProps<{
  gates: ChatGates
  memories: UnwrapNestedRefs<ReturnType<typeof useChatMemories>>
  feedback: UnwrapNestedRefs<ReturnType<typeof useAnswerFeedback>>
  report: UnwrapNestedRefs<ReturnType<typeof useMessageReport>>
  reportKind: ReportKind
}>()
</script>
