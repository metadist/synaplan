<template>
  <div data-testid="section-users" data-tour="admin-users">
    <div class="surface-card rounded-lg p-4 mb-6">
      <div class="flex gap-4 flex-wrap">
        <div class="flex-1 min-w-full sm:min-w-[300px]">
          <input
            v-model="userSearch"
            type="text"
            :placeholder="$t('admin.users.searchPlaceholder')"
            class="w-full px-4 py-2.5 rounded-xl bg-chat border border-light-border/30 dark:border-dark-border/20 txt-primary focus:ring-2 focus:ring-[var(--brand)] focus:outline-none"
            data-testid="input-user-search"
            @input="debouncedSearchUsers"
          />
        </div>
        <select
          v-model="userSort"
          :aria-label="$t('admin.users.sortLabel')"
          class="min-w-full sm:min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="select-user-sort"
          @change="sortUsers"
        >
          <option v-for="sort in ADMIN_USER_SORTS" :key="sort" :value="sort">
            {{ $t(`admin.users.sort.${sort}`) }}
          </option>
        </select>
        <UserOriginFilter v-model="userOrigin" @update:model-value="sortUsers" />
        <button
          type="button"
          class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
          data-testid="btn-add-user"
          data-tour="admin-users-add"
          @click="showAddUser = !showAddUser"
        >
          {{ $t('admin.users.addUser') }}
        </button>
        <button
          class="btn-secondary px-6 py-2.5 rounded-xl font-medium"
          data-testid="btn-refresh-users"
          @click="loadUsers()"
        >
          <Icon icon="mdi:refresh" class="w-5 h-5" />
        </button>
      </div>
      <form
        v-if="showAddUser"
        class="mt-4 grid gap-3 sm:grid-cols-2"
        data-testid="form-add-user"
        @submit.prevent="submitAddUser"
      >
        <label class="block text-sm txt-secondary">
          {{ $t('admin.users.email') }}
          <input
            v-model="newUser.email"
            type="email"
            required
            autocomplete="off"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="input-add-user-email"
          />
        </label>
        <label class="block text-sm txt-secondary">
          {{ $t('admin.users.displayName') }}
          <input
            v-model="newUser.displayName"
            type="text"
            autocomplete="off"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="input-add-user-name"
          />
        </label>
        <label class="block text-sm txt-secondary">
          {{ $t('admin.users.password') }}
          <input
            v-model="newUser.password"
            type="password"
            required
            minlength="8"
            maxlength="64"
            autocomplete="new-password"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="input-add-user-password"
          />
        </label>
        <label class="block text-sm txt-secondary">
          {{ $t('admin.users.level') }}
          <select
            v-model="newUser.level"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="select-add-user-level"
          >
            <option v-for="level in ASSIGNABLE_LEVELS" :key="level" :value="level">
              {{ levelName(level) }}
            </option>
          </select>
        </label>
        <button
          type="submit"
          class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium sm:col-span-2"
          :disabled="addingUser"
          data-testid="btn-submit-add-user"
        >
          {{ $t('admin.users.createUser') }}
        </button>
      </form>
    </div>

    <PeopleLiteracyBar :user-ids="users.map((user) => user.id)" @loaded="onLiteracy" />

    <div class="surface-card rounded-lg p-6">
      <div v-if="usersLoading" class="text-center py-12">
        <Icon icon="mdi:loading" class="w-8 h-8 animate-spin mx-auto txt-secondary" />
      </div>
      <div
        v-else-if="users.length === 0"
        class="text-center py-12 txt-secondary"
        data-testid="admin-users-empty"
      >
        {{ $t('admin.users.noUsers') }}
      </div>
      <div v-else>
        <div class="overflow-x-auto table-stack">
          <table class="w-full">
            <thead>
              <tr class="border-b border-light-border/30 dark:border-dark-border/20">
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">ID</th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.email') }}
                </th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.level') }}
                </th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.type') }}
                </th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.origin.column') }}
                </th>
                <th
                  v-if="showIamColumns"
                  class="text-left py-2 px-4 text-sm font-medium txt-secondary"
                >
                  {{ $t('people.users.groups') }}
                </th>
                <th
                  v-if="showIamColumns"
                  class="text-left py-2 px-4 text-sm font-medium txt-secondary"
                >
                  {{ $t('people.users.identities') }}
                </th>
                <th
                  v-if="literacyRequired"
                  class="text-left py-2 px-4 text-sm font-medium txt-secondary"
                >
                  {{ $t('people.literacy.column') }}
                </th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.created') }}
                </th>
                <th class="text-left py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.lastActive') }}
                </th>
                <th class="text-right py-2 px-4 text-sm font-medium txt-secondary">
                  {{ $t('admin.users.actions') }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="user in users"
                :key="user.id"
                class="border-b border-light-border/30 dark:border-dark-border/20 hover:bg-black/5 dark:hover:bg-white/5"
              >
                <td class="py-3 px-4 txt-secondary text-sm" data-label="ID">#{{ user.id }}</td>
                <td class="py-3 px-4">
                  <div class="flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0">
                    <span class="txt-primary break-words min-w-0">{{ user.email || 'N/A' }}</span>
                    <Icon
                      v-if="user.emailVerified"
                      icon="mdi:check-decagram"
                      class="w-4 h-4 text-success"
                      :title="$t('admin.users.verified')"
                    />
                    <span
                      v-else
                      class="text-xs txt-secondary"
                      :title="$t('admin.users.notVerifiedHint')"
                    >
                      {{ $t('admin.users.notVerified') }}
                    </span>
                  </div>
                </td>
                <td class="py-3 px-4" :data-label="$t('admin.users.level')">
                  <UserLevelGrants
                    :user="user"
                    :current-user-id="currentUserId"
                    @changed="applyLevelChange(user.id, $event)"
                  />
                </td>
                <td class="py-3 px-4 txt-secondary text-sm" :data-label="$t('admin.users.type')">
                  {{ user.type }}
                </td>
                <td class="py-3 px-4" :data-label="$t('admin.users.origin.column')">
                  <UserOriginPill
                    :origin="user.origin"
                    :origin-ref="user.originRef"
                    :provider-id="user.providerId"
                  />
                </td>
                <td v-if="showIamColumns" class="py-3 px-4" :data-label="$t('people.users.groups')">
                  <div class="flex flex-wrap gap-1">
                    <span v-for="group in user.groups ?? []" :key="group.id" class="pill text-xs">
                      {{ group.name }}
                    </span>
                    <span v-if="!(user.groups && user.groups.length)" class="txt-secondary text-sm"
                      >—</span
                    >
                  </div>
                </td>
                <td
                  v-if="showIamColumns"
                  class="py-3 px-4"
                  :data-label="$t('people.users.identities')"
                >
                  <div class="flex flex-wrap gap-1">
                    <span v-for="badge in user.identities ?? []" :key="badge" class="pill text-xs">
                      {{ badge }}
                    </span>
                    <span
                      v-if="!(user.identities && user.identities.length)"
                      class="txt-secondary text-sm"
                      >—</span
                    >
                  </div>
                </td>
                <td
                  v-if="literacyRequired"
                  class="py-3 px-4 text-sm txt-secondary"
                  :data-label="$t('people.literacy.column')"
                >
                  {{
                    literacyUsers[String(user.id)]
                      ? $t('people.literacy.confirmed')
                      : $t('people.literacy.notYet')
                  }}
                </td>
                <td class="py-3 px-4 txt-secondary text-sm" :data-label="$t('admin.users.created')">
                  {{ formatDate(user.created) }}
                </td>
                <td class="py-3 px-4 text-sm" :data-label="$t('admin.users.lastActive')">
                  <UserLastActive :at="user.lastActive" :via="user.lastActiveVia" />
                </td>
                <td class="py-3 px-4 text-right" :data-label="$t('admin.users.actions')">
                  <div
                    v-if="user.id !== currentUserId"
                    class="flex flex-wrap items-center justify-end gap-1"
                  >
                    <button
                      class="icon-ghost p-2 rounded-xl text-warning disabled:opacity-50"
                      :title="
                        impersonationDisabled
                          ? $t('admin.impersonate.disabledTitle')
                          : $t('admin.impersonate.buttonTitle')
                      "
                      :disabled="impersonationDisabled"
                      :data-testid="`btn-impersonate-user-${user.id}`"
                      @click="confirmImpersonate(user)"
                    >
                      <Icon icon="mdi:incognito" class="w-5 h-5" />
                    </button>
                    <button
                      v-if="!user.emailVerified"
                      type="button"
                      class="btn-secondary px-3 py-2 rounded-xl text-xs font-medium"
                      :data-testid="`btn-verify-user-${user.id}`"
                      @click="confirmVerify(user)"
                    >
                      {{ $t('admin.users.markVerified') }}
                    </button>
                    <button
                      v-if="!user.emailVerified && mailerConfigured"
                      type="button"
                      class="btn-secondary px-3 py-2 rounded-xl text-xs font-medium"
                      :data-testid="`btn-resend-verification-${user.id}`"
                      @click="resendVerification(user)"
                    >
                      {{ $t('admin.users.resendVerification') }}
                    </button>
                    <button
                      class="icon-ghost icon-ghost--danger p-2 rounded-xl"
                      :title="$t('admin.users.delete')"
                      :data-testid="`btn-delete-user-${user.id}`"
                      @click="confirmDeleteUser(user)"
                    >
                      <Icon icon="mdi:delete" class="w-5 h-5" />
                    </button>
                  </div>
                  <span v-else class="text-sm txt-secondary italic">{{
                    $t('admin.users.currentUser')
                  }}</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="totalPages > 1" class="flex justify-center gap-2 mt-6">
          <button
            :disabled="currentPage === 1"
            class="btn-secondary px-4 py-2 rounded-xl disabled:opacity-50"
            data-testid="btn-prev-page"
            @click="currentPage = Math.max(1, currentPage - 1)"
          >
            <Icon icon="mdi:chevron-left" class="w-5 h-5" />
          </button>
          <span class="px-4 py-2 txt-primary">{{ currentPage }} / {{ totalPages }}</span>
          <button
            :disabled="currentPage === totalPages"
            class="btn-secondary px-4 py-2 rounded-xl disabled:opacity-50"
            data-testid="btn-next-page"
            @click="currentPage = Math.min(totalPages, currentPage + 1)"
          >
            <Icon icon="mdi:chevron-right" class="w-5 h-5" />
          </button>
        </div>
      </div>
    </div>

    <Teleport to="#app">
      <Transition name="modal">
        <div
          v-if="showDeleteModal"
          class="edge-safe fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm"
          data-testid="modal-delete-user"
          @click.self="closeDeleteModal()"
        >
          <div
            class="surface-elevated w-full max-w-md p-6 m-4"
            data-testid="modal-delete-user-content"
          >
            <div class="flex items-center justify-center mb-4">
              <Icon icon="mdi:alert-circle-outline" class="w-12 h-12 text-danger" />
            </div>
            <h3 class="text-xl font-bold text-center txt-primary mb-2">
              {{ $t('admin.users.deleteConfirmTitle') }}
            </h3>
            <p class="text-center txt-secondary mb-4">
              {{ $t('admin.users.deleteConfirmDesc', { email: userToDelete?.email }) }}
            </p>
            <div
              v-if="userToDelete?.managed"
              :id="deleteManagedNoticeId"
              class="alert-warning text-sm mb-4"
              data-testid="delete-user-managed-notice"
            >
              <p class="alert-warning-text">{{ $t('admin.users.managed.deleteNotice') }}</p>
            </div>
            <label
              class="flex items-start gap-3 p-4 rounded-lg bg-red-50 dark:bg-red-900/10 border border-red-200 dark:border-red-800/30 mb-6 cursor-pointer hover:bg-red-100 dark:hover:bg-red-900/20 transition-colors"
              data-testid="label-delete-confirm"
            >
              <input
                v-model="deleteConfirmed"
                type="checkbox"
                :aria-describedby="userToDelete?.managed ? deleteManagedNoticeId : undefined"
                class="mt-1 w-4 h-4 text-red-600 rounded border-red-300 focus:ring-red-500 dark:border-red-700 dark:bg-red-900/30 cursor-pointer"
                data-testid="checkbox-delete-confirm"
              />
              <span class="text-sm txt-secondary leading-relaxed">
                {{ $t('admin.users.deleteConfirmCheckbox') }}
              </span>
            </label>
            <div class="flex justify-end gap-3">
              <button
                class="btn-secondary py-2 px-4 rounded-xl"
                data-testid="btn-cancel-delete-user"
                @click="closeDeleteModal()"
              >
                {{ $t('common.cancel') }}
              </button>
              <button
                :disabled="!deleteConfirmed"
                class="btn-danger py-2 px-4 rounded-xl disabled:opacity-50 disabled:cursor-not-allowed"
                data-testid="btn-confirm-delete-user"
                @click="deleteUser()"
              >
                {{ $t('common.delete') }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted, useId } from 'vue'
import { Icon } from '@iconify/vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { adminApi, type AdminUser, type LevelGrant } from '@/services/api/adminApi'
import PeopleLiteracyBar from '@/components/people/PeopleLiteracyBar.vue'
import UserLastActive from '@/components/people/UserLastActive.vue'
import UserOriginPill from '@/components/people/UserOriginPill.vue'
import UserOriginFilter from '@/components/people/UserOriginFilter.vue'
import type { LiteracyAdmin } from '@/services/api/aiLiteracyApi'
import { useAuthStore } from '@/stores/auth'
import { useDateFormat } from '@/composables/useDateFormat'
import UserLevelGrants from '@/components/people/UserLevelGrants.vue'
import { useDialog } from '@/composables/useDialog'
import { useManagedAccountConfirm } from '@/composables/useManagedAccountConfirm'
import { useNotification } from '@/composables/useNotification'
import { useEscapeKey } from '@/composables/useEscapeKey'
import { useLevelName } from '@/composables/useLevelName'
import { isIamImpersonationDisabled } from '@/composables/useIamFeature'
import { ASSIGNABLE_LEVELS } from '@/utils/accountLevels'
import { ADMIN_USER_SORTS, type AdminUserSort } from '@/utils/adminUserSorts'
import type { AccountOrigin } from '@/utils/accountOrigins'
import { isMailerConfigured } from '@/utils/mailerConfigured'

withDefaults(
  defineProps<{
    showIamColumns?: boolean
  }>(),
  { showIamColumns: false }
)

const { t } = useI18n()
const { levelName } = useLevelName()
const { formatDateTime } = useDateFormat()
const authStore = useAuthStore()
const { success, error: showError } = useNotification()
const { confirm } = useDialog()
const managedAccount = useManagedAccountConfirm()
const router = useRouter()
const mailerConfigured = computed(() => isMailerConfigured())
const showAddUser = ref(false)
const addingUser = ref(false)
const newUser = ref({ email: '', displayName: '', password: '', level: 'NEW' })

const users = ref<AdminUser[]>([])
const literacyRequired = ref(false)
const literacyUsers = ref<Record<string, boolean>>({})

function onLiteracy(status: LiteracyAdmin): void {
  literacyRequired.value = status.required
  literacyUsers.value = status.users
}
const usersLoading = ref(false)
const userSearch = ref('')
const userSort = ref<AdminUserSort>('newest')
const userOrigin = ref<AccountOrigin | ''>('')
const currentPage = ref(1)
const itemsPerPage = ref(50)
const totalUsers = ref(0)
const totalPages = computed(() => Math.ceil(totalUsers.value / itemsPerPage.value))
const currentUserId = computed(() => authStore.user?.id)
const impersonationDisabled = computed(() => isIamImpersonationDisabled())

const showDeleteModal = ref(false)
const userToDelete = ref<AdminUser | null>(null)
const deleteConfirmed = ref(false)
// The box names the single sign-on notice, so a screen reader reads it too.
const deleteManagedNoticeId = useId()

let loadSequence = 0

watch(currentPage, () => {
  loadUsers()
})

async function loadUsers() {
  const seq = ++loadSequence
  usersLoading.value = true
  try {
    const response = await adminApi.getUsers(
      currentPage.value,
      itemsPerPage.value,
      userSearch.value,
      userSort.value,
      userOrigin.value
    )
    if (seq !== loadSequence) return
    if (response && response.users) {
      users.value = response.users
      totalUsers.value = response.total
    } else {
      showError(t('admin.users.invalidResponse'))
    }
  } catch (error) {
    if (seq !== loadSequence) return
    showError(error instanceof Error ? error.message : t('admin.users.loadFailed'))
  } finally {
    if (seq === loadSequence) {
      usersLoading.value = false
    }
  }
}

let searchTimeout: ReturnType<typeof setTimeout> | null = null

function debouncedSearchUsers() {
  if (searchTimeout) {
    clearTimeout(searchTimeout)
  }
  searchTimeout = setTimeout(() => {
    currentPage.value = 1
    loadUsers()
  }, 300)
}

function sortUsers(): void {
  if (currentPage.value === 1) {
    loadUsers()
  } else {
    currentPage.value = 1
  }
}

async function submitAddUser(): Promise<void> {
  addingUser.value = true
  try {
    await adminApi.createUserAccount({
      email: newUser.value.email,
      displayName: newUser.value.displayName,
      level: newUser.value.level,
      password: newUser.value.password,
    })
    newUser.value = { email: '', displayName: '', password: '', level: 'NEW' }
    showAddUser.value = false
    success(t('admin.users.accountCreated'))
    await loadUsers()
  } catch (err) {
    showError(err instanceof Error ? err.message : t('admin.users.createFailed'))
  } finally {
    addingUser.value = false
  }
}

async function confirmVerify(user: AdminUser): Promise<void> {
  const ok = await confirm({
    title: t('admin.users.markVerified'),
    message: t('admin.users.markVerifiedConfirm', { email: user.email ?? '' }),
    ...managedAccount.gate(user.managed),
  })
  if (!ok) return
  try {
    const done = await managedAccount.run(user.id, !!user.managed, (confirmId) =>
      adminApi.markUserVerified(user.id, confirmId)
    )
    if (!done) return
    success(t('admin.users.verifiedNow'))
    await loadUsers()
  } catch (err) {
    showError(err instanceof Error ? err.message : t('admin.users.verifyFailed'))
  }
}

async function resendVerification(user: AdminUser): Promise<void> {
  const ok = await confirm({
    title: t('admin.users.resendVerification'),
    message: t('admin.users.resendVerificationConfirm', { email: user.email ?? '' }),
    ...managedAccount.gate(user.managed),
  })
  if (!ok) return
  try {
    const done = await managedAccount.run(user.id, !!user.managed, (confirmId) =>
      adminApi.resendUserVerification(user.id, confirmId)
    )
    if (!done) return
    success(t('admin.users.resent'))
  } catch (err) {
    showError(err instanceof Error ? err.message : t('admin.users.resendFailed'))
  }
}

function applyLevelChange(
  userId: number,
  change: { level: AdminUser['level']; grants: LevelGrant[] }
): void {
  const target = users.value.find((u) => u.id === userId)
  if (!target) return
  target.level = change.level
  target.grants = change.grants
}

function confirmDeleteUser(user: AdminUser) {
  userToDelete.value = user
  deleteConfirmed.value = false
  showDeleteModal.value = true
}

function closeDeleteModal() {
  showDeleteModal.value = false
  userToDelete.value = null
  deleteConfirmed.value = false
}

useEscapeKey(closeDeleteModal, showDeleteModal)

async function deleteUser() {
  if (!userToDelete.value) return

  const target = userToDelete.value
  const userEmail = target.email

  try {
    const done = await managedAccount.run(
      target.id,
      !!target.managed,
      (confirmId) => adminApi.deleteUser(target.id, confirmId),
      t('admin.users.managed.deleteNotice')
    )
    if (!done) return
    users.value = users.value.filter((u: AdminUser) => u.id !== target.id)
    totalUsers.value--
    closeDeleteModal()
    success(t('admin.users.userDeleted', { email: userEmail }))
  } catch (error) {
    showError(error instanceof Error ? error.message : t('admin.users.userDeleteFailed'))
  }
}

async function confirmImpersonate(targetUser: AdminUser) {
  if (impersonationDisabled.value) {
    showError(t('admin.impersonate.disabled'))
    return
  }
  const targetEmail = targetUser.email ?? `#${targetUser.id}`

  if (targetUser.id === currentUserId.value) {
    showError(t('admin.impersonate.cannotImpersonateSelf'))
    return
  }

  const confirmed = await confirm({
    title: t('admin.impersonate.confirmTitle', { email: targetEmail }),
    message: t('admin.impersonate.confirmMessage', { email: targetEmail }),
    confirmText: t('admin.impersonate.confirmAction'),
    danger: true,
  })
  if (!confirmed) return

  const result = await authStore.startImpersonation(targetUser.id)
  if (!result.success) {
    showError(result.error ?? t('admin.impersonate.startFailed'))
    return
  }

  success(t('admin.impersonate.started', { email: targetEmail }))
  await router.push('/').catch(() => {})
}

function formatDate(dateStr: string): string {
  if (!dateStr) return '—'
  try {
    const date = new Date(dateStr)
    if (isNaN(date.getTime())) return '—'
    return formatDateTime(date)
  } catch {
    return '—'
  }
}

onMounted(() => {
  loadUsers()
})

onUnmounted(() => {
  if (searchTimeout) {
    clearTimeout(searchTimeout)
    searchTimeout = null
  }
})
</script>
