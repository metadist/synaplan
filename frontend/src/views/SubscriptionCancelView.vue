<template>
  <MainLayout>
    <div class="min-h-screen bg-chat flex items-center justify-center p-4">
      <div class="max-w-lg w-full surface-card rounded-xl p-8 text-center">
        <div
          class="w-16 h-16 mx-auto mb-6 rounded-full bg-yellow-500/10 flex items-center justify-center"
        >
          <Icon icon="mdi:alert-circle-outline" class="w-10 h-10 text-yellow-500" />
        </div>

        <h1 class="text-3xl font-bold txt-primary mb-3">{{ $t('subscription.cancel.title') }}</h1>
        <p class="txt-secondary mb-8">{{ $t('subscription.cancel.description') }}</p>

        <div class="flex flex-wrap gap-3 justify-center">
          <button
            type="button"
            class="btn-primary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-cancel-back-to-plans"
            @click="router.push('/subscription')"
          >
            {{ $t('subscription.cancel.backToPlans') }}
          </button>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-cancel-home"
            @click="router.push('/')"
          >
            {{ $t('error.goHome') }}
          </button>
        </div>
      </div>
    </div>
  </MainLayout>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'
import { useRouter } from 'vue-router'
import MainLayout from '@/components/MainLayout.vue'

const router = useRouter()
</script>
