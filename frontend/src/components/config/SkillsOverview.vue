<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline'
import PageHeader from '@/components/PageHeader.vue'
import { useNotification } from '@/composables/useNotification'
import { skillsApi, type Skill, type SkillChoice } from '@/services/api/skillsApi'

/** Public source repository of the desktop app, which runs skills on the person's own computer. */
const DESKTOP_REPO_URL = 'https://github.com/metadist/synaplan-desktop'

const { t, te } = useI18n()
const { success, error: showError } = useNotification()

const skills = ref<Skill[]>([])
const approvalsEnabled = ref(true)
const loading = ref(true)
const failed = ref(false)
const saving = ref<string | null>(null)

const deciding = computed(() => skills.value.filter((skill) => skill.choice !== null))
const others = computed(() => skills.value.filter((skill) => skill.choice === null))

function nameOf(skill: Skill): string {
  const key = `config.skills.name.${skill.skill}`
  return te(key) ? t(key) : skill.skill
}

function descriptionOf(skill: Skill): string {
  const key = `config.skills.description.${skill.skill}`
  return te(key) ? t(key) : ''
}

/**
 * The choice a row shows as the one that holds. None while an "Always allow"
 * from an earlier approval still runs the skill in chats: the stored "ask" is
 * not what happens there, and picking a choice is what settles it.
 */
function shownChoice(skill: Skill): SkillChoice | null {
  return skill.alwaysInChats ? null : skill.choice
}

function stateOf(skill: Skill): string {
  if (skill.lockedBy) {
    return t(`config.skills.lockedBy.${skill.lockedBy}`, {
      choice: t(`config.skills.choice.${skill.choice}`),
    })
  }
  return skill.alwaysInChats
    ? t('config.skills.alwaysInChats')
    : t(`config.skills.choiceHint.${skill.choice}`)
}

function apply(overview: Awaited<ReturnType<typeof skillsApi.list>>): void {
  skills.value = overview.skills
  approvalsEnabled.value = overview.approvalsEnabled
}

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    apply(await skillsApi.list())
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}

async function choose(skill: Skill, choice: SkillChoice): Promise<void> {
  if (shownChoice(skill) === choice || saving.value !== null) return
  saving.value = skill.skill
  try {
    apply(await skillsApi.choose(skill.skill, choice))
    success(
      t('config.skills.saved', {
        skill: nameOf(skill),
        choice: t(`config.skills.choice.${choice}`),
      })
    )
  } catch {
    showError(t('config.skills.saveFailed'))
  } finally {
    saving.value = null
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-6" data-testid="page-skills">
    <PageHeader
      :title="$t('config.skills.title')"
      :subtitle="$t('config.skills.subtitle')"
      icon="heroicons:bolt"
    />

    <p v-if="loading" class="txt-secondary text-sm" data-testid="skills-loading">
      {{ $t('config.skills.loading') }}
    </p>

    <div v-else-if="failed" class="surface-card p-6 space-y-4" data-testid="skills-failed">
      <p class="text-sm text-red-600 dark:text-red-400">{{ $t('config.skills.loadFailed') }}</p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-skills-retry"
        @click="load"
      >
        {{ $t('config.skills.retry') }}
      </button>
    </div>

    <template v-else>
      <section
        v-if="deciding.length > 0"
        class="surface-card p-6 space-y-4"
        data-testid="section-skills-deciding"
      >
        <h2 class="type-section txt-primary">{{ $t('config.skills.deciding.title') }}</h2>
        <p class="txt-secondary text-sm">{{ $t('config.skills.deciding.description') }}</p>
        <p
          v-if="!approvalsEnabled"
          class="txt-secondary text-sm"
          data-testid="skills-approvals-off"
        >
          {{ $t('config.skills.approvalsOff') }}
        </p>

        <ul class="divide-y divide-light-border/30 dark:divide-dark-border/20">
          <li
            v-for="skill in deciding"
            :key="skill.skill"
            class="py-4 flex flex-wrap items-center justify-between gap-3"
            :data-testid="`skill-row-${skill.skill}`"
          >
            <div class="min-w-0 flex-1 basis-64">
              <h3 class="type-card txt-primary break-words">{{ nameOf(skill) }}</h3>
              <p class="txt-secondary text-sm break-words">{{ descriptionOf(skill) }}</p>
              <p
                class="txt-secondary text-sm break-words"
                :data-testid="`skill-state-${skill.skill}`"
              >
                {{ stateOf(skill) }}
              </p>
            </div>
            <div
              v-if="skill.choices.length > 0"
              class="flex flex-wrap gap-2"
              role="group"
              :aria-label="$t('config.skills.choiceFor', { skill: nameOf(skill) })"
            >
              <button
                v-for="choice in skill.choices"
                :key="choice"
                type="button"
                class="px-4 py-2.5 text-sm font-medium"
                :class="shownChoice(skill) === choice ? 'btn-primary' : 'btn-secondary'"
                :aria-pressed="shownChoice(skill) === choice"
                :disabled="saving !== null"
                :data-testid="`btn-skill-${skill.skill}-${choice}`"
                @click="choose(skill, choice)"
              >
                {{ $t(`config.skills.choice.${choice}`) }}
              </button>
            </div>
          </li>
        </ul>
      </section>

      <section
        v-if="others.length > 0"
        class="surface-card p-6 space-y-4"
        data-testid="section-skills-others"
      >
        <h2 class="type-section txt-primary">{{ $t('config.skills.others.title') }}</h2>
        <p class="txt-secondary text-sm">{{ $t('config.skills.others.description') }}</p>
        <ul class="grid gap-x-6 gap-y-4 sm:grid-cols-2">
          <li v-for="skill in others" :key="skill.skill" :data-testid="`skill-row-${skill.skill}`">
            <h3 class="type-card txt-primary break-words">{{ nameOf(skill) }}</h3>
            <p class="txt-secondary text-sm break-words">{{ descriptionOf(skill) }}</p>
          </li>
        </ul>
      </section>

      <section class="surface-card p-6 space-y-4" data-testid="section-skills-desktop">
        <h2 class="type-section txt-primary">{{ $t('config.skills.desktop.title') }}</h2>
        <p class="txt-secondary text-sm">{{ $t('config.skills.desktop.description') }}</p>
        <a
          :href="DESKTOP_REPO_URL"
          target="_blank"
          rel="noopener noreferrer"
          class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2"
          data-testid="link-skills-desktop-repo"
        >
          {{ $t('config.skills.desktop.link') }}
          <ArrowTopRightOnSquareIcon class="w-4 h-4" aria-hidden="true" />
        </a>
      </section>
    </template>
  </div>
</template>
