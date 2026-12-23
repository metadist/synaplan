<template>
  <div data-testid="section-audit">
    <div class="surface-card rounded-lg p-4 mb-6">
      <div class="flex flex-wrap gap-2" data-testid="audit-filters">
        <button
          v-for="chip in filterChips"
          :key="chip.action ?? 'all'"
          type="button"
          class="pill text-xs"
          :class="selectedAction === chip.action ? 'pill--active' : ''"
          :data-testid="`audit-filter-${chip.action ?? 'all'}`"
          @click="selectedAction = chip.action"
        >
          {{ chip.label }}
        </button>
      </div>
    </div>

    <div class="surface-card rounded-lg p-6 overflow-x-auto">
      <div v-if="loading && entries.length === 0" class="text-center py-12">
        <Icon icon="mdi:loading" class="w-8 h-8 animate-spin mx-auto txt-secondary" />
      </div>
      <EmptyState
        v-else-if="entries.length === 0 && selectedAction === 'tool.executed'"
        bare
        :title="t('people.audit.tool.empty')"
        :action-label="approvalsOn ? t('people.audit.tool.emptyAction') : undefined"
        :to="approvalsOn ? { name: 'approvals' } : undefined"
        test-id="audit-empty"
        action-test-id="audit-empty-approvals"
      />
      <div
        v-else-if="entries.length === 0"
        class="text-center py-12 txt-secondary"
        data-testid="audit-empty"
      >
        <p>{{ $t('people.audit.empty') }}</p>
        <p class="mt-2">{{ $t('people.audit.emptyNote') }}</p>
      </div>
      <table v-else class="w-full" data-testid="table-audit">
        <thead>
          <tr class="border-b border-light-border/30 dark:border-dark-border/20">
            <th class="text-left py-2 px-3 text-sm font-medium txt-secondary">
              {{ $t('people.audit.when') }}
            </th>
            <th class="text-left py-2 px-3 text-sm font-medium txt-secondary">
              {{ $t('people.audit.what') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="entry in entries"
            :key="entry.id"
            class="border-b border-light-border/30 dark:border-dark-border/20"
          >
            <td class="py-3 px-3 txt-secondary text-sm whitespace-nowrap align-top">
              {{ formatWhen(entry.created) }}
            </td>
            <td class="py-3 px-3 txt-primary text-sm" data-testid="audit-row-what">
              <template v-if="toolRow(entry)">
                {{ toolRow(entry)!.sentence }}
                <router-link
                  v-if="approvalsOn && toolRow(entry)!.approvalId !== null"
                  :to="{
                    name: 'approvals',
                    query: { approval: String(toolRow(entry)!.approvalId) },
                  }"
                  class="ml-1 underline txt-brand"
                  :data-testid="`audit-approval-${entry.id}`"
                >
                  {{
                    t('people.audit.tool.approvalLink', { id: toolRow(entry)!.approvalId ?? '' })
                  }}
                </router-link>
              </template>
              <template v-else>{{ rowSentence(entry) }}</template>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="nextCursor !== null" class="mt-4 text-center">
        <button
          type="button"
          class="btn-secondary px-4 py-2 rounded-xl"
          :disabled="loading"
          data-testid="btn-audit-more"
          @click="loadMore"
        >
          {{ $t('people.audit.more') }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import { useI18n } from 'vue-i18n'
import EmptyState from '@/components/common/EmptyState.vue'
import { iamApi, type IamAuditEntry } from '@/services/api/iamApi'
import { gatewayAuditDetail } from '@/utils/auditGatewayChanges'
import { managedAccountAuditSentence } from '@/utils/auditManagedAccount'
import { toolCallSentence, type ToolCallSentence } from '@/utils/auditToolCall'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import { useNotification } from '@/composables/useNotification'
import { useDateFormat } from '@/composables/useDateFormat'

const { t } = useI18n()
const { error: showError } = useNotification()
const { formatDateTime } = useDateFormat()

const ACTION_KEYS: Record<string, string> = {
  'share.grant': 'people.audit.action.share_grant',
  'share.revoke': 'people.audit.action.share_revoke',
  'group.create': 'people.audit.action.group_create',
  'group.update': 'people.audit.action.group_update',
  'group.rename': 'people.audit.action.group_rename',
  'group.delete': 'people.audit.action.group_delete',
  'group.member_set': 'people.audit.action.group_member_set',
  'group.member_remove': 'people.audit.action.group_member_remove',
  'group.member_leave': 'people.audit.action.group_member_leave',
  'directory.sync': 'people.audit.action.directory_sync',
  'impersonation.start': 'people.audit.action.impersonation_start',
  'impersonation.stop': 'people.audit.action.impersonation_stop',
  'admin.metadata_view': 'people.audit.action.admin_metadata_view',
  'policy.set': 'people.audit.action.policy_set',
  'policy.lock': 'people.audit.action.policy_lock',
  'platform_link.linked': 'people.audit.action.platform_link_linked',
  'platform_link.disconnected': 'people.audit.action.platform_link_disconnected',
  'platform_link.reassigned': 'people.audit.action.platform_link_reassigned',
  'platform_link.exchange_failed': 'people.audit.action.platform_link_exchange_failed',
  'platform_link.redirect_rejected': 'people.audit.action.platform_link_redirect_rejected',
  'platform_instance.registered': 'people.audit.action.platform_instance_registered',
  'platform_instance.approved': 'people.audit.action.platform_instance_approved',
  'platform_instance.revoked': 'people.audit.action.platform_instance_revoked',
  'admin.user_level_change': 'people.audit.action.admin_user_level_change',
  'admin.level_grant_removed': 'people.audit.action.admin_level_grant_removed',
  'admin.managed_account_change': 'people.audit.action.admin_managed_account_change',
  'messages_gateway.flags': 'people.audit.action.messages_gateway_flags',
  'messages_gateway.upstream': 'people.audit.action.messages_gateway_upstream',
  'messages_gateway.aliases': 'people.audit.action.messages_gateway_aliases',
  'egress.allow_added': 'people.audit.action.egress_allow_added',
  'egress.allow_removed': 'people.audit.action.egress_allow_removed',
  'tool.executed': 'people.audit.action.tool_executed',
  'hub.tool_called': 'people.audit.action.hub_tool_called',
  'partner.create': 'people.audit.action.partner_create',
  'partner.update': 'people.audit.action.partner_update',
  'partner.delete': 'people.audit.action.partner_delete',
  'partner.link': 'people.audit.action.partner_link',
  'partner.move': 'people.audit.action.partner_move',
  'partner.unlink': 'people.audit.action.partner_unlink',
}

const selectedAction = ref<string | undefined>(undefined)
const entries = ref<IamAuditEntry[]>([])
const nextCursor = ref<number | null>(null)
const loading = ref(false)
const approvalsOn = computed(() => isApprovalsEnabled())

const filterChips = computed(() => {
  const chips = Object.entries(ACTION_KEYS).map(([action, key]) => ({ action, label: t(key) }))
  const toolCalls = chips.filter((chip) => chip.action === 'tool.executed')
  const rest = chips.filter((chip) => chip.action !== 'tool.executed')
  return [{ action: undefined, label: t('people.audit.filterAll') }, ...toolCalls, ...rest]
})

function toolRow(entry: IamAuditEntry): ToolCallSentence | null {
  return toolCallSentence(entry, (key, values) => (values ? t(key, values) : t(key)))
}

function actionLabel(action: string): string {
  const key = ACTION_KEYS[action]
  return key ? t(key) : action
}

function formatWhen(created: number): string {
  return formatDateTime(new Date(created * 1000))
}

function rowSentence(entry: IamAuditEntry): string {
  const who = entry.actorName?.trim() || t('people.audit.someone')
  const managed = managedAccountAuditSentence(entry.action, entry.subject, who, translate)
  if (managed) return managed
  const resource = entry.resourceName?.trim() || t('people.audit.anItem')
  const subject = subjectLabel(entry)
  let sentence: string
  if (entry.action === 'share.grant' || entry.action === 'share.revoke') {
    const key =
      entry.action === 'share.grant'
        ? 'people.audit.sentence.shareGrant'
        : 'people.audit.sentence.shareRevoke'
    const permission = permissionLabel(entry)
    const shared = t(key, { who, resource, subject: subject || t('people.audit.someone') })
    sentence = permission ? `${shared} (${permission})` : shared
  } else if (subject) {
    sentence = t('people.audit.sentence.withSubject', {
      who,
      action: actionLabel(entry.action),
      resource,
      subject,
    })
  } else {
    sentence = t('people.audit.sentence.generic', {
      who,
      action: actionLabel(entry.action),
      resource,
    })
  }
  const detail = gatewayAuditDetail(entry.action, entry.subject, translate)
  return detail ? `${sentence} ${detail}` : sentence
}

function translate(key: string, values?: Record<string, string>): string {
  return values ? t(key, values) : t(key)
}

function subjectLabel(entry: IamAuditEntry): string {
  const named = entry.subjectName?.trim()
  if (named) return named
  const subject = entry.subject
  if (subject && typeof subject === 'object' && 'subjectType' in subject) {
    const type = String((subject as { subjectType?: unknown }).subjectType ?? '')
    if (type === 'everyone') return t('iam.everyone')
  }
  return ''
}

function permissionLabel(entry: IamAuditEntry): string {
  const subject = entry.subject
  if (!subject || typeof subject !== 'object' || !('permission' in subject)) return ''
  const permission = String((subject as { permission?: unknown }).permission ?? '')
  if (!permission) return ''
  const key = `iam.permission.${permission}`
  const label = t(key)
  return label === key ? permission : label
}

async function load(reset: boolean): Promise<void> {
  loading.value = true
  try {
    const page = await iamApi.listAudit({
      action: selectedAction.value,
      cursor: reset ? undefined : (nextCursor.value ?? undefined),
    })
    entries.value = reset ? page.entries : [...entries.value, ...page.entries]
    nextCursor.value = page.nextCursor
  } catch (error) {
    showError(error instanceof Error ? error.message : t('people.audit.loadError'))
  } finally {
    loading.value = false
  }
}

async function loadMore() {
  await load(false)
}

watch(selectedAction, () => {
  void load(true)
})

onMounted(() => {
  void load(true)
})
</script>
