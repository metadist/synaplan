<template>
  <div class="app-screen flex items-start justify-center px-4 py-12 relative">
    <div class="absolute inset-0 overflow-hidden pointer-events-none">
      <div
        class="absolute -top-24 left-1/4 w-[28rem] h-[28rem] bg-brand/6 dark:bg-brand/12 rounded-full blur-3xl animate-float"
      ></div>
      <div
        class="absolute -bottom-24 right-1/4 w-[28rem] h-[28rem] bg-brand/4 dark:bg-brand/8 rounded-full blur-3xl animate-float-delayed"
      ></div>
    </div>

    <div class="absolute top-6 right-6">
      <button
        type="button"
        class="h-9 px-3 rounded-xl icon-ghost text-xs font-medium"
        @click="cycleLocale()"
      >
        {{ locale.toUpperCase() }}
      </button>
    </div>

    <div class="w-full max-w-md my-auto relative z-10">
      <div
        class="backdrop-blur-xl rounded-[1.25rem] shadow-xl p-6 sm:p-8 bg-[var(--bg-card)] ring-1 ring-black/[0.05] shadow-black/[0.04] dark:ring-white/[0.04] dark:shadow-black/30"
      >
        <div class="text-center mb-6">
          <div class="w-10 h-[3px] bg-brand rounded-full mx-auto mb-5"></div>
          <h1 class="text-2xl font-bold txt-primary">{{ title }}</h1>
          <p class="text-sm txt-secondary mt-2">{{ subtitle }}</p>
        </div>

        <slot />

        <div class="mt-6 pt-4 border-t border-light-border/30 dark:border-dark-border/20">
          <p class="text-xs txt-secondary text-center">{{ helpLine }}</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { cycleLocale } from '@/i18n'

/** The page around a question another program asks in the browser. */
defineProps<{
  title: string
  subtitle: string
  helpLine: string
}>()

const { locale } = useI18n()
</script>
