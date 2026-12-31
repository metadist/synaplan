<template>
  <Teleport to="#app">
    <Transition name="modal">
      <div
        v-if="isOpen"
        class="modal-overlay fixed inset-0 z-[110] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
        data-testid="modal-iam-share"
        @click.self="close"
      >
        <div
          ref="panel"
          class="modal-panel surface-elevated w-full max-w-lg p-6 overflow-y-auto scroll-thin"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
        >
          <div class="flex items-start justify-between gap-3 mb-1">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-semibold txt-primary">
                {{ $t('iam.dialog.title', { name: resourceName }) }}
              </h2>
              <p class="text-sm txt-secondary mt-0.5" data-testid="iam-share-owner">
                {{
                  ownerName.trim()
                    ? $t('iam.dialog.ownerLine', { name: ownerName.trim() })
                    : $t('iam.owner')
                }}
              </p>
            </div>
            <button
              ref="closeButton"
              type="button"
              class="icon-ghost shrink-0"
              data-testid="btn-iam-share-close"
              :aria-label="$t('common.close')"
              @click="close"
            >
              ×
            </button>
          </div>

          <ContentBlockedNotice v-if="blocked" kind="chat" class="mt-4" />
          <div class="mt-4 flex flex-col sm:flex-row gap-2" data-testid="iam-share-add-row">
            <SubjectPicker
              ref="picker"
              v-model="subject"
              class="sm:flex-1"
              :active="isOpen"
              :everyone="sharesWithEveryone(kind)"
              @open="suggestionsOpen = $event"
            />
            <PermissionSelect
              v-if="hasLevels"
              v-model="permission"
              class="sm:w-44 shrink-0"
              :allowed="allowedFor(subject?.type)"
              :kind="kind"
            />
            <button
              type="button"
              class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium w-full sm:w-auto shrink-0"
              :disabled="!subject || saving || blocked"
              data-testid="btn-iam-share-confirm"
              @click="grant"
            >
              {{ $t('iam.share') }}
            </button>
          </div>

          <!--
            The suggestion list is only as wide as the search field and paints
            over these lines. Hide them while it is open so no half-sentence
            stays visible beside the list.
          -->
          <p
            v-show="!suggestionsOpen"
            class="mt-3 text-sm txt-primary"
            data-testid="iam-share-consequence"
          >
            {{ $t(shareConsequenceKey(kind, permission)) }}
          </p>
          <p
            v-if="permission === 'edit' && writing?.hasMessages"
            v-show="!suggestionsOpen"
            class="mt-1 text-sm txt-primary"
            data-testid="iam-share-sees-all"
          >
            {{ $t('iam.dialog.writerSeesAll') }}
          </p>
          <p v-show="!suggestionsOpen" class="text-sm txt-secondary" data-testid="iam-share-find">
            {{ $t(shareFindKey(kind)) }}
          </p>
          <ProjectInviteChats
            v-if="kind === 'project'"
            v-show="!suggestionsOpen"
            ref="inviteChats"
            :project-id="resourceId"
            :first="offersChats && loaded && shares.length === 0"
            @retried="emit('changed')"
          />

          <div class="mt-6 pt-4 border-t border-light-border/20 dark:border-dark-border/8">
            <h3 class="text-sm font-medium txt-primary mb-2">{{ $t('iam.dialog.sharedWith') }}</h3>
            <div v-if="loadError" class="text-sm txt-secondary" data-testid="iam-share-load-error">
              <p>{{ $t('iam.dialog.loadFailed') }}</p>
              <button
                type="button"
                class="btn-secondary mt-2 px-4 py-2.5 rounded-xl text-sm font-medium"
                data-testid="btn-iam-share-retry"
                @click="load"
              >
                {{ $t('iam.dialog.tryAgain') }}
              </button>
            </div>
            <p
              v-else-if="loaded && shares.length === 0"
              class="text-sm txt-secondary"
              data-testid="iam-share-empty"
            >
              {{ $t('iam.dialog.empty') }}
            </p>
            <ul v-else class="space-y-2">
              <li
                v-for="row in shares"
                :key="row.id"
                class="flex flex-col sm:flex-row sm:items-center gap-2 text-sm rounded-lg px-2 py-2 -mx-2"
                :class="
                  shareKey(row) === highlightedShareKey ? 'bg-[var(--brand-alpha-light)]' : ''
                "
                :data-testid="`iam-share-row-${row.id}`"
              >
                <div class="min-w-0 flex-1">
                  <p class="txt-primary truncate font-medium">{{ rowLabel(row) }}</p>
                  <p
                    v-if="row.subjectType === 'everyone' && row.effective === false"
                    class="text-xs txt-secondary"
                  >
                    {{ $t('iam.dialog.everyoneInactive') }}
                  </p>
                  <p v-else-if="row.subjectType !== 'everyone'" class="text-xs txt-secondary">
                    {{ $t(`iam.dialog.subjectType.${row.subjectType}`) }}
                  </p>
                </div>
                <!--
                  An everyone share that grants nothing right now cannot be
                  re-granted (the backend refuses while the audience is off),
                  so the only offered action is Remove.
                -->
                <PermissionSelect
                  v-if="hasLevels"
                  class="sm:w-40 shrink-0"
                  :model-value="row.permission"
                  :allowed="allowedFor(row.subjectType)"
                  :kind="kind"
                  :disabled="row.effective === false"
                  @update:model-value="changePermission(row, $event)"
                />
                <button
                  type="button"
                  class="icon-ghost icon-ghost--danger text-sm shrink-0"
                  :data-testid="`btn-iam-share-remove-${row.id}`"
                  @click="remove(row)"
                >
                  {{ $t('iam.dialog.remove') }}
                </button>
              </li>
            </ul>
          </div>

          <div
            v-if="kind === 'conversation'"
            class="mt-6 pt-4 border-t border-light-border/20 dark:border-dark-border/8"
          >
            <h3 class="text-sm font-medium txt-primary mb-1">{{ $t('iam.dialog.publicLink') }}</h3>
            <p class="text-sm txt-secondary mb-3">{{ $t('iam.dialog.publicLinkHint') }}</p>
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
              data-testid="btn-iam-public-link"
              @click="emit('publicLink')"
            >
              {{ $t('iam.dialog.managePublicLink') }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, toRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useModalFocus } from '@/composables/useModalFocus'
