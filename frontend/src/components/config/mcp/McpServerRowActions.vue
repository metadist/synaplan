<template>
  <div class="flex items-center gap-2">
    <button
      v-if="server.auth_mode === 'oauth' && oauthEnabled"
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :disabled="connecting"
      :data-testid="`btn-mcp-oauth-${server.id}`"
      @click="emit('connect')"
    >
      {{
        connecting
          ? $t('mcpServers.connecting')
          : server.oauth_status === 'not_connected' || !server.oauth_status
            ? $t('mcpServers.connect')
            : $t('mcpServers.reconnect')
      }}
    </button>
    <button
      v-if="server.auth_mode === 'oauth' && hasMcpOAuthTokens(server)"
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :disabled="disconnecting"
      :data-testid="`btn-mcp-oauth-disconnect-${server.id}`"
      @click="emit('disconnect')"
    >
      {{ disconnecting ? $t('mcpServers.disconnecting') : $t('mcpServers.disconnect') }}
    </button>
    <button
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :disabled="testing"
      :data-testid="`btn-mcp-test-${server.id}`"
      @click="emit('test')"
    >
      {{ testing ? $t('mcpServers.testing') : $t('mcpServers.test') }}
    </button>
    <button
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :aria-expanded="permissionsOpen"
      :data-testid="`btn-mcp-permissions-${server.id}`"
      @click="emit('permissions')"
    >
      {{ permissionsOpen ? $t('mcpServers.permissions.hide') : $t('mcpServers.permissions.open') }}
    </button>
    <button
      v-if="builtIn"
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :disabled="toggling"
      :data-testid="`btn-mcp-toggle-${server.id}`"
      @click="emit('toggle')"
    >
      {{ server.enabled ? $t('mcpServers.turnOff') : $t('mcpServers.turnOn') }}
    </button>
    <button
      v-if="!builtIn"
      type="button"
      class="text-sm text-[var(--brand)] hover:underline"
      :data-testid="`btn-mcp-edit-${server.id}`"
      @click="emit('edit')"
    >
      {{ $t('common.edit') }}
    </button>
    <button
      v-if="!builtIn"
      type="button"
      class="text-sm text-red-500 hover:underline"
      :data-testid="`btn-mcp-delete-${server.id}`"
      @click="emit('remove')"
    >
      {{ $t('common.delete') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { McpServer } from '@/services/api/mcpServersApi'
import { hasMcpOAuthTokens, isBuiltInMcpServer } from './mcpServerKind'

const props = defineProps<{
  server: McpServer
  oauthEnabled: boolean
  connecting: boolean
  disconnecting: boolean
  testing: boolean
  toggling: boolean
  permissionsOpen: boolean
}>()

const emit = defineEmits<{
  connect: []
  disconnect: []
  test: []
  permissions: []
  toggle: []
  edit: []
  remove: []
}>()

const builtIn = computed(() => isBuiltInMcpServer(props.server))
</script>
