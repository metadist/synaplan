import { computed, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { projectCalendarFeedApi, type CalendarFeed } from '@/services/api/projectCalendarFeedApi'

/** Asks before an address stops working. */
function useFeedQuestion(busy: Ref<boolean>) {
  const { t } = useI18n()
  const { confirm } = useDialog()
  /** The question lies on top and owns the keyboard. */
  const asking = ref(false)

  async function sure(what: 'renew' | 'off'): Promise<boolean> {
    if (busy.value) return false
    asking.value = true
    try {
      return await confirm({
        title: t(`projects.calendarFeed.${what}Title`),
        message: t(`projects.calendarFeed.${what}Message`),
        confirmText: t(`projects.calendarFeed.${what}`),
        danger: true,
      })
    } finally {
      asking.value = false
    }
  }

  return { asking, sure }
}

/**
 * The address a person's calendar reads a project from, for the dialog that
 * shows it. Read anew each time the dialog opens: it can be renewed or
 * switched off on another device.
 */
export function useProjectCalendarFeed(projectId: Ref<string>, open: Ref<boolean>) {
  const { t } = useI18n()
  const toasts = useNotification()

  const feed = ref<CalendarFeed | null>(null)
  const loading = ref(false)
  const failed = ref(false)
  const busy = ref(false)
  const { asking, sure } = useFeedQuestion(busy)
  /** Counts the times it was opened, so a late answer does not land in another project. */
  let turn = 0

  async function load(): Promise<void> {
    const mine = ++turn
    feed.value = null
    failed.value = false
    loading.value = true
    try {
      const found = await projectCalendarFeedApi.get(projectId.value)
      if (mine === turn) feed.value = found
    } catch {
      if (mine === turn) failed.value = true
    } finally {
      if (mine === turn) loading.value = false
    }
  }

  /** Whether it worked: the answer is on screen then. */
  async function change(
    act: (projectId: string) => Promise<CalendarFeed | null>,
    refused: string
  ): Promise<boolean> {
    if (busy.value) return false
    const mine = turn
    const id = projectId.value
    const before = feed.value
    busy.value = true
    try {
      const now = await act(id).catch(async (reason: unknown) => {
        const stored = await projectCalendarFeedApi.get(id)
        // The server did it and only its answer got lost: no dead address stays on screen.
        if (stored?.createdAt !== before?.createdAt || stored?.url !== before?.url) return stored
        throw reason
      })
      if (mine !== turn) return false
      feed.value = now
      return true
    } catch {
      toasts.error(t(refused))
      return false
    } finally {
      busy.value = false
    }
  }

  const create = () => change(projectCalendarFeedApi.create, 'projects.calendarFeed.createFailed')

  async function renew(): Promise<boolean> {
    if (!(await sure('renew'))) return false
    const done = await change(projectCalendarFeedApi.renew, 'projects.calendarFeed.renewFailed')
    if (done) toasts.success(t('projects.calendarFeed.renewed'))
    return done
  }

  async function switchOff(): Promise<boolean> {
    if (!(await sure('off'))) return false
    const done = await change(projectCalendarFeedApi.remove, 'projects.calendarFeed.offFailed')
    if (done) toasts.success(t('projects.calendarFeed.isOff'))
    return done
  }

  watch(
    [open, projectId],
    ([isOpen]) => {
      if (isOpen) void load()
      else {
        turn++
        feed.value = null
      }
    },
    { immediate: true }
  )

  return {
    feed,
    loading,
    failed,
    busy,
    asking,
    /** The same address, for the program of this device that takes calendars. */
    appUrl: computed(() => feed.value?.url?.replace(/^https?:/, 'webcal:') ?? null),
    load,
    create,
    renew,
    switchOff,
  }
}