import { useNotification } from '@/composables/useNotification'
import { iamApi, type IamShare, type IamSubject } from '@/services/api/iamApi'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { ApiError } from '@/services/api/httpClient'
import { CONTENT_BLOCKED } from '@/services/api/moderationApi'
import {
  defaultSharePermission,
  shareConsequenceKey,
  shareFindKey,
  sharePermissions,
  SHARE_PERMISSIONS,
  sharesWithEveryone,
  shareRemoveConfirmKey,
  type ShareKind,
  type WritingOffer,
} from '@/utils/shareCopy'
import ContentBlockedNotice from '@/components/feedback/ContentBlockedNotice.vue'
import ProjectInviteChats from '@/components/projects/ProjectInviteChats.vue'
import PermissionSelect from './PermissionSelect.vue'
import SubjectPicker from './SubjectPicker.vue'

const props = withDefaults(
  defineProps<{
    isOpen: boolean
    kind: ShareKind
    resourceId: string
    resourceName: string
    ownerName?: string
    /** For a project: the owner has chats in it that the first invitation can bring along. */
    offersChats?: boolean
  }>(),
  { ownerName: '', offersChats: false }
)

const emit = defineEmits<{
  close: []
  publicLink: []
  /** Somebody was added or removed. */
  changed: []
}>()

const { t } = useI18n()
const { confirm } = useDialog()
const { error: showError, success: showSuccess } = useNotification()
const subject = ref<IamSubject | null>(null)
const suggestionsOpen = ref(false)
const permission = ref(defaultSharePermission(props.kind))
const shares = ref<IamShare[]>([])
const saving = ref(false)
const loadError = ref(false)
/** Who it is shared with was read. */
const loaded = ref(false)
const hasLevels = computed(() => SHARE_PERMISSIONS[props.kind].length > 1)
const inviteChats = ref<InstanceType<typeof ProjectInviteChats> | null>(null)
const blocked = ref(false)
const highlightedShareKey = ref('')
const picker = ref<{ resetQuery: () => void } | null>(null)
const panel = ref<HTMLElement | null>(null)
const closeButton = ref<HTMLButtonElement | null>(null)
const confirmingRemove = ref(false)
const titleId = useId()
let highlightTimer: ReturnType<typeof setTimeout> | null = null

const writing = ref<WritingOffer>(null)
const allowedFor = (subjectType?: string) =>
  sharePermissions(props.kind, writing.value, subjectType)

// Everyone at once can not write in a chat: the level picked before goes back.
watch(
  () => allowedFor(subject.value?.type),
  (allowed) => {
    if (!allowed.includes(permission.value)) permission.value = defaultSharePermission(props.kind)
  }
)

const shareKey = (row: Pick<IamShare, 'subjectType' | 'subjectId'>) =>
  `${row.subjectType}:${row.subjectId}`

const markHighlighted = (key: string) => {
  highlightedShareKey.value = key
  if (highlightTimer) clearTimeout(highlightTimer)
  highlightTimer = setTimeout(() => {
    highlightedShareKey.value = ''
    highlightTimer = null
  }, 4000)
}

