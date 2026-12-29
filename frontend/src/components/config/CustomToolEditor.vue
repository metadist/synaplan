<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  customToolsApi,
  customToolFieldClass,
  type CustomTool,
} from '@/services/api/customToolsApi'
import CustomToolTryPanel from '@/components/config/CustomToolTryPanel.vue'
import { useNotification } from '@/composables/useNotification'

const props = defineProps<{
  tool: CustomTool | null
}>()

const emit = defineEmits<{
  close: []
  saved: []
}>()

const { t } = useI18n()
const { success, error: showError } = useNotification()
const fieldClass = customToolFieldClass
const saving = ref(false)

const name = ref(props.tool?.name ?? '')
const title = ref(props.tool?.title ?? '')
const description = ref(props.tool?.description ?? '')
const sideEffect = ref(props.tool?.sideEffect ?? 'write')
const method = ref(String(props.tool?.spec?.method ?? 'GET'))
const url = ref(String(props.tool?.spec?.url ?? ''))
// A tool without a body leaves the field empty. An empty object or list is no body either.
const bodyText = (stored: unknown): string => {
  if (typeof stored === 'string') {
    return stored
  }
  if (stored === undefined || stored === null) {
    return ''
  }
  if (typeof stored === 'object' && Object.keys(stored).length === 0) {
    return ''
  }
  return JSON.stringify(stored, null, 2)
}
const body = ref(bodyText(props.tool?.spec?.body))

const methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE']

const bodyError = computed(() => {
  if (body.value.trim() === '') {
    return ''
  }
  try {
    JSON.parse(body.value)
    return ''
  } catch {
    return t('customTools.bodyInvalid')
  }
})

const payload = computed(() => {
  let parsedBody: unknown
  if (body.value.trim() === '') {
    parsedBody = undefined
  } else {
    try {
      parsedBody = JSON.parse(body.value)
    } catch {
      parsedBody = body.value
    }
  }
  // The server replaces the whole stored request with the one it gets. This form
  // shows the method, the address and the body only, so everything else a tool
  // from the API or from a bundle carries (headers, query, the response mapping)
  // goes back as it was stored.
  const spec: Record<string, unknown> = {
    ...(props.tool?.spec ?? {}),
    method: method.value,
    url: url.value,
  }
  if (parsedBody === undefined) {
    delete spec.body
  } else {
    spec.body = parsedBody
  }
  return {
    name: name.value,
    title: title.value || name.value,
    description: description.value || null,
    sideEffect: sideEffect.value,
    spec,
  }
})

const save = async () => {
  if (bodyError.value) {
    return
  }
  saving.value = true
  try {
    if (props.tool) {
      await customToolsApi.update(props.tool.id, payload.value)
    } else {
      await customToolsApi.create(payload.value)
    }
    success(t('customTools.saved'))
    emit('saved')
  } catch (err) {
    showError(err instanceof Error ? err.message : t('customTools.saveFailed'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="surface-card p-4 space-y-3" data-testid="custom-tool-editor">
    <h3 class="font-semibold txt-primary">
      {{ tool ? $t('customTools.edit') : $t('customTools.add') }}
    </h3>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.name') }}
      <input v-model="name" :class="fieldClass" :disabled="!!tool" />
    </label>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.titleLabel') }}
      <input v-model="title" :class="fieldClass" />
    </label>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.description') }}
      <textarea v-model="description" rows="2" :class="fieldClass" />
    </label>
    <fieldset class="space-y-2">
      <legend class="text-sm txt-primary">{{ $t('customTools.class') }}</legend>
      <label class="flex items-center gap-2 text-sm txt-primary">
        <input v-model="sideEffect" type="radio" value="read" class="accent-[var(--brand)]" />
        {{ $t('customTools.classRead') }}
      </label>
      <label class="flex items-center gap-2 text-sm txt-primary">
        <input v-model="sideEffect" type="radio" value="write" class="accent-[var(--brand)]" />
        {{ $t('customTools.classWrite') }}
      </label>
      <label class="flex items-center gap-2 text-sm txt-primary">
        <input
          v-model="sideEffect"
          type="radio"
          value="destructive"
          class="accent-[var(--brand)]"
        />
        {{ $t('customTools.classDestructive') }}
      </label>
    </fieldset>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.method') }}
      <select v-model="method" :class="fieldClass" data-testid="custom-tool-method">
        <option v-for="item in methods" :key="item" :value="item">{{ item }}</option>
      </select>
    </label>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.url') }}
      <input
        v-model="url"
        :class="fieldClass"
        placeholder="https://api.example.com/tickets"
        data-testid="custom-tool-url"
      />
    </label>
    <label class="block text-sm txt-primary">
      {{ $t('customTools.body') }}
      <textarea
        v-model="body"
        rows="4"
        :class="fieldClass"
        placeholder="{}"
        data-testid="custom-tool-body"
      />
    </label>
    <p v-if="bodyError" class="text-sm text-red-600 dark:text-red-400">{{ bodyError }}</p>
    <CustomToolTryPanel v-if="tool" :tool="tool" />
    <div class="flex flex-wrap gap-2">
      <button
        type="button"
        class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        data-testid="btn-custom-tool-save"
        :disabled="saving || !!bodyError"
        @click="save"
      >
        {{ $t('customTools.save') }}
      </button>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        @click="emit('close')"
      >
        {{ $t('customTools.cancel') }}
      </button>
    </div>
  </div>
</template>
