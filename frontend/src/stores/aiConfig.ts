import { defineStore } from 'pinia'
import { ref } from 'vue'
import { configApi, ModelsResponse, type LockedChatModel } from '@/services/api/configApi'
import { createModelListRequests, onSignedInAccountChange } from '@/stores/aiConfigRequests'
import type { AIModel, Capability } from '@/types/ai-models'

// Local state can have nulls (no model selected for a capability)
export type DefaultModels = Partial<Record<Capability, number | null>>

export const useAiConfigStore = defineStore('aiConfig', () => {
  const models = ref<ModelsResponse['models']>({})
  /** Chat models a higher plan would open, for the picker to show locked. */
  const lockedChat = ref<LockedChatModel[]>([])
  const defaults = ref<DefaultModels>({})
  const loading = ref(false)

  // Racing callers share one request; reset() drops the answers of the account before.
  const requests = createModelListRequests(loading)

  const loadModels = (): Promise<void> =>
    requests.shared(
      () => configApi.getModels(),
      (response) => {
        if (!response.success) return
        models.value = response.models
        lockedChat.value = response.lockedChat ?? []
      },
      'Failed to load models:'
    )

  const loadDefaults = (): Promise<void> =>
    requests.run(
      () => configApi.getDefaultModels(),
      (response) => {
        if (response.success) defaults.value = response.defaults
      },
      'Failed to load default models:'
    )

  const saveDefaults = async (newDefaults: DefaultModels) => {
    loading.value = true
    try {
      const payload: Record<string, number> = {}
      Object.entries(newDefaults).forEach(([capability, value]) => {
        if (value !== null) {
          payload[capability] = value
        }
      })

      const response = await configApi.saveDefaultModels({ defaults: payload })
      if (response.success) {
        defaults.value = { ...newDefaults }
      }
      return response
    } catch (error) {
      console.error('Failed to save default models:', error)
      throw error
    } finally {
      loading.value = false
    }
  }

  /** Forget the lists of the account before; an answer it asked for is not written. */
  const reset = () => {
    requests.invalidate()
    models.value = {}
    lockedChat.value = []
    defaults.value = {}
  }

  // After a sign-in, an impersonation, a sign-in in another tab or a purchase
  // that changes the level the page may stay open: lists that were in use are
  // asked for again for the account as it is now.
  onSignedInAccountChange((next) => {
    const inUse = Object.keys(models.value).length > 0 || requests.pending()
    reset()
    if (next !== null && inUse) void Promise.all([loadModels(), loadDefaults()])
  })

  const getCurrentModel = (capability: Capability): AIModel | null => {
    const modelId = defaults.value[capability]
    const capabilityModels = models.value[capability]
    if (!modelId || !capabilityModels) return null

    return capabilityModels.find((m) => m.id === modelId) || null
  }

  return {
    models,
    lockedChat,
    defaults,
    loading,
    loadModels,
    loadDefaults,
    saveDefaults,
    getCurrentModel,
    reset,
  }
})