const load = async () => {
  if (!props.isOpen || !props.resourceId) return
  try {
    const result = await iamApi.listShares(props.kind, props.resourceId)
    shares.value = result.shares
    blocked.value = result.shareBlocked
    writing.value = result.writing
    loadError.value = false
    loaded.value = true
  } catch {
    shares.value = []
    writing.value = null
    loadError.value = true
    showError(t('iam.dialog.loadFailed'))
  }
}

watch(
  () => [props.isOpen, props.kind, props.resourceId],
  () => {
    // The picker unmounts with the dialog and cannot emit open:false.
    // Clear the flag here so a later open does not keep the explanations hidden.
    suggestionsOpen.value = false
    if (!props.isOpen) return
    loaded.value = false
    subject.value = null
    permission.value = defaultSharePermission(props.kind)
    picker.value?.resetQuery()
    void load()
  },
  { immediate: true }
)

const close = () => emit('close')

// The remove confirmation opens on top and owns the keyboard while it is open.
useModalFocus(panel, toRef(props, 'isOpen'), close, { paused: () => confirmingRemove.value })

watch(
  () => props.isOpen,
  async (isOpen) => {
    if (!isOpen) return
    await nextTick()
    // The close button, not the search field: focusing the field opens the
    // suggestion list over the explanation lines.
    closeButton.value?.focus()
  }
)

const subjectLabel = (item: IamSubject) => {
  if (item.type === 'everyone') return t('iam.everyone')
  return item.name || item.email || String(item.id)
}

const rowLabel = (row: IamShare) => {
  if (row.subjectType === 'everyone') return t('iam.everyone')
  return row.name || row.email || String(row.subjectId)
}

/** The server refuses "Can write" for a chat outside a project; a plain sentence says so. */
const refusalKey = (err: unknown, otherwise: string) =>
  props.kind === 'conversation' && err instanceof ApiError && err.status === 422
    ? 'iam.dialog.writeNotPossible'
    : otherwise

/** The open chat becomes one several people write in, or stops being one, without a reload. */
const noteChatShared = () => {
  if (props.kind !== 'conversation') return
  const id = Number(props.resourceId)
  if (useChatsStore().activeChatId !== id) return
  void useHistoryStore().loadMessages(id, 0, 50, true)
  void useSharedChatStore().loadMembers()
}

const grant = async () => {
  if (!subject.value) return
  const who = subjectLabel(subject.value)
  const key = `${subject.value.type}:${subject.value.id}`
  // Held now: the dialog may be closed before the server answers, and the tick still counts.
  const bringing = inviteChats.value
  saving.value = true
  try {
    await iamApi.grantShare({
      kind: props.kind,
      resource: props.resourceId,
      subjectType: subject.value.type,
      subjectId: subject.value.id,
      permission: permission.value,
    })
    subject.value = null
    picker.value?.resetQuery()
    await load()
    noteChatShared()
    markHighlighted(key)
    showSuccess(t('iam.dialog.sharedFind', { name: who, find: t(shareFindKey(props.kind)) }))
    emit('changed')
    if (await bringing?.invited()) emit('changed')
  } catch (err) {
    if (err instanceof ApiError && err.code === CONTENT_BLOCKED) {
      blocked.value = true
    } else {
      showError(t(refusalKey(err, 'iam.dialog.saveFailed')))
    }
  } finally {
    saving.value = false
  }
}

const changePermission = async (row: IamShare, next: string) => {
  if (next === row.permission) return
  const previous = row.permission
  row.permission = next as IamShare['permission']
  try {
    await iamApi.grantShare({
      kind: props.kind,
      resource: props.resourceId,
      subjectType: row.subjectType,
      subjectId: row.subjectId,
      permission: next,
    })
    noteChatShared()
  } catch (err) {
    row.permission = previous
    showError(t(refusalKey(err, 'iam.dialog.permissionFailed')))
    // The chat may have left its project meanwhile.
    if (next === 'edit') void load()
  }
}

const remove = async (row: IamShare) => {
  confirmingRemove.value = true
  const ok = await confirm({
    title: t('iam.dialog.removeTitle'),
    message: t(shareRemoveConfirmKey(props.kind, row.permission), { name: rowLabel(row) }),
    danger: true,
  }).finally(() => {
    confirmingRemove.value = false
  })
  if (!ok) return
  try {
    await iamApi.revokeShare(props.kind, props.resourceId, row.subjectType, row.subjectId)
    await load()
    noteChatShared()
    emit('changed')
    showSuccess(t('iam.dialog.removed', { name: rowLabel(row) }))
  } catch {
    showError(t('iam.dialog.removeFailed'))
  }
}

onUnmounted(() => {
  if (highlightTimer) clearTimeout(highlightTimer)
})
</script>
