<template>
  <MainLayout data-testid="page-subscription-success">
    <div class="min-h-screen bg-chat flex items-center justify-center p-4">
      <div class="max-w-lg w-full surface-card rounded-xl p-8 text-center">
        <!-- Loading State -->
        <template v-if="syncing">
          <div
            data-testid="state-syncing"
            class="w-16 h-16 mx-auto mb-6 rounded-full bg-blue-500/10 flex items-center justify-center"
          >
            <Icon icon="mdi:loading" class="w-10 h-10 text-blue-500 animate-spin" />
          </div>
          <h1 class="text-3xl font-bold txt-primary mb-3">
            {{
              isTopup
                ? $t('subscription.success.topupChecking')
                : $t('subscription.success.activating')
            }}
          </h1>
          <p class="txt-secondary mb-8">
            {{
              isTopup
                ? $t('subscription.success.topupCheckingDesc')
                : $t('subscription.success.activatingDesc')
            }}
          </p>
        </template>

        <!-- Success State -->
        <template v-else-if="syncSuccess">
          <div
            data-testid="state-sync-success"
            class="w-16 h-16 mx-auto mb-6 rounded-full bg-green-500/10 flex items-center justify-center"
          >
            <Icon icon="mdi:check-circle" class="w-10 h-10 text-green-500" />
          </div>
          <h1 class="text-3xl font-bold txt-primary mb-3">
            {{
              isTopup
                ? $t('subscription.success.topupTitle', { amount: creditedAmount })
                : $t('subscription.success.title')
            }}
          </h1>
          <p class="txt-secondary mb-4">
            {{
              isTopup
                ? $t('subscription.success.topupDescription', { amount: creditedAmount })
                : $t('subscription.success.description')
            }}
          </p>
          <p
            v-if="!isTopup && newLevel && newLevel !== 'NEW'"
            data-testid="text-new-level"
            class="text-lg font-semibold text-green-500 mb-8"
          >
            {{ $t('subscription.success.newPlan') }}: {{ levelName(newLevel) }}
          </p>
          <button
            type="button"
            class="btn-primary px-8 py-3 rounded-lg font-semibold"
            @click="isTopup ? goUsage() : goHome()"
          >
            {{
              isTopup
                ? $t('subscription.success.topupButton')
                : $t('subscription.success.startUsing')
            }}
          </button>
        </template>

        <!-- Error State -->
        <template v-else>
          <div
            data-testid="state-sync-error"
            class="w-16 h-16 mx-auto mb-6 rounded-full bg-amber-500/10 flex items-center justify-center"
          >
            <Icon icon="mdi:alert" class="w-10 h-10 text-amber-500" />
          </div>
          <h1 class="text-3xl font-bold txt-primary mb-3">
            {{
              isTopup
                ? $t('subscription.success.topupPendingTitle')
                : $t('subscription.success.almostDone')
            }}
          </h1>
          <p class="txt-secondary mb-4">
            {{
              isTopup
                ? $t('subscription.success.topupPendingDescription', { amount: creditedAmount })
                : $t('subscription.success.processing')
            }}
          </p>
          <p v-if="errorMessage" class="text-sm text-red-500 mb-4">{{ errorMessage }}</p>
          <div class="flex flex-col gap-3">
            <button
              type="button"
              :disabled="syncing"
              class="btn-primary px-8 py-3 rounded-lg font-semibold"
              @click="retrySync"
            >
              <Icon v-if="syncing" icon="mdi:loading" class="w-5 h-5 animate-spin inline mr-2" />
              {{
                isTopup ? $t('subscription.success.topupRetry') : $t('subscription.success.retry')
              }}
            </button>
            <button
              type="button"
              class="btn-secondary px-8 py-3 rounded-lg font-semibold"
              @click="isTopup ? goUsage() : goHome()"
            >
              {{
                isTopup
                  ? $t('subscription.success.topupButton')
                  : $t('subscription.success.continueAnyway')
              }}
            </button>
          </div>
        </template>
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { getErrorMessage } from '@/utils/errorMessage'
import { computed, ref, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useRoute, useRouter } from 'vue-router'
import MainLayout from '@/components/MainLayout.vue'
import { subscriptionApi } from '@/services/api/subscriptionApi'
import { useAuthStore } from '@/stores/auth'
import { useLevelName } from '@/composables/useLevelName'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { levelName } = useLevelName()
const authStore = useAuthStore()
const isTopup = computed(() => route.query.kind === 'topup')

const syncing = ref(true)
const syncSuccess = ref(false)
const newLevel = ref<string | null>(null)
const creditedAmount = ref(100)
const errorMessage = ref<string | null>(null)

async function syncSubscription() {
  syncing.value = true
  errorMessage.value = null

  try {
    const result = await subscriptionApi.syncFromStripe()

    if (result.success && result.level && result.level !== 'NEW') {
      syncSuccess.value = true
      newLevel.value = result.level
      // Refresh user data to get new level
      await authStore.refreshUser()
    } else if (result.success && result.level === 'NEW') {
      // Subscription not found yet, might need retry
      errorMessage.value = t('subscription.success.errorNotActive')
      syncSuccess.value = false
    } else {
      syncSuccess.value = false
      errorMessage.value = t('subscription.success.errorActivate')
    }
  } catch (error: unknown) {
    console.error('Sync failed:', error)
    syncSuccess.value = false
    errorMessage.value = getErrorMessage(error) || t('subscription.success.errorSync')
  } finally {
    syncing.value = false
  }
}

async function confirmTopup() {
  syncing.value = true
  errorMessage.value = null
  const sessionId = route.query.session_id
  if (typeof sessionId !== 'string' || sessionId === '') {
    syncing.value = false
    syncSuccess.value = false
    errorMessage.value = t('subscription.success.topupMissing')
    return
  }

  try {
    const result = await subscriptionApi.confirmTopup(sessionId)
    creditedAmount.value = result.amount_eur
    syncSuccess.value = result.status === 'credited'
  } catch (error: unknown) {
    syncSuccess.value = false
    errorMessage.value = getErrorMessage(error) || t('subscription.success.topupMissing')
  } finally {
    syncing.value = false
  }
}

async function retrySync() {
  if (isTopup.value) {
    await confirmTopup()
    return
  }
  await syncSubscription()
}

function goHome() {
  router.push('/')
}

function goUsage() {
  router.push('/statistics')
}

onMounted(() => {
  if (isTopup.value) {
    void confirmTopup()
    return
  }
  void syncSubscription()
})
</script>
