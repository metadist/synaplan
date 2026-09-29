<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { TrashIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import ProviderHelpHint from '@/components/admin/ProviderHelpHint.vue'
import type { ConfigFieldSchema, ConfigValue } from '@/services/api/adminConfigApi'
import { useProviderCatalogStore } from '@/stores/providerCatalog'

const { t, te } = useI18n()
const route = useRoute()

interface Props {
  fieldKey: string
  schema: ConfigFieldSchema
  value: ConfigValue
  disabled?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  disabled: false,
})

const emit = defineEmits<{
  (e: 'update', key: string, value: string): void
}>()

// Local state
const localValue = ref(props.value.isMasked ? '' : props.value.value)
const showPassword = ref(false)
const isDirty = ref(false)

// Watch for external value changes
watch(
  () => props.value,
  (newVal) => {
    if (!isDirty.value) {
      localValue.value = newVal.isMasked ? '' : newVal.value
    }
  }
)

// Input type based on schema
const inputType = computed(() => {
  if (props.schema.type === 'password' && !showPassword.value) {
    return 'password'
  }
  if (props.schema.type === 'number') {
    return 'number'
  }
  if (props.schema.type === 'email') {
    return 'email'
  }
  if (props.schema.type === 'url') {
    return 'url'
  }
  return 'text'
})

/**
 * An example value beats repeating the description inside the input: the
 * description is already shown above the field, and "what does a valid value
 * look like?" is the question an admin actually has. Fields without an example
 * keep the previous behaviour.
 */
const descriptionKey = computed(() => `admin.config.fields.${props.fieldKey}`)

const description = computed(() =>
  te(descriptionKey.value) ? t(descriptionKey.value) : props.schema.description
)

/**
 * Feature switches are stored as FEATURE_* env names. People already have a
 * short name for each one under group policies; use that as the heading and
 * keep the env name beside it so an admin can still match a pin.
 */
const featureTitle = computed(() => {
  if (!props.fieldKey.startsWith('FEATURE_')) return ''
  const key = `people.policies.feature.${props.fieldKey.slice('FEATURE_'.length)}`
  return te(key) ? t(key) : ''
})

const placeholder = computed(() => {
  if (props.value.isMasked && !isDirty.value && props.value.isSet) {
    return '••••••••'
  }
  return props.schema.placeholder || description.value
})

function optionLabel(opt: string): string {
  const key = `admin.config.fieldOptions.${props.fieldKey}.${opt}`
  return te(key) ? t(key) : opt
}

// Handle input change
function handleInput(event: Event) {
  const target = event.target as HTMLInputElement | HTMLSelectElement
  localValue.value = target.value
  isDirty.value = true
}

// Handle boolean toggle
function handleToggle() {
  const newValue = localValue.value === 'true' ? 'false' : 'true'
  localValue.value = newValue
  emit('update', props.fieldKey, newValue)
}

// Save changes. An emptied field that already had a value is a clear.
function saveChanges() {
  if (!isDirty.value) return
  if (localValue.value === '' && !props.value.isSet) return
  emit('update', props.fieldKey, localValue.value)
  isDirty.value = false
}

function clearValue() {
  isDirty.value = false
  emit('update', props.fieldKey, '')
}

// Reset to original
function resetValue() {
  localValue.value = props.value.isMasked ? '' : props.value.value
  isDirty.value = false
}

// Status indicator
const statusIcon = computed(() => {
  if (props.value.isSet) {
    return props.schema.sensitive ? 'mdi:lock-check' : 'mdi:check-circle'
  }
  return 'mdi:circle-outline'
})

const statusColor = computed(() => {
  if (props.value.isSet) {
    return 'text-[var(--status-success)]'
  }
  return 'txt-secondary'
})

/** Cloud provider keys (source=database) — DB value overrides any matching .env entry. */
const showDbOverrideHint = computed(
  () =>
    props.schema.source === 'database' &&
    props.schema.type === 'password' &&
    props.value.isSet &&
    !isDirty.value
)

/**
 * The reverse case of showDbOverrideHint: a stored value that an environment
 * variable pins. Without this the toggle moves and nothing happens.
 */
const isPinnedByEnv = computed(() => props.value.envOverride === true)

/**
 * Booleans and selects always have a value. Every other field can be emptied:
 * an empty save deletes the stored row and the default applies again.
 */
const canClear = computed(
  () =>
    props.schema.type !== 'boolean' &&
    props.schema.type !== 'select' &&
    props.value.isSet &&
    !props.disabled &&
    !isPinnedByEnv.value
)

