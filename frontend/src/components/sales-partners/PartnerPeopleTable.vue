<template>
  <div class="overflow-x-auto table-stack">
    <table class="w-full" data-testid="table-partner-people">
      <thead>
        <tr class="border-b border-light-border/30 dark:border-dark-border/20">
          <th :class="headClass">{{ $t('admin.users.email') }}</th>
          <th :class="headClass">{{ $t('salesPartners.people.name') }}</th>
          <th :class="headClass">{{ $t('admin.users.status') }}</th>
          <th :class="headClass">{{ $t('salesPartners.people.door') }}</th>
          <th :class="headClass">{{ $t('salesPartners.people.role') }}</th>
          <th :class="headClass">{{ $t('salesPartners.people.joined') }}</th>
          <th :class="headClass">{{ $t('admin.users.lastActive') }}</th>
          <th v-if="$slots.actions" class="text-right py-2 px-3 text-sm font-medium txt-secondary">
            {{ $t('common.actions') }}
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="(user, index) in users"
          :key="user.email"
          class="border-b border-light-border/30 dark:border-dark-border/20"
          :data-testid="`row-partner-person-${index}`"
        >
          <td class="py-3 px-3 txt-primary text-sm break-all">{{ user.email }}</td>
          <td class="py-3 px-3 txt-secondary text-sm" :data-label="$t('salesPartners.people.name')">
            {{ user.name || '—' }}
          </td>
          <td class="py-3 px-3 txt-secondary text-sm" :data-label="$t('admin.users.status')">
            {{ accountStatus(user.status) }}
          </td>
          <td class="py-3 px-3" :data-label="$t('salesPartners.people.door')">
            <span class="pill text-xs" :data-door="user.via">
              {{ $t(`salesPartners.door.${user.via}`) }}
            </span>
          </td>
          <td class="py-3 px-3" :data-label="$t('salesPartners.people.role')">
            <span class="inline-flex flex-col items-start gap-1">
              <span
                class="status-pill"
                :class="user.role === 'manager' ? 'status-pill--info' : 'status-pill--neutral'"
                :data-role="user.role"
              >
                {{ $t(`salesPartners.role.${user.role}`) }}
              </span>
              <span v-if="roleSource(user)" class="text-xs txt-secondary" data-testid="role-source">
                {{ $t(`salesPartners.roleVia.${roleSource(user)}`) }}
              </span>
            </span>
          </td>
          <td
            class="py-3 px-3 txt-secondary text-sm"
            :data-label="$t('salesPartners.people.joined')"
          >
            {{ formatDate(new Date(user.joined * 1000)) }}
          </td>
          <td class="py-3 px-3 text-sm" :data-label="$t('admin.users.lastActive')">
            <UserLastActive :at="user.lastActive" />
          </td>
          <td v-if="$slots.actions" class="py-3 px-3 text-right" :data-label="$t('common.actions')">
            <slot name="actions" :index="index" />
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import UserLastActive from '@/components/people/UserLastActive.vue'
import { useDateFormat } from '@/composables/useDateFormat'
import type { PartnerCustomer } from '@/services/api/salesPartnersApi'

/**
 * The people of one sales partner. Read only on its own: the manager's page
 * shows it as it is. The administrator's panel adds its buttons through the
 * `actions` slot, and without that slot the table has no actions column.
 *
 * A row is addressed by its position: a manager's list carries no account id.
 */
defineProps<{ users: PartnerCustomer[] }>()

defineSlots<{ actions?: (props: { index: number }) => unknown }>()

const ROLE_SOURCES = ['admin', 'environment', 'claim']

const { t, te } = useI18n()
const { formatDate } = useDateFormat()

const headClass = 'text-left py-2 px-3 text-sm font-medium txt-secondary'

function accountStatus(status: string): string {
  const key = `salesPartners.accountStatus.${status}`
  return te(key) ? t(key) : status
}

/** Who gave a manager the role. Only an administrator's list says so. */
function roleSource(user: PartnerCustomer): string | null {
  const source: unknown = user.roleVia
  return typeof source === 'string' && ROLE_SOURCES.includes(source) ? source : null
}
</script>
