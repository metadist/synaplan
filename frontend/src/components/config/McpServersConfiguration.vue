<template>
  <div class="space-y-6" data-testid="page-config-mcp-servers">
    <PageHeader
      :title="$t('mcpServers.title')"
      :subtitle="$t('mcpServers.description')"
      icon="heroicons:server-stack"
      data-testid="section-header"
    />

    <!-- Client status -->
    <div class="surface-card p-6" data-testid="section-mcp-overview">
      <div
        class="rounded-xl px-4 py-4 flex flex-col sm:flex-row sm:items-center gap-3 border"
        :class="
          clientEnabled
            ? 'bg-[var(--status-success-muted)] border-[var(--status-success)]'
            : 'bg-[var(--status-warning-muted)] border-[var(--status-warning)]'
        "
        data-testid="mcp-client-status"
      >
        <div class="flex items-start gap-3 flex-1 min-w-0">
          <Icon
            :icon="clientEnabled ? 'heroicons:check-circle' : 'heroicons:exclamation-triangle'"
            class="w-6 h-6 shrink-0 mt-0.5"
            :class="clientEnabled ? 'text-[var(--status-success)]' : 'text-[var(--status-warning)]'"
            aria-hidden="true"
          />
          <div class="min-w-0">
            <p class="text-sm font-semibold txt-primary">
              {{ clientEnabled ? $t('mcpServers.clientOnTitle') : $t('mcpServers.clientOffTitle') }}
            </p>
            <p class="text-sm txt-secondary mt-0.5 leading-relaxed">
              {{
                clientEnabled
                  ? $t('mcpServers.clientOnText')
                  : isAdmin
                    ? $t('mcpServers.clientOffAdminText')
                    : $t('mcpServers.clientOffUserText')
              }}
              <RouterLink
                v-if="isAdmin"
                :to="{ path: '/admin/config', query: { tab: 'channels', section: 'mcp' } }"
                class="text-[var(--brand)] hover:underline ml-1"
                data-testid="link-mcp-system-config"
              >
                {{ $t('mcpServers.clientAdminLink') }}
              </RouterLink>
            </p>
          </div>
        </div>
        <button
          v-if="isAdmin && !clientEnabled"
          type="button"
          class="btn-primary px-4 py-2 rounded-xl text-sm font-medium whitespace-nowrap shrink-0 disabled:opacity-50"
          :disabled="togglingClient"
          data-testid="btn-mcp-enable-client"
          @click="setClientEnabled(true)"
        >
          {{ togglingClient ? $t('common.saving') : $t('mcpServers.clientEnable') }}
        </button>
        <label v-else-if="isAdmin" class="inline-flex items-center gap-3 cursor-pointer shrink-0">
          <span class="text-sm txt-secondary">{{ $t('mcpServers.clientToggle') }}</span>
          <span class="relative inline-flex">
            <input
              type="checkbox"
              class="sr-only peer"
              :checked="clientEnabled"
              :disabled="togglingClient"
              data-testid="toggle-mcp-client"
              @change="setClientEnabled(!clientEnabled)"
            />
            <span
              class="w-11 h-6 bg-gray-300 dark:bg-gray-700 rounded-full peer-checked:bg-[var(--brand)] peer-disabled:opacity-50 transition-colors"
            ></span>
            <span
              class="absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform peer-checked:translate-x-5"
            ></span>
          </span>
        </label>
      </div>
    </div>

    <!-- Server list -->
    <div class="surface-card p-6" data-testid="section-mcp-list">
      <div class="flex items-center justify-between mb-4">
        <h3 class="text-lg font-semibold txt-primary">{{ $t('mcpServers.listTitle') }}</h3>
        <button
          type="button"
          class="btn-primary px-4 py-2 rounded-xl text-sm font-medium"
          data-testid="btn-mcp-add"
          @click="startCreate"
        >
          {{ $t('mcpServers.add') }}
        </button>
      </div>

      <div
        v-if="!loading && servers.length === 0 && !editorOpen"
        class="space-y-4"
        data-testid="mcp-empty"
      >
        <div>
          <p class="txt-primary text-sm font-medium">{{ $t('mcpServers.empty') }}</p>
          <p class="txt-secondary text-sm mt-1 leading-relaxed">{{ $t('mcpServers.emptyHint') }}</p>
        </div>
        <McpTemplatePicker
          :model-value="activeTemplate"
          :oauth-enabled="oauthConnectorsEnabled"
          @update:model-value="startCreateFromTemplate"
        />
      </div>

      <ul v-else class="divide-y divide-light-border/20 dark:divide-dark-border/20">
        <li
          v-for="server in servers"
          :key="server.id"
          class="py-3 flex flex-wrap items-center gap-3"
          :data-testid="`mcp-server-${server.id}`"
        >
          <div class="flex-1 min-w-0">
            <p class="txt-primary text-sm font-medium truncate">{{ server.name }}</p>
            <p class="txt-secondary text-xs font-mono truncate">{{ server.url }}</p>
            <p
              v-if="server.oauth_sign_in_host"
              class="txt-secondary text-xs truncate"
              :data-testid="`mcp-sign-in-host-${server.id}`"
            >
              {{ $t('mcpServers.signInHost', { host: server.oauth_sign_in_host }) }}
            </p>
            <p
              v-if="isBuiltIn(server)"
              class="txt-secondary text-xs"
              :data-testid="`mcp-built-in-${server.id}`"
            >
              {{ $t('mcpServers.builtInHint') }}
            </p>
          </div>
          <span
            class="text-xs px-2 py-1 rounded-full"
            :class="
              server.enabled
                ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400'
                : 'bg-gray-500/10 txt-secondary'
            "
          >
            {{ server.enabled ? $t('mcpServers.enabled') : $t('mcpServers.disabled') }}
          </span>
          <span
            v-if="server.auth_mode === 'oauth'"
            class="text-xs px-2 py-1 rounded-full"
            :class="oauthStatusClass(server.oauth_status)"
            :data-testid="`mcp-oauth-status-${server.id}`"
          >
            {{ oauthStatusLabel(server.oauth_status) }}
          </span>
          <div class="flex items-center gap-2">
            <button
              v-if="server.auth_mode === 'oauth' && oauthConnectorsEnabled"
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :disabled="connectingId === server.id"
              :data-testid="`btn-mcp-oauth-${server.id}`"
              @click="startOAuth(server)"
            >
              {{
                connectingId === server.id
                  ? $t('mcpServers.connecting')
                  : server.oauth_status === 'not_connected' || !server.oauth_status
                    ? $t('mcpServers.connect')
                    : $t('mcpServers.reconnect')
              }}
            </button>
            <button
              v-if="server.auth_mode === 'oauth' && hasOAuthTokens(server)"
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :disabled="disconnectingId === server.id"
              :data-testid="`btn-mcp-oauth-disconnect-${server.id}`"
              @click="disconnectOAuth(server)"
            >
              {{
                disconnectingId === server.id
                  ? $t('mcpServers.disconnecting')
                  : $t('mcpServers.disconnect')
              }}
            </button>
            <button
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :disabled="testingId === server.id"
              :data-testid="`btn-mcp-test-${server.id}`"
              @click="testServer(server)"
            >
              {{ testingId === server.id ? $t('mcpServers.testing') : $t('mcpServers.test') }}
            </button>
            <button
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :aria-expanded="permissionsId === server.id"
              :data-testid="`btn-mcp-permissions-${server.id}`"
              @click="togglePermissions(server.id ?? null)"
            >
              {{
                permissionsId === server.id
                  ? $t('mcpServers.permissions.hide')
                  : $t('mcpServers.permissions.open')
              }}
            </button>
            <button
              v-if="isBuiltIn(server)"
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :disabled="togglingId === server.id"
              :data-testid="`btn-mcp-toggle-${server.id}`"
              @click="toggleBuiltIn(server)"
            >
              {{ server.enabled ? $t('mcpServers.turnOff') : $t('mcpServers.turnOn') }}
            </button>
            <button
              v-if="!isBuiltIn(server)"
              type="button"
              class="text-sm text-[var(--brand)] hover:underline"
              :data-testid="`btn-mcp-edit-${server.id}`"
              @click="startEdit(server)"
            >
              {{ $t('common.edit') }}
            </button>
            <button
              v-if="!isBuiltIn(server)"
              type="button"
              class="text-sm text-red-500 hover:underline"
              :data-testid="`btn-mcp-delete-${server.id}`"
              @click="removeServer(server)"
            >
              {{ $t('common.delete') }}
            </button>
          </div>
          <div v-if="permissionsId === server.id" class="w-full pl-1">
            <McpToolPermissions :server-id="server.id" :server-name="server.name ?? ''" />
          </div>
          <div v-if="toolsByServer[server.id ?? -1]" class="w-full pl-1">
            <p class="text-xs txt-secondary mb-1">
              {{
                $t('mcpServers.discoveredTools', { count: toolsByServer[server.id ?? -1].length })
              }}
            </p>
            <ul class="flex flex-wrap gap-2">
              <li
                v-for="tool in toolsByServer[server.id ?? -1]"
                :key="tool.name"
                class="text-xs px-2 py-1 rounded bg-[var(--brand)]/10 txt-primary font-mono"
                :title="tool.description"
              >
                {{ tool.name }}
              </li>
            </ul>
          </div>
        </li>
      </ul>
    </div>

    <!-- Task usage: which tasks may pull data from the connected servers.
         Connecting a server alone does nothing — every task (routing topic)
         must opt in via its `tool_mcp` prompt metadata. Surfacing the flip
         switches HERE closes the "I connected a server but nothing happens"
         onboarding gap. -->
    <div
      v-if="servers.length > 0 && taskPrompts.length > 0"
      class="surface-card p-6"
      data-testid="section-mcp-usage"
    >
      <h3 class="text-lg font-semibold txt-primary mb-1">{{ $t('mcpServers.usageTitle') }}</h3>
      <p class="txt-secondary text-sm leading-relaxed mb-4">
        {{ $t('mcpServers.usageDescription') }}
      </p>

      <p
        v-if="showNotUsedWarning"
        class="text-sm mb-4 px-3 py-2 rounded bg-amber-500/10 text-amber-600 dark:text-amber-400"
        data-testid="mcp-usage-warning"
      >
        {{ $t('mcpServers.usageNotUsedWarning') }}
      </p>

      <ul class="divide-y divide-light-border/20 dark:divide-dark-border/20">
        <li
          v-for="prompt in taskPrompts"
          :key="prompt.id"
          class="py-3 flex items-center gap-3"
          :data-testid="`mcp-usage-${prompt.topic}`"
        >
          <div class="flex-1 min-w-0">
            <p class="txt-primary text-sm font-medium truncate">{{ prompt.name }}</p>
            <p class="txt-secondary text-xs truncate">{{ prompt.shortDescription }}</p>
          </div>
          <label class="inline-flex items-center gap-3 cursor-pointer flex-shrink-0">
            <span class="text-xs txt-secondary">
              {{
                prompt.metadata?.tool_mcp === true
                  ? $t('mcpServers.usageOn')
                  : $t('mcpServers.usageOff')
              }}
            </span>
            <span class="relative inline-flex">
              <input
                type="checkbox"
                class="sr-only peer"
                :checked="prompt.metadata?.tool_mcp === true"
                :disabled="togglingPromptId === prompt.id"
                :data-testid="`toggle-mcp-topic-${prompt.topic}`"
                @change="toggleTopicMcp(prompt)"
              />
              <span
                class="w-11 h-6 bg-gray-300 dark:bg-gray-700 rounded-full peer-checked:bg-[var(--brand)] peer-disabled:opacity-50 transition-colors"
              ></span>
              <span
                class="absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform peer-checked:translate-x-5"
              ></span>
            </span>
          </label>
        </li>
      </ul>

      <p class="text-xs txt-secondary mt-4">
        {{ $t('mcpServers.usageAdvancedHint') }}
        <RouterLink to="/ai/models?tab=topics" class="text-[var(--brand)] hover:underline">
          {{ $t('mcpServers.usageAdvancedLink') }}
        </RouterLink>
      </p>
    </div>

    <!-- Editor -->
    <div
      v-if="editorOpen"
      ref="editorSection"
      class="surface-card p-6 scroll-mt-4"
      data-testid="section-mcp-editor"
    >
      <h3 class="text-lg font-semibold txt-primary mb-1">
        {{ editingId ? $t('mcpServers.editTitle') : $t('mcpServers.addTitle') }}
      </h3>
      <p class="txt-secondary text-sm mb-5">
        {{ form.authMode === 'oauth' ? $t('mcpServers.oauthFormHint') : $t('mcpServers.formHint') }}
      </p>

      <div v-if="!editingId" class="mb-6">
        <McpTemplatePicker
          :model-value="activeTemplate"
          :oauth-enabled="oauthConnectorsEnabled"
          @update:model-value="applyTemplate"
        />
      </div>

      <div class="space-y-4">
        <label class="block">
          <span class="text-sm font-medium txt-primary">{{ $t('mcpServers.nameLabel') }}</span>
          <input
            v-model="form.name"
            type="text"
            class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
            data-testid="input-mcp-name"
          />
        </label>
        <McpServerUrlField
          v-model="form.url"
          :locked="addressLocked"
          :saved-url="editingId !== null ? editingUrl : ''"
          :has-saved-key="editingHasToken && form.authMode === 'bearer'"
          :signed-in="editingSignedIn && form.authMode === 'oauth'"
        />
        <McpServerAuthFields
          v-model:mode="form.authMode"
          v-model:auth-header="form.authHeader"
          v-model:auth-token="form.authToken"
          :oauth-enabled="oauthConnectorsEnabled"
          :locked="authLocked"
          :has-saved-token="editingHasToken"
        />
        <label class="inline-flex items-center gap-2 text-sm txt-primary">
          <input v-model="form.enabled" type="checkbox" class="accent-[var(--brand)]" />
          {{ $t('mcpServers.enabledLabel') }}
        </label>
      </div>

      <div class="flex flex-wrap items-center gap-3 mt-6">
        <button
          type="button"
          class="btn-primary px-4 py-2 rounded-xl text-sm font-medium disabled:opacity-50"
          :disabled="saving || !form.name.trim() || !form.url.trim()"
          data-testid="btn-mcp-save"
          @click="save"
        >
          {{
            saving
              ? $t('common.saving')
              : signsInOnSave
                ? $t('mcpServers.saveAndSignIn')
                : $t('common.save')
          }}
        </button>
        <button
          type="button"
          class="px-4 py-2 rounded-xl text-sm txt-secondary hover:txt-primary"
          @click="closeEditor"
        >
          {{ $t('common.cancel') }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import PageHeader from '@/components/PageHeader.vue'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { useMcpSignInStart } from '@/composables/useMcpSignInStart'
import { updateConfigValue } from '@/services/api/adminConfigApi'
import McpTemplatePicker from '@/components/config/McpTemplatePicker.vue'
import McpServerUrlField from '@/components/config/McpServerUrlField.vue'
import McpServerAuthFields from '@/components/config/McpServerAuthFields.vue'
import McpToolPermissions from '@/components/config/mcp/McpToolPermissions.vue'
import {
  MCP_CUSTOM_TEMPLATE,
  findMcpServerTemplate,
  isOAuthTemplate,
  type McpAuthMode,
  type McpServerTemplate,
} from '@/config/mcpServerTemplates'
import { mcpServersApi, type McpServer, type McpTool } from '@/services/api/mcpServersApi'
import { promptsApi, type PromptMetadata, type TaskPrompt } from '@/services/api/promptsApi'
import { useAuthStore } from '@/stores/auth'

const { t, locale } = useI18n()
const { confirm } = useDialog()
const { success, error } = useNotification()
const router = useRouter()
const route = useRoute()
const { connectingId, start: startOAuth, finish: finishSignIn } = useMcpSignInStart(() => load())
const authStore = useAuthStore()
const isAdmin = computed(() => authStore.isAdmin)

const loading = ref(true)
const saving = ref(false)
const clientEnabled = ref(false)
const oauthConnectorsEnabled = ref(false)
const togglingClient = ref(false)
const servers = ref<McpServer[]>([])
const toolsByServer = reactive<Record<number, McpTool[]>>({})
const testingId = ref<number | null>(null)
/** The connection whose permissions are open; `?server=ID&tab=permissions` opens it. */
const permissionsId = ref<number | null>(null)
const disconnectingId = ref<number | null>(null)

/** Opens or closes a connection's permissions and keeps that in the URL. */
const togglePermissions = (id: number | null) => {
  permissionsId.value = permissionsId.value === id ? null : id
  const query = { ...route.query }
  delete query.server
  delete query.tab
  if (permissionsId.value !== null) Object.assign(query, { server: String(id), tab: 'permissions' })
  void router.replace({ query })
}

// Task usage panel: routing topics with their `tool_mcp` opt-in state.
const taskPrompts = ref<TaskPrompt[]>([])
const togglingPromptId = ref<number | null>(null)

const showNotUsedWarning = computed(
  () =>
    clientEnabled.value &&
    servers.value.some((s) => s.enabled) &&
    taskPrompts.value.length > 0 &&
    !taskPrompts.value.some((p) => p.metadata?.tool_mcp === true)
)

const editorOpen = ref(false)
const editorSection = ref<HTMLElement | null>(null)
const editingId = ref<number | null>(null)
const editingHasToken = ref(false)
const editingUrl = ref('')
const editingAuthMode = ref<McpAuthMode>('bearer')
const editingSignedIn = ref(false)
const form = reactive({
  name: '',
  url: '',
  authHeader: '',
  authToken: '',
  enabled: true,
  authMode: 'bearer' as McpAuthMode,
})

const activeTemplate = ref(MCP_CUSTOM_TEMPLATE)

/** Only a template's fixed sign-in address is read-only; your own stays editable. */
const addressLocked = computed(
  () =>
    editingId.value === null &&
    isOAuthTemplate(findMcpServerTemplate(activeTemplate.value)) &&
    form.url === findMcpServerTemplate(activeTemplate.value).urlPrefill
)
const authLocked = computed(
  () =>
    editingId.value !== null && editingAuthMode.value === 'oauth' && !oauthConnectorsEnabled.value
)
/** A rename of a signed-in server does not send the person through consent again. */
const signsInOnSave = computed(
  () =>
    form.authMode === 'oauth' &&
    oauthConnectorsEnabled.value &&
    (editingId.value === null ||
      editingAuthMode.value !== 'oauth' ||
      !editingSignedIn.value ||
      form.url.trim().replace(/\/+$/, '') !== editingUrl.value.replace(/\/+$/, ''))
)

/**
 * Prefill only the fields a template owns. A name the user already typed is
 * kept unless it is still the previous template's default.
 */
const applyTemplate = (key: string) => {
  const previous = findMcpServerTemplate(activeTemplate.value)
  const next = findMcpServerTemplate(key)
  if (!form.name.trim() || form.name === previous.name) {
    form.name = next.name
  }
  form.authHeader = next.authHeader
  form.authMode = next.authMode ?? 'bearer'
  if (isOAuthTemplate(next) && next.urlPrefill) {
    form.url = next.urlPrefill
    form.authToken = ''
  } else if (isOAuthTemplate(previous) && form.url === previous.urlPrefill) {
    form.url = ''
  }
  activeTemplate.value = key
}

const resetForm = (template: McpServerTemplate = findMcpServerTemplate(MCP_CUSTOM_TEMPLATE)) => {
  Object.assign(form, {
    name: template.name,
    url: template.urlPrefill ?? '',
    authHeader: template.authHeader,
    authToken: '',
    enabled: true,
    authMode: template.authMode ?? 'bearer',
  })
  activeTemplate.value = template.key
}

const setClientEnabled = async (enabled: boolean) => {
  if (!isAdmin.value) return
  togglingClient.value = true
  const previous = clientEnabled.value
  clientEnabled.value = enabled
  try {
    const result = await updateConfigValue('MCP_CLIENT_ENABLED', enabled ? 'true' : 'false')
    if (!result.success) {
      throw new Error(result.error || t('mcpServers.clientUpdateFailed'))
    }
    success(enabled ? t('mcpServers.clientEnabledNotice') : t('mcpServers.clientDisabledNotice'))
    await load()
  } catch (err) {
    clientEnabled.value = previous
    error(err instanceof Error && err.message ? err.message : t('mcpServers.clientUpdateFailed'))
  } finally {
    togglingClient.value = false
  }
}

const load = async () => {
  loading.value = true
  try {
    const data = await mcpServersApi.list()
    clientEnabled.value = data.clientEnabled
    oauthConnectorsEnabled.value = data.oauthConnectorsEnabled
    servers.value = data.servers
  } catch {
    error(t('mcpServers.loadFailed'))
  } finally {
    loading.value = false
  }
}

const loadTaskPrompts = async () => {
  try {
    const prompts = await promptsApi.getPrompts(locale.value || 'en')
    // Widget assistants (w_*) are not routing topics; they cannot opt in.
    taskPrompts.value = prompts.filter((p) => !p.topic.startsWith('w_'))
  } catch {
    // Non-fatal: the usage panel simply stays hidden.
    taskPrompts.value = []
  }
}

/**
 * Flip the per-task "MCP Data Sources" opt-in (`tool_mcp` prompt metadata)
 * directly from the connections page. Mirrors TaskPromptsConfiguration's
 * save semantics: a plain user flipping a system default gets a personal
 * override copy; user-owned prompts (and admins on system prompts) update
 * in place. The full metadata map is sent because the backend replaces
 * metadata wholesale on save.
 */
const toggleTopicMcp = async (prompt: TaskPrompt) => {
  const next = !(prompt.metadata?.tool_mcp === true)
  const metadata: PromptMetadata = { ...(prompt.metadata || {}), tool_mcp: next }
  if (typeof metadata.aiModel !== 'number' || metadata.aiModel < 0) {
    metadata.aiModel = 0
  }

  togglingPromptId.value = prompt.id
  try {
    let updated: TaskPrompt
    if (prompt.isDefault && !prompt.isUserOverride && !isAdmin.value) {
      updated = await promptsApi.createPrompt({
        topic: prompt.topic,
        shortDescription: prompt.shortDescription,
        prompt: prompt.prompt,
        language: prompt.language || 'en',
        selectionRules: prompt.selectionRules ?? null,
        metadata,
      })
      updated = { ...updated, isUserOverride: true }
    } else {
      updated = await promptsApi.updatePrompt(prompt.id, { metadata })
    }

    const index = taskPrompts.value.findIndex((p) => p.id === prompt.id)
    if (index !== -1) {
      taskPrompts.value[index] = { ...taskPrompts.value[index], ...updated }
    }
    success(next ? t('mcpServers.usageEnabled') : t('mcpServers.usageDisabled'))
  } catch (err) {
    error(err instanceof Error && err.message ? err.message : t('mcpServers.usageUpdateFailed'))
  } finally {
    togglingPromptId.value = null
  }
}

const startCreate = () => {
  editingId.value = null
  editingHasToken.value = false
  resetForm()
  void revealEditor()
}

const startCreateFromTemplate = (key: string) => {
  if (key === 'notion') {
    void router.push('/apps/notion')
    return
  }
  startCreate()
  applyTemplate(key)
}

const startEdit = (server: McpServer) => {
  editingId.value = server.id ?? null
  editingHasToken.value = server.has_auth_token ?? false
  editingUrl.value = server.url ?? ''
  editingAuthMode.value = (server.auth_mode as McpAuthMode | undefined) ?? 'bearer'
  editingSignedIn.value =
    server.oauth_status === 'connected' || server.oauth_status === 'reauth_required'
  activeTemplate.value = MCP_CUSTOM_TEMPLATE
  Object.assign(form, {
    name: server.name ?? '',
    url: server.url ?? '',
    authHeader: server.auth_header ?? '',
    authToken: '',
    enabled: server.enabled ?? true,
    authMode: (server.auth_mode as McpAuthMode | undefined) ?? 'bearer',
  })
  void revealEditor()
}

/** The form sits below the server list and the task switches. Scroll it into
 *  view, and move focus into the form so the next Tab stays there. */
const revealEditor = async () => {
  editorOpen.value = true
  await nextTick()
  const editor = editorSection.value
  if (!editor) {
    return
  }
  editor
    .querySelector<HTMLElement>('input, textarea, select, button')
    ?.focus({ preventScroll: true })
  editor.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const closeEditor = () => {
  editorOpen.value = false
  resetForm()
}

const save = async () => {
  saving.value = true
  try {
    const payload = {
      name: form.name.trim(),
      url: form.url.trim(),
      auth_header: form.authHeader.trim(),
      enabled: form.enabled,
      ...(editingId.value === null || form.authMode !== editingAuthMode.value
        ? { auth_mode: form.authMode }
        : {}),
      // Only send the secret when the user actually typed one — absent keeps
      // the stored value.
      ...(form.authToken !== '' ? { auth_token: form.authToken } : {}),
    }
    const saved =
      editingId.value !== null
        ? await mcpServersApi.update(editingId.value, payload)
        : await mcpServersApi.create(payload)
    const shouldConnect = signsInOnSave.value && saved.id !== undefined
    if (!shouldConnect) {
      success(t('mcpServers.saved'))
    }
    closeEditor()
    await load()
    if (shouldConnect) {
      await startOAuth({ ...saved, id: saved.id }, true)
    }
  } catch (err) {
    error(err instanceof Error && err.message ? err.message : t('mcpServers.saveFailed'))
  } finally {
    saving.value = false
  }
}

const removeServer = async (server: McpServer) => {
  const confirmed = await confirm({
    title: t('mcpServers.deleteTitle'),
    message: t('mcpServers.deleteMessage', { name: server.name ?? '' }),
    confirmText: t('common.delete'),
    danger: true,
  })
  if (!confirmed || server.id === undefined) return

  try {
    await mcpServersApi.remove(server.id)
    success(t('mcpServers.deleted'))
    await load()
  } catch {
    error(t('mcpServers.deleteFailed'))
  }
}

/** The paired cloud's server is set up by the installation: no address, no key, no sign-in to edit. */
const isBuiltIn = (server: McpServer): boolean =>
  (server.auth_mode as string | undefined) === 'oidc'

const togglingId = ref<number | null>(null)

const toggleBuiltIn = async (server: McpServer) => {
  if (server.id === undefined) return
  togglingId.value = server.id
  try {
    await mcpServersApi.update(server.id, { enabled: !server.enabled })
    success(t('mcpServers.saved'))
    await load()
  } catch (err) {
    error(err instanceof Error && err.message ? err.message : t('mcpServers.saveFailed'))
  } finally {
    togglingId.value = null
  }
}

const testServer = async (server: McpServer) => {
  if (server.id === undefined) return
  testingId.value = server.id
  try {
    const result = await mcpServersApi.test(server.id)
    if (result.success) {
      toolsByServer[server.id] = result.tools
      success(t('mcpServers.testSuccess', { count: result.tools.length }))
    } else {
      error(result.error || t('mcpServers.testFailed'))
    }
  } catch {
    error(t('mcpServers.testFailed'))
  } finally {
    testingId.value = null
  }
}

const oauthStatusLabel = (status: string | null | undefined): string => {
  if (status === 'connected') return t('mcpServers.oauthConnected')
  if (status === 'reauth_required') return t('mcpServers.oauthReauth')
  return t('mcpServers.oauthNotConnected')
}

const oauthStatusClass = (status: string | null | undefined): string => {
  if (status === 'connected') return 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400'
  if (status === 'reauth_required') return 'bg-amber-500/10 text-amber-600 dark:text-amber-400'
  return 'bg-gray-500/10 txt-secondary'
}

const hasOAuthTokens = (server: McpServer): boolean =>
  server.oauth_status === 'connected' || server.oauth_status === 'reauth_required'

// Deliberately NOT gated on oauthConnectorsEnabled: clearing stored tokens
// must stay possible even after an admin turns the feature off.
const disconnectOAuth = async (server: McpServer) => {
  if (server.id === undefined) return
  const confirmed = await confirm({
    title: t('mcpServers.disconnectTitle'),
    message: t('mcpServers.disconnectMessage', { name: server.name ?? '' }),
    confirmText: t('mcpServers.disconnect'),
    danger: true,
  })
  if (!confirmed) return

  disconnectingId.value = server.id
  try {
    await mcpServersApi.disconnectOAuth(server.id)
    success(t('mcpServers.disconnected'))
    await load()
  } catch {
    error(t('mcpServers.disconnectFailed'))
  } finally {
    disconnectingId.value = null
  }
}

onMounted(async () => {
  void loadTaskPrompts()
  await load()
  const linked = Number(route.query.server)
  if (route.query.tab === 'permissions' && servers.value.some((server) => server.id === linked)) {
    permissionsId.value = linked
  }
  await finishSignIn(servers.value)
})
</script>