/**
 * What the instance actually does, which is what the toggle has to show while an
 * environment variable pins the field. The stored row usually still holds the
 * shipped default, so rendering `localValue` here would put an "Enabled" switch
 * directly above a hint reading "Currently: Disabled".
 */
const displayedValue = computed(() =>
  isPinnedByEnv.value ? (props.value.effectiveValue ?? localValue.value) : localValue.value
)

const effectiveValueLabel = computed(() => {
  if (props.schema.type === 'select') {
    return optionLabel(props.value.effectiveValue ?? localValue.value)
  }
  if (props.schema.type === 'boolean') {
    return props.value.effectiveValue === 'true' ? t('common.enabled') : t('common.disabled')
  }
  return props.value.effectiveValue ?? localValue.value
})

/** FEATURE_* and access flags are named after their field; CONFIG_* pins carry their own name. */
const envVarName = computed(() => props.value.envVar ?? props.fieldKey)

const providerCatalog = useProviderCatalogStore()
providerCatalog.ensureLoaded()
const helpMeta = computed(() => providerCatalog.helpForField(props.fieldKey))

/** `?highlight=KEY` from a search result rings the field it points at. */
const isHighlighted = computed(() => route.query.highlight === props.fieldKey)
</script>

<template>
  <!--
    A field with another editor (managedBy: instance provider keys live under
    AI infrastructure › Providers & keys) is never rendered as an input here —
    the parent shows ManagedKeysStatusCard instead. This guard keeps that
    true for any caller.
  -->
  <div
    v-if="!schema.managedBy"
    :data-config-field="fieldKey"
    :class="[
      'config-field',
      isHighlighted &&
        'rounded-lg ring-2 ring-[var(--brand)] ring-offset-4 ring-offset-transparent',
    ]"
    :data-testid="isHighlighted ? 'config-field-highlighted' : undefined"
  >
    <div class="flex items-center justify-between mb-1.5">
      <div class="flex items-center gap-1.5 min-w-0">
        <label
          :for="fieldKey"
          class="flex items-center gap-2 text-sm font-medium txt-primary min-w-0"
        >
          <span v-if="featureTitle" class="truncate" data-testid="config-field-title">{{
            featureTitle
          }}</span>
          <code class="text-xs bg-black/5 dark:bg-white/5 px-1.5 py-0.5 rounded shrink-0">{{
            fieldKey
          }}</code>
          <Icon
            :icon="statusIcon"
            :class="['w-4 h-4 shrink-0', statusColor]"
            :title="value.isSet ? $t('admin.config.valueSet') : $t('admin.config.valueEmpty')"
          />
        </label>
        <ProviderHelpHint
          v-if="helpMeta"
          :help-id="helpMeta.id"
          :url="helpMeta.url"
          :is-download="helpMeta.isDownload"
        />
      </div>
      <span v-if="isDirty" class="text-xs text-[var(--status-warning)]">
        {{ $t('admin.config.unsaved') }}
      </span>
    </div>

    <p class="text-xs txt-secondary mb-2">{{ description }}</p>

    <!-- Boolean Toggle -->
    <div v-if="schema.type === 'boolean'" class="flex items-center gap-3">
      <!--
        The track colour lives on an inner element on purpose: the V2 design
        sets a flat background on every `[role="switch"]`, which would beat a
        utility class on the button itself and make on and off look identical.
      -->
      <button
        :id="fieldKey"
        type="button"
        :disabled="disabled || isPinnedByEnv"
        :class="[
          'relative inline-flex h-6 w-11 flex-shrink-0 items-center cursor-pointer rounded-full bg-transparent focus:outline-none focus:ring-2 focus:ring-[var(--brand)] focus:ring-offset-2',
          (disabled || isPinnedByEnv) && 'opacity-50 cursor-not-allowed',
        ]"
        role="switch"
        :aria-checked="displayedValue === 'true'"
        @click="handleToggle"
      >
        <span
          :class="[
            'pointer-events-none absolute inset-0 rounded-full transition-colors duration-200 ease-in-out',
            displayedValue === 'true' ? 'bg-[var(--brand)]' : 'bg-[var(--status-neutral)]',
          ]"
        />
        <span
          :class="[
            'pointer-events-none relative inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out',
            displayedValue === 'true' ? 'translate-x-5' : 'translate-x-0.5',
          ]"
        />
      </button>
      <span class="text-sm txt-secondary">
        {{ displayedValue === 'true' ? $t('common.enabled') : $t('common.disabled') }}
      </span>
    </div>

    <!-- Select Dropdown -->
    <div v-else-if="schema.type === 'select' && schema.options" class="flex gap-2">
      <select
        :id="fieldKey"
        :value="displayedValue"
        :disabled="disabled || isPinnedByEnv"
        :class="[
          'flex-1 px-3 py-2 rounded-xl bg-chat border border-light-border/30 dark:border-dark-border/20 txt-primary focus:ring-2 focus:ring-[var(--brand)] focus:outline-none disabled:opacity-50 disabled:cursor-not-allowed',
        ]"
        @change="handleInput"
      >
        <option v-for="opt in schema.options" :key="opt" :value="opt">
          {{ optionLabel(opt) }}
        </option>
      </select>
      <button
        v-if="isDirty"
        type="button"
        class="btn-primary inline-flex items-center px-4 py-2 min-h-10 rounded-xl"
        @click="saveChanges"
      >
        {{ $t('common.save') }}
      </button>
    </div>

    <!-- Text/Password/URL/Email/Number Input -->
    <!--
      A settings page full of password inputs looks like a sign-in form to the
      browser's password manager: it fills the saved account password into the
      first secret field (and the e-mail into the text field before it), and
      handleInput would then offer that password for saving as, say, a WhatsApp
      token. `new-password` is the one value Chrome honours for "do not fill a
      saved credential here"; `off` covers the other types and Firefox/Safari.
    -->
    <div v-else class="flex gap-2">
      <div class="relative flex-1">
        <input
          :id="fieldKey"
          :type="inputType"
          :value="displayedValue"
          :placeholder="placeholder"
          :disabled="disabled || isPinnedByEnv"
          :autocomplete="schema.type === 'password' ? 'new-password' : 'off'"
          data-1p-ignore
          data-lpignore="true"
          data-bwignore
          :class="[
            'w-full px-3 py-2 rounded-xl bg-chat border border-light-border/30 dark:border-dark-border/20 txt-primary focus:ring-2 focus:ring-[var(--brand)] focus:outline-none',
            schema.type === 'password' && 'pr-10',
            (disabled || isPinnedByEnv) && 'opacity-50 cursor-not-allowed',
          ]"
          @input="handleInput"
          @keyup.enter="saveChanges"
        />
        <!-- Password toggle -->
        <button
          v-if="schema.type === 'password'"
          type="button"
          class="absolute right-2 top-1/2 -translate-y-1/2 p-1 txt-secondary hover:txt-primary"
          :aria-label="showPassword ? $t('auth.hidePassword') : $t('auth.showPassword')"
          @click="showPassword = !showPassword"
        >
          <Icon :icon="showPassword ? 'mdi:eye-off' : 'mdi:eye'" class="w-5 h-5" />
        </button>
      </div>

      <!-- Action buttons -->
      <button
        v-if="canClear"
        type="button"
        class="btn-secondary inline-flex items-center gap-1.5 px-3 py-2 min-h-10 rounded-xl font-medium"
        :title="$t('admin.config.clearHint')"
        data-testid="config-field-clear"
        @click="clearValue"
      >
        <TrashIcon class="w-5 h-5" />
        {{ $t('admin.config.clear') }}
      </button>
      <button
        v-if="isDirty"
        type="button"
        class="btn-secondary inline-flex items-center justify-center px-3 py-2 min-h-10 rounded-xl"
        :title="$t('common.reset')"
        @click="resetValue"
      >
        <Icon icon="mdi:undo" class="w-5 h-5" />
      </button>
      <button
        v-if="isDirty"
        type="button"
        class="btn-primary inline-flex items-center px-4 py-2 min-h-10 rounded-xl"
        @click="saveChanges"
      >
        {{ $t('common.save') }}
      </button>
    </div>

    <p
      v-if="showDbOverrideHint"
      class="text-xs txt-secondary mt-1.5"
      data-testid="config-field-db-override-hint"
    >
      {{ $t('admin.config.dbOverridesEnv') }}
    </p>

    <p
      v-if="isPinnedByEnv"
      class="text-xs text-[var(--status-warning-text)] mt-1.5"
      data-testid="config-field-env-override-hint"
    >
      {{
        $t('admin.config.envOverridesDb', {
          key: envVarName,
          value: effectiveValueLabel,
        })
      }}
    </p>
  </div>
</template>

<style scoped>
.config-field {
  padding: 1rem;
  background: var(--bg-chat);
  border-radius: 0.5rem;
  border: 1px solid var(--light-border-30, rgba(0, 0, 0, 0.1));
}

:root.dark .config-field {
  border-color: var(--dark-border-20, rgba(255, 255, 255, 0.06));
}
</style>
