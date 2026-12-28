<template>
  <Teleport :to="teleportTarget">
    <div
      v-if="store.choosing"
      class="modal-overlay fixed inset-0 bg-black/50 z-[10000] flex items-center justify-center p-2 sm:p-4"
      data-testid="modal-project-export"
      @click.self="close"
    >
      <div
        ref="panel"
        class="modal-panel surface-card rounded-2xl shadow-2xl max-w-md w-full p-4 sm:p-6 space-y-4 focus:outline-none"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
      >
        <h3 :id="titleId" class="text-base sm:text-lg font-semibold txt-primary break-words">
          {{ $t('projects.export.title', { name: store.choosing.project.name }) }}
        </h3>
        <p class="text-sm txt-secondary">{{ $t('projects.export.tooLarge') }}</p>
        <ul class="space-y-1 max-h-72 overflow-y-auto scroll-thin">
          <li
            v-for="group in store.choosing.groups"
            :key="group.group"
            class="flex items-center gap-3 py-1.5"
            data-testid="row-project-export-group"
          >
            <div class="min-w-0 flex-1">
              <span class="block truncate text-sm font-medium txt-primary">
                {{ group.group || $t('projects.files.other') }}
              </span>
              <span class="block text-xs txt-secondary">
                {{ formatFileSize(group.bytes) }}
                <template v-if="group.tooLarge">
                  · {{ $t('projects.export.groupTooLarge') }}
                </template>
              </span>
            </div>
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
              :disabled="group.tooLarge"
              :aria-label="
                $t('projects.export.groupOf', { group: group.group || $t('projects.files.other') })
              "
              data-testid="btn-project-export-group"
              @click="exportGroup(group.group)"
            >
              {{ $t('projects.export.action') }}
            </button>
          </li>
        </ul>
        <div class="flex justify-end pt-2">
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-project-export-close"
            @click="close"
          >
            {{ $t('common.close') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { useModalFocus } from '@/composables/useModalFocus'
import { useProjectExport } from '@/composables/useProjectExport'
import { useProjectExportStore } from '@/stores/projectExport'
import { formatFileSize } from '@/utils/messageFileDisplay'

/** A project over the operator's limit leaves one group at a time. */
const { teleportTarget } = useFullscreenTeleportTarget()
const { exportProject } = useProjectExport()
const store = useProjectExportStore()

const titleId = `project-export-${useId()}`
const panel = ref<HTMLElement | null>(null)
const open = computed(() => store.choosing !== null)

// Tab stays in the panel, Escape closes it, and the focus goes back to where it was.
useModalFocus(panel, open, close)

watch(open, async (isOpen) => {
  if (!isOpen) return
  await nextTick()
  panel.value?.focus()
})

/** Not switched off while one starts: a button that goes off under the keyboard loses the focus. */
function exportGroup(group: string): void {
  if (store.busy || !store.choosing) return
  void exportProject(store.choosing.project, group)
}

function close(): void {
  store.choosing = null
}
</script>
