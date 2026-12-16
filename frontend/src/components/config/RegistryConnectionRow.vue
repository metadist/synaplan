<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { connectionsApi, type ConnectionItem } from '@/services/api/connectionsApi'
import ConnectionStatusPill from '@/components/config/ConnectionStatusPill.vue'

const props = defineProps<{
  item: ConnectionItem
  locale: string
}>()

const emit = defineEmits<{
  changed: [item: ConnectionItem]
  removed: [id: string]
  reconnect: []
}>()

const { t } = useI18n()
const dialog = useDialog()
const { success, error: showError } = useNotification()

const testing = ref(false)
const editing = ref(false)
const saving = ref(false)
const name = ref('')
const username = ref('')
const appPassword = ref('')
const folder = ref('Synaplan')
const calendar = ref('')
const serverUrl = ref('')

const isDav = computed(() => props.item.type === 'webdav' || props.item.type === 'caldav')

const promptName = computed((): string => {
  if (typeof props.item.channel === 'string' && props.item.channel.trim() !== '') {
    return props.item.channel
  }
  const fromConfig = props.item.config?.channel
  return typeof fromConfig === 'string' ? fromConfig : ''
})

const formatChecked = (timestamp: number | null): string =>
  timestamp
    ? new Date(timestamp * 1000).toLocaleString(props.locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
      })
    : ''

const NEXTCLOUD_FILES = '/remote.php/dav/files/'
const NEXTCLOUD_CALENDARS = '/remote.php/dav/calendars/'
const OPENCLOUD_FILES = '/remote.php/webdav'
const DEFAULT_CALENDAR = 'personal'

/** What was stored when the form opened. `path` is empty when the form shows the full address. */
const storedDav = ref({ address: '', server: '', path: '', pathUser: '', login: '', calendar: '' })

/**
 * Splits the address the way DavConnectionForm builds it: Nextcloud and
 * OpenCloud show their server and keep the path aside. An address the user typed
 * in full (channel "folder", or "folder-2" for a second one) is shown in full.
 */
const parseDavConfig = () => {
  const config = props.item.config ?? {}
  const isCalendar = props.item.type === 'caldav'
  const address = typeof config.base_url === 'string' ? config.base_url : ''
  const base = address.replace(/\/+$/, '')
  const at = base.indexOf('/remote.php/')
  const path = at >= 0 ? base.slice(at) : ''
  const isPreset = isCalendar
    ? path.startsWith(NEXTCLOUD_CALENDARS)
    : (path === OPENCLOUD_FILES || path.startsWith(NEXTCLOUD_FILES)) &&
      !/^folder(-\d+)?$/.test(String(config.channel ?? ''))
  const [pathUser = '', pathCalendar = ''] = isPreset
    ? path.split('/').slice(4).map(decodeURIComponent)
    : []
  storedDav.value = {
    address,
    server: isPreset ? base.slice(0, at) : base,
    path: isPreset ? path : '',
    pathUser,
    login: (typeof config.username === 'string' && config.username.trim()) || pathUser,
    calendar: isPreset && isCalendar ? pathCalendar : DEFAULT_CALENDAR,
  }
  serverUrl.value = storedDav.value.server
  username.value = storedDav.value.login
  calendar.value = storedDav.value.calendar || DEFAULT_CALENDAR
  folder.value = typeof config.folder === 'string' ? config.folder : 'Synaplan'
}

const openEdit = () => {
  name.value = props.item.name
  appPassword.value = ''
  parseDavConfig()
  editing.value = true
}

const davBaseUrl = (): string => {
  const stored = storedDav.value
  const server = serverUrl.value.trim().replace(/\/+$/, '')
  const login = username.value.trim()
  const sameLogin = login === stored.login
  if (server === stored.server && sameLogin && calendar.value.trim() === stored.calendar) {
    return stored.address
  }
  // The login can differ from the user in the path (an email address, say).
  const user = encodeURIComponent((sameLogin && stored.pathUser) || login)
  if (props.item.type === 'caldav') {
    return `${server}${NEXTCLOUD_CALENDARS}${user}/${encodeURIComponent(calendar.value.trim())}`
  }
  // A full WebDAV address in the server field is used as it is.
  if (server.includes('/remote.php/')) {
    return server
  }
  return stored.path.startsWith(NEXTCLOUD_FILES) && !sameLogin
    ? `${server}${NEXTCLOUD_FILES}${user}`
    : `${server}${stored.path}`
}

