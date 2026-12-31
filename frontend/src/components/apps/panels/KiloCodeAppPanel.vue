<template>
  <div class="space-y-6" data-testid="panel-app-kilo-code">
    <div v-if="loading" class="txt-secondary text-sm py-8 text-center" role="status">
      {{ $t('common.loading') }}
    </div>

    <div
      v-else-if="!setup"
      class="surface-card p-6 flex flex-wrap items-center justify-between gap-3"
      data-testid="section-kilo-load-error"
    >
      <p class="text-sm txt-secondary">{{ $t('apps.kiloCode.loadFailed') }}</p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-kilo-retry"
        @click="load"
      >
        {{ $t('common.retry') }}
      </button>
    </div>

    <div v-else-if="!main" class="surface-card p-6" data-testid="section-kilo-no-model">
      <p class="text-sm txt-primary">{{ $t('apps.kiloCode.noModel') }}</p>
      <RouterLink
        v-if="authStore.isAdmin"
        to="/admin/setup"
        class="btn-primary px-4 py-2.5 text-sm font-medium inline-flex mt-4"
        data-testid="link-kilo-add-model"
      >
        {{ $t('apps.kiloCode.noModelAdmin') }}
      </RouterLink>
    </div>

    <template v-else>
      <div v-if="!authStore.isPro" class="alert-warning" data-testid="notice-kilo-plan">
        <p class="alert-warning-text text-sm font-normal">
          {{ $t('apps.kiloCode.login.planTitle') }}.
          <RouterLink
            to="/subscription"
            class="underline font-medium"
            data-testid="link-kilo-plans"
            >{{ $t('apps.kiloCode.login.seePlans') }}</RouterLink
          >
        </p>
      </div>

      <ol class="space-y-6" data-testid="section-kilo-steps">
        <li class="surface-card p-6">
          <StepHeading :number="1" :title="$t('apps.kiloCode.installTitle')" />
          <p class="text-sm txt-secondary mb-4">{{ $t('apps.kiloCode.installHint') }}</p>
          <CommandLine id="kilo-install" text="npm install -g @kilocode/cli" />
        </li>
        <li class="surface-card p-6">
          <StepHeading :number="2" :title="$t('apps.kiloCode.connectTitle')" />
          <p class="text-sm txt-secondary mb-4">{{ $t('apps.kiloCode.connectHint') }}</p>
          <CommandLine id="kilo-connect" :text="setup.command" />
        </li>
        <li class="surface-card p-6">
          <StepHeading :number="3" :title="$t('apps.kiloCode.startTitle')" />
          <p class="text-sm txt-secondary mb-4">
            {{ $t('apps.kiloCode.startHint', { model: main.name }) }}
          </p>
          <CommandLine id="kilo-start" text="kilo" />
        </li>
      </ol>

      <section class="surface-card p-6" data-testid="section-kilo-editor">
        <h3 class="text-lg font-semibold txt-primary mb-2">
          {{ $t('apps.kiloCode.editorTitle') }}
        </h3>
        <p class="text-sm txt-secondary">{{ $t('apps.kiloCode.editorHint') }}</p>
        <details class="mt-4" data-testid="section-kilo-manual">
          <summary class="cursor-pointer text-sm font-medium txt-primary">
            {{ $t('apps.kiloCode.manualTitle') }}
          </summary>
          <p class="text-sm txt-secondary mt-2 mb-4">
            <i18n-t keypath="apps.kiloCode.manualHint" tag="span">
              <template #keys>
                <RouterLink
                  to="/apps/api"
                  class="text-[var(--brand)] hover:underline font-medium"
                  data-testid="link-kilo-api-keys"
                  >{{ $t('apps.items.api.name') }}</RouterLink
                >
              </template>
            </i18n-t>
          </p>
          <div class="space-y-3">
            <CommandLine
              v-for="field in manual"
              :id="`kilo-${field.id}`"
              :key="field.id"
              :label="$t(`apps.kiloCode.${field.id}`)"
              :text="field.value"
            />
          </div>
        </details>
      </section>

      <section class="surface-card p-6" data-testid="section-kilo-models">
        <h3 class="text-lg font-semibold txt-primary mb-2">
          {{ $t('apps.kiloCode.modelsTitle') }}
        </h3>
        <p class="text-sm txt-secondary mb-4">{{ $t('apps.kiloCode.modelsHint') }}</p>
        <KiloModelTable :models="setup.models" :main="setup.model" />
        <p v-if="sideJobs" class="text-sm txt-secondary mt-4" data-testid="text-kilo-side-jobs">
          {{ $t('apps.kiloCode.sideJobs', { model: sideJobs.name, provider: sideJobs.provider }) }}
        </p>
        <a
          :href="GUIDE_URL"
          target="_blank"
          rel="noopener noreferrer"
          class="inline-flex items-center gap-1.5 mt-4 text-sm font-medium text-[var(--brand)] hover:underline"
          data-testid="link-kilo-guide"
        >
          {{ $t('apps.kiloCode.guide') }}
          <ArrowTopRightOnSquareIcon class="w-4 h-4" aria-hidden="true" />
        </a>
      </section>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline'
import CommandLine from '@/components/common/CommandLine.vue'
import StepHeading from '@/components/common/StepHeading.vue'
import KiloModelTable from '@/components/apps/panels/kilo/KiloModelTable.vue'
import { codingClientApi, type CodingClientSetup } from '@/services/api/codingClientApi'
import { useAuthStore } from '@/stores/auth'

const GUIDE_URL = 'https://docs.synaplan.com/kilo-code'

const authStore = useAuthStore()

const loading = ref(true)
const setup = ref<CodingClientSetup | null>(null)

const main = computed(
  () => setup.value?.models.find((model) => model.id === setup.value?.model) ?? null
)
/** The client keeps this one for side jobs when the person chooses another model. */
const sideJobs = computed(
  () => setup.value?.models.find((model) => model.id === setup.value?.sideJobModel) ?? null
)
/** What the "Custom provider" form of the editor extension asks for. */
const manual = computed(() => [
  { id: 'fieldBaseUrl', value: setup.value?.apiBaseUrl ?? '' },
  { id: 'fieldModel', value: main.value?.id ?? '' },
  { id: 'fieldContext', value: String(main.value?.workingWindow ?? '') },
  { id: 'fieldOutput', value: String(main.value?.maxOutput ?? '') },
])

async function load(): Promise<void> {
  loading.value = true
  try {
    setup.value = await codingClientApi.setup()
  } catch {
    setup.value = null
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>
