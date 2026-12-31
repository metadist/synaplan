<template>
  <section ref="tab" class="space-y-4" data-testid="section-project-people">
    <div
      v-if="people.loaded.value && !alone"
      class="flex flex-wrap items-center justify-between gap-3"
    >
      <p class="min-w-0 flex-1 basis-64 text-sm txt-secondary">
        {{ $t(board.onIn(project) ? 'projects.people.intro' : 'projects.people.introFiles') }}
      </p>
      <button
        v-if="mayInvite"
        type="button"
        class="btn-primary flex-shrink-0 px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-invite"
        @click="inviting = true"
      >
        {{ $t('projects.people.invite') }}
      </button>
    </div>

    <div v-if="people.failed.value" class="flex flex-col items-start gap-3">
      <p class="text-sm text-red-600 dark:text-red-400" role="alert">
        {{ $t('projects.people.loadFailed') }}
      </p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-people-retry"
        @click="people.load()"
      >
        {{ $t('projects.people.retry') }}
      </button>
    </div>
    <div v-else-if="!people.loaded.value" class="space-y-2" role="status">
      <span class="sr-only">{{ $t('projects.people.loading') }}</span>
      <div
        v-for="row in 3"
        :key="row"
        class="h-14 animate-pulse rounded-xl surface-card motion-reduce:animate-none"
        aria-hidden="true"
      ></div>
    </div>
    <EmptyState
      v-else-if="alone"
      :title="$t('projects.people.onlyYou')"
      :hint="mayInvite ? $t('projects.people.onlyYouHint') : undefined"
      :icon="UserGroupIcon"
      :action-label="mayInvite ? $t('projects.people.invite') : undefined"
      :action-icon="UserPlusIcon"
      test-id="text-project-people-empty"
      action-test-id="btn-project-invite"
      @action="inviting = true"
    />
    <template v-else>
      <ul class="space-y-2" data-testid="list-project-people">
        <li
          v-for="member in people.members.value"
          :key="member.userId"
          :class="ROW"
          :data-testid="`item-project-person-${member.userId}`"
        >
          <span :class="BADGE" aria-hidden="true">{{ initial(member.name) }}</span>
          <div class="min-w-0 flex-1">
            <p class="break-words text-sm font-medium txt-primary">
              {{ member.isYou ? $t('projects.people.you', { name: member.name }) : member.name }}
            </p>
            <p class="break-words text-xs txt-secondary">{{ lineOf(member) }}</p>
          </div>
          <button
            v-if="mayInvite && member.invited"
            type="button"
            :class="REMOVE"
            :disabled="people.removing.value"
            :aria-label="$t('projects.people.removeLabel', { name: member.name })"
            data-testid="btn-project-person-remove"
            @click="people.removePerson(member).then(keepFocus)"
          >
            {{ $t('projects.people.remove') }}
          </button>
          <button
            v-else-if="member.isYou && !owns && member.groups.length === 0"
            type="button"
            :class="REMOVE"
            data-testid="btn-project-leave"
            @click="actions.leaveProject(project)"
          >
            {{ $t('projects.people.leave') }}
          </button>
          <p
            v-else-if="member.isYou && !owns"
            class="basis-full text-sm txt-secondary"
            data-testid="text-project-by-group"
          >
            {{ $t('projects.people.byGroup', { groups: groupNames(member.groups) }) }}
            <router-link to="/groups" class="txt-brand underline underline-offset-2">{{
              $t('projects.people.byGroupLink')
            }}</router-link>
          </p>
        </li>
      </ul>

      <div v-if="people.groups.value.length > 0" class="space-y-2">
        <h2 class="text-xs font-semibold uppercase tracking-wide txt-secondary">
          {{ $t('projects.people.groups') }}
        </h2>
        <p class="text-sm txt-secondary">{{ $t('projects.people.groupHint') }}</p>
        <ul class="space-y-2" data-testid="list-project-groups">
          <li
            v-for="group in people.groups.value"
            :key="group.id"
            :class="ROW"
            :data-testid="`item-project-group-${group.id}`"
          >
            <span :class="BADGE" aria-hidden="true"><UserGroupIcon class="h-5 w-5" /></span>
            <p class="min-w-0 flex-1 break-words text-sm font-medium txt-primary">
              {{ group.name }}
            </p>
            <button
              type="button"
              :class="REMOVE"
              :disabled="people.removing.value"
              :aria-label="$t('projects.people.removeLabel', { name: group.name })"
              data-testid="btn-project-group-remove"
              @click="people.removeGroup(group).then(keepFocus)"
            >
              {{ $t('projects.people.remove') }}
            </button>
          </li>
        </ul>
      </div>
    </template>

    <ShareDialog
      v-if="mayInvite"
      :is-open="inviting"
      kind="project"
      :resource-id="project.id"
      :resource-name="project.name"
      :owner-name="ownerName"
      :offers-chats="hasOwnChats"
      @close="closeInvite"
      @changed="people.changed()"
    />
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, toRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { UserGroupIcon, UserPlusIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import { isIamSharingEnabled } from '@/composables/useIamFeature'
import { useProjectActions } from '@/composables/useProjectActions'
import { useProjectPeople } from '@/composables/useProjectPeople'
import type { ProjectItem, ProjectMemberItem } from '@/services/api/projectsApi'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import { groupNames, ownsProject } from '@/utils/projectAccess'

/**
 * The People tab: who is in the project and through what. Its owner invites
 * and removes people and groups here; a member leaves here.
 */
const props = defineProps<{ project: ProjectItem }>()

const ROW =
  'flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2.5'
const BADGE =
  'inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-[var(--brand-alpha-light)] text-sm font-semibold txt-brand'
const REMOVE =
  'btn-secondary flex-shrink-0 min-h-9 px-3 py-1.5 text-sm font-medium disabled:opacity-50'

const { t } = useI18n()
const actions = useProjectActions()
const chats = useProjectChatsStore()
const board = useProjectBoardSwitch()

const inviting = ref(false)
const owns = computed(() => ownsProject(props.project))
const mayInvite = computed(() => owns.value && isIamSharingEnabled())
const people = useProjectPeople(toRef(props, 'project'), mayInvite)

/** Nobody else, and no group that somebody could come in through. */
const alone = computed(
  () =>
    people.loaded.value &&
    !people.failed.value &&
    people.members.value.length <= 1 &&
    people.groups.value.length === 0
)
const ownerName = computed(
  () => people.members.value.find((member) => member.role === 'owner')?.name ?? ''
)
const hasOwnChats = computed(() => chats.chatsOf(props.project.id).some((chat) => !chat.owner))

const tab = ref<HTMLElement | null>(null)

/** The button that had the focus is gone with its row: the keyboard stays in the tab. */
async function keepFocus(): Promise<void> {
  await nextTick()
  const active = document.activeElement
  // Whoever went on elsewhere meanwhile is left alone; a question on its way out does not count.
  if (active !== document.body && !active?.closest('[role="dialog"], [role="alertdialog"]')) return
  tab.value
    ?.querySelector<HTMLElement>('[data-testid="btn-project-invite"]')
    ?.focus({ preventScroll: true })
}

async function closeInvite(): Promise<void> {
  inviting.value = false
  await nextTick()
  await keepFocus()
}

function initial(name: string): string {
  return [...name.trim()][0]?.toLocaleUpperCase() ?? ''
}

function lineOf(member: ProjectMemberItem): string {
  const role = t(member.role === 'owner' ? 'projects.people.owner' : 'projects.people.member')
  if (member.groups.length === 0) return role
  return `${role} · ${t('projects.people.through', { groups: groupNames(member.groups) })}`
}
</script>
