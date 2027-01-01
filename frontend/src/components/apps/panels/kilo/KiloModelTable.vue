<template>
  <div class="overflow-x-auto" data-testid="table-coding-models">
    <table class="w-full text-sm text-left">
      <thead class="txt-secondary text-xs">
        <tr>
          <th scope="col" class="py-2 pr-4 font-medium">{{ $t('apps.kiloCode.columnModel') }}</th>
          <th scope="col" class="py-2 pr-4 font-medium text-right">
            {{ $t('apps.kiloCode.columnContext') }}
          </th>
          <th scope="col" class="py-2 pr-4 font-medium text-right">
            {{ $t('apps.kiloCode.columnWorking') }}
          </th>
          <th scope="col" class="py-2 font-medium text-right">
            {{ $t('apps.kiloCode.columnOutput') }}
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="model in shown"
          :key="model.id"
          class="border-t border-light-border/30 dark:border-dark-border/20"
          :data-testid="`row-coding-model-${model.id}`"
        >
          <th scope="row" class="py-2.5 pr-4 font-medium txt-primary">
            {{ model.name }}
            <span
              v-if="model.id === main"
              class="ml-1 px-2 py-0.5 rounded-full text-xs font-medium bg-[var(--brand-alpha-light)] text-[var(--brand)]"
              data-testid="badge-main-model"
            >
              {{ $t('apps.kiloCode.startsWith') }}
            </span>
            <span class="block font-normal text-xs txt-secondary break-all"
              >{{ model.provider }} · <span class="font-mono">{{ model.id }}</span></span
            >
          </th>
          <td class="py-2.5 pr-4 text-right txt-secondary tabular-nums">
            {{ count(model.contextWindow) }}
          </td>
          <td class="py-2.5 pr-4 text-right txt-secondary tabular-nums">
            {{ count(model.workingWindow) }}
          </td>
          <td class="py-2.5 text-right txt-secondary tabular-nums">{{ count(model.maxOutput) }}</td>
        </tr>
      </tbody>
    </table>
    <button
      v-if="ordered.length > shown.length"
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium mt-3"
      data-testid="btn-all-coding-models"
      @click="showAll = true"
    >
      {{ $t('apps.kiloCode.showAll', { count: ordered.length }) }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { CodingModel } from '@/services/api/codingClientApi'

const props = defineProps<{
  models: CodingModel[]
  /** Id of the model a new session starts with. */
  main: string | null
}>()

/** An install with every provider set up offers dozens of models. */
const FIRST = 8

const { locale } = useI18n()
const showAll = ref(false)

const ordered = computed(() => [
  ...props.models.filter((model) => model.id === props.main),
  ...props.models.filter((model) => model.id !== props.main),
])

const shown = computed(() => (showAll.value ? ordered.value : ordered.value.slice(0, FIRST)))

const count = (tokens: number): string => new Intl.NumberFormat(locale.value).format(tokens)
</script>
