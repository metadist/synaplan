/**
 * Research limits stay editable while they are typed. Each value is stored
 * when the field is left. The save row stays in the page: a bar that appears
 * over the fields jumps away again while a half-typed number still matches
 * what is stored.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import type { ResearchAdmin } from '@/services/api/researchAdminApi'
import {
  BUDGET_FIELDS,
  DEPTHS,
  FIELD_CLASS,
  LIMIT_FIELDS,
  editable,
  type BudgetKey,
  type Depth,
  type LimitKey,
} from './researchAdminFields'
import {
  adoptResearchSwitch,
  commitResearchBudget,
  commitResearchLimit,
  discardResearchEdits,
  leaveField,
  loadResearchAdmin,
  saveResearchForm,
  setResearchEnabled,
  type ResearchAdminContext,
} from './researchAdminSave'

function createResearchAdminContext(): ResearchAdminContext {
  const { t } = useI18n()
  const { success: notifySaved, error: notifyFailed } = useNotification()
  const form = ref<ResearchAdmin | null>(null)
  const stored = ref<ResearchAdmin | null>(null)
  const dirty = computed(() => editable(form.value) !== editable(stored.value))
  return {
    t,
    notifySaved,
    notifyFailed,
    form,
    stored,
    dirty,
    saving: ref(false),
    savedNote: ref(false),
    errorText: ref(''),
    errorField: ref(''),
    errorPlace: ref(''),
    loading: ref(true),
    loadFailed: ref(false),
    switching: ref(false),
    latest: new Map(),
    queue: { working: false, tail: Promise.resolve() },
  }
}

export function useResearchAdminForm() {
  const ctx = createResearchAdminContext()
  const justSaved = computed(() => ctx.savedNote.value && !ctx.dirty.value && !ctx.saving.value)
  const saveStatus = computed(() => {
    if (ctx.saving.value) return ctx.t('unsavedChanges.saving')
    if (ctx.errorPlace.value === 'save') return ''
    if (justSaved.value) return ctx.t('adminSetup.research.saved')
    if (ctx.dirty.value) return ctx.t('adminSetup.research.saveHint')
    return ''
  })
  watch(ctx.dirty, (isDirty) => {
    if (isDirty) ctx.savedNote.value = false
  })
  onMounted(() => {
    void loadResearchAdmin(ctx)
  })
  return {
    FIELD_CLASS,
    DEPTHS,
    BUDGET_FIELDS,
    LIMIT_FIELDS,
    loading: ctx.loading,
    loadFailed: ctx.loadFailed,
    load: () => loadResearchAdmin(ctx),
    form: ctx.form,
    stored: ctx.stored,
    switching: ctx.switching,
    setEnabled: (enabled: boolean) => setResearchEnabled(ctx, enabled),
    commitBudget: (depth: Depth, key: BudgetKey) => commitResearchBudget(ctx, depth, key),
    commitLimit: (key: LimitKey) => commitResearchLimit(ctx, key),
    leaveField,
    errorPlace: ctx.errorPlace,
    errorText: ctx.errorText,
    saveStatus,
    justSaved,
    dirty: ctx.dirty,
    saving: ctx.saving,
    discard: () => discardResearchEdits(ctx),
    save: () => saveResearchForm(ctx),
    adoptSwitch: (next: ResearchAdmin) => adoptResearchSwitch(ctx, next),
  }
}