const onTest = async () => {
  testing.value = true
  try {
    const result = await connectionsApi.test(props.item.id)
    emit('changed', result.connection)
    if (false === result.succeeded) {
      showError(result.error || t('config.connections.testFailed'))
      return
    }
    success(
      result.account
        ? t('config.connections.testOkAccount', { account: result.account })
        : t('config.connections.testOk')
    )
  } catch {
    showError(t('config.connections.testFailed'))
  } finally {
    testing.value = false
  }
}

const onSave = async () => {
  if (!name.value.trim() || saving.value) return
  saving.value = true
  try {
    const payload: { name: string; secret?: string; config?: Record<string, unknown> } = {
      name: name.value.trim(),
    }
    if (appPassword.value) payload.secret = appPassword.value
    if (isDav.value) {
      payload.config = {
        ...(props.item.config ?? {}),
        base_url: davBaseUrl(),
        username: username.value.trim(),
      }
      if (props.item.type === 'webdav') {
        payload.config.folder = folder.value.trim() || 'Synaplan'
      }
    }
    const updated = await connectionsApi.update(props.item.id, payload)
    emit('changed', updated)
    editing.value = false
    success(t('config.connections.updated'))
    await onTest()
  } catch {
    showError(t('config.connections.updateFailed'))
  } finally {
    saving.value = false
  }
}

const onDelete = async () => {
  const confirmed = await dialog.confirm({
    title: t('config.connections.deleteTitle'),
    message: t('config.connections.deleteMessage', { name: props.item.name }),
    confirmText: t('config.connections.deleteConfirm'),
    danger: true,
  })
  if (!confirmed) return
  try {
    await connectionsApi.remove(props.item.id)
    emit('removed', props.item.id)
    success(t('config.connections.deleted', { name: props.item.name }))
  } catch {
    showError(t('config.connections.deleteFailed'))
  }
}
</script>

