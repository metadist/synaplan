<template>
  <select
    :value="currency"
    :disabled="saving"
    :aria-label="$t('projects.overview.currency')"
    :title="$t('projects.overview.currency')"
    class="max-w-[14rem] px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50"
    data-testid="select-project-currency"
    @change="pick"
  >
    <optgroup :label="$t('projects.overview.currencyCommon')">
      <option v-for="option in options.common" :key="option.code" :value="option.code">
        {{ option.label }}
      </option>
    </optgroup>
    <optgroup :label="$t('projects.overview.currencyOthers')">
      <option v-for="option in options.others" :key="option.code" :value="option.code">
        {{ option.label }}
      </option>
    </optgroup>
  </select>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { useProjectsStore } from '@/stores/projects'
import { currencyOptions } from '@/utils/projectCurrencies'

/**
 * The currency of a project's costs. A project gets it from the first cost
 * that names one; here the person sets another, from every currency the
 * server takes. Nothing is converted: the amounts stay, and a cost that
 * names its own currency keeps that one. Picking the earlier currency again
 * takes the change back.
 */
const props = defineProps<{
  projectId: string
  /** The ISO 4217 code the costs are shown in now. */
  currency: string
}>()

const { t, locale } = useI18n()
const notify = useNotification()
const projects = useProjectsStore()

const saving = ref(false)
const options = computed(() => currencyOptions(props.currency, locale.value))

async function pick(event: Event): Promise<void> {
  const select = event.target as HTMLSelectElement
  const code = select.value
  if (code === props.currency || saving.value) return
  saving.value = true
  try {
    await projects.update(props.projectId, { currency: code })
  } catch {
    notify.error(t('projects.overview.currencyFailed'))
    // The costs still read in the currency before: the select says so again.
    select.value = props.currency
  } finally {
    saving.value = false
  }
}
</script>