<template>
  <li class="surface-card p-4 space-y-3" data-testid="connection-row">
    <!-- Name + status get the full card width so neither is squeezed on phones. -->
    <div class="flex items-start justify-between gap-3">
      <div class="flex-1 min-w-0">
        <p class="font-medium txt-primary break-words">{{ item.name }}</p>
        <p class="text-xs txt-secondary mt-0.5">
          {{ $t(`config.connections.types.${item.type}`, item.type) }}
          <span v-if="item.last_checked">
            ·
            {{ $t('config.connections.lastChecked', { when: formatChecked(item.last_checked) }) }}
          </span>
        </p>
      </div>
      <ConnectionStatusPill :status="item.status" class="shrink-0 mt-0.5" />
    </div>

    <p v-if="item.status === 'reauth_required'" class="text-xs text-[var(--status-warning)]">
      {{ $t('config.connections.reauthHint') }}
    </p>

    <!-- The chat word: this is what the user types in a message to use the connection. -->
    <div
      v-if="promptName"
      class="flex items-start gap-2.5 rounded-lg bg-[var(--brand-alpha-light)] px-3 py-2.5"
      data-testid="connection-channel"
    >
      <Icon
        icon="heroicons:chat-bubble-oval-left-ellipsis"
        class="w-4 h-4 text-[var(--brand)] shrink-0 mt-1"
        aria-hidden="true"
      />
      <p class="text-sm txt-primary leading-relaxed min-w-0">
        <i18n-t keypath="config.connections.channelHint" tag="span" scope="global">
          <template #channel>
            <span class="pill mx-0.5 font-mono">{{ promptName }}</span>
          </template>
        </i18n-t>
      </p>
    </div>

    <!-- Actions share the row evenly on phones instead of crushing the text column. -->
    <div class="flex flex-wrap gap-2">
      <button
        v-if="
          (item.type === 'm365' || item.type === 'dropbox') && item.status === 'reauth_required'
        "
        type="button"
        class="btn-primary inline-flex items-center justify-center gap-2 px-3 py-2 rounded-xl text-sm font-medium flex-1 sm:flex-none"
        @click="emit('reconnect')"
      >
        <Icon icon="heroicons:arrow-path" class="w-4 h-4" />
        {{ $t('config.connections.reconnect') }}
      </button>
      <button
        type="button"
        class="btn-secondary inline-flex items-center justify-center gap-2 px-3 py-2 rounded-xl text-sm font-medium flex-1 sm:flex-none"
        :disabled="testing"
        data-testid="btn-test-connection"
        @click="onTest"
      >
        <Icon
          :icon="testing ? 'heroicons:arrow-path' : 'heroicons:signal'"
          :class="['w-4 h-4', testing && 'animate-spin']"
        />
        {{ testing ? $t('config.connections.testing') : $t('config.connections.test') }}
      </button>
      <button
        type="button"
        class="btn-secondary inline-flex items-center justify-center gap-2 px-3 py-2 rounded-xl text-sm font-medium flex-1 sm:flex-none"
        data-testid="btn-edit-connection"
        @click="openEdit"
      >
        <Icon icon="heroicons:pencil-square" class="w-4 h-4" />
        {{ $t('common.edit') }}
      </button>
      <button
        type="button"
        class="icon-ghost icon-ghost--danger inline-flex items-center justify-center gap-2 px-3 py-2 rounded-xl text-sm font-medium flex-1 sm:flex-none"
        data-testid="btn-delete-connection"
        @click="onDelete"
      >
        <Icon icon="heroicons:trash" class="w-4 h-4" />
        {{ $t('common.delete') }}
      </button>
    </div>

    <form
      v-if="editing"
      class="space-y-3 pt-1"
      data-testid="connection-edit-form"
      @submit.prevent="onSave"
    >
      <label class="block text-sm">
        <span class="txt-secondary">{{ $t('config.connections.editName') }}</span>
        <input
          v-model="name"
          type="text"
          required
          class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="connection-edit-name"
        />
      </label>
      <template v-if="isDav">
        <label class="block text-sm">
          <span class="txt-secondary">{{
            item.type === 'caldav' || storedDav.path
              ? $t('config.connections.providers.dav.serverUrl')
              : $t('config.connections.providers.dav.davUrl')
          }}</span>
          <input
            v-model="serverUrl"
            type="url"
            required
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="connection-edit-server"
          />
        </label>
        <div class="grid sm:grid-cols-2 gap-3">
          <label class="block text-sm">
            <span class="txt-secondary">{{ $t('config.connections.providers.dav.username') }}</span>
            <input
              v-model="username"
              type="text"
              required
              autocomplete="off"
              class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
              data-testid="connection-edit-username"
            />
          </label>
          <label class="block text-sm">
            <span class="txt-secondary">{{
              $t('config.connections.providers.dav.appPassword')
            }}</span>
            <input
              v-model="appPassword"
              type="password"
              autocomplete="new-password"
              class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
              data-testid="connection-edit-password"
            />
          </label>
        </div>
        <p class="text-xs txt-secondary">{{ $t('config.connections.keepPassword') }}</p>
        <label v-if="item.type === 'webdav'" class="block text-sm">
          <span class="txt-secondary">{{ $t('config.connections.providers.dav.folder') }}</span>
          <input
            v-model="folder"
            type="text"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="connection-edit-folder"
          />
        </label>
        <label v-else class="block text-sm">
          <span class="txt-secondary">{{
            $t('config.connections.providers.dav.withCalendar')
          }}</span>
          <input
            v-model="calendar"
            type="text"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="connection-edit-calendar"
          />
        </label>
      </template>
      <div class="flex gap-2">
        <button
          type="submit"
          class="btn-primary inline-flex items-center px-4 py-2 rounded-xl text-sm font-medium"
          :disabled="saving || !name.trim()"
          data-testid="btn-save-connection"
        >
          {{ saving ? $t('common.saving') : $t('common.save') }}
        </button>
        <button
          type="button"
          class="btn-secondary inline-flex items-center px-4 py-2 rounded-xl text-sm font-medium"
          @click="editing = false"
        >
          {{ $t('common.cancel') }}
        </button>
      </div>
    </form>
  </li>
</template>
