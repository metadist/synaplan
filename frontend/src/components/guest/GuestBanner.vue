<template>
  <Transition name="slide-down">
    <div v-if="visible" class="flex justify-center">
      <div
        data-testid="guest-banner"
        class="inline-flex w-full justify-center items-center gap-1.5 px-2.5 py-1.5 rounded-t-2xl rounded-b-none border border-b-0 border-brand/20 bg-brand/5 dark:bg-brand/10 backdrop-blur-sm sm:w-auto sm:gap-2.5 sm:px-3"
      >
        <div class="hidden sm:flex items-center gap-1">
          <span
            v-for="i in maxMessages"
            :key="i"
            class="w-1.5 h-1.5 rounded-full transition-all duration-500"
            :class="
              i <= messagesUsed ? 'bg-brand scale-110' : 'bg-gray-300 dark:bg-gray-600 scale-100'
            "
            :style="{ transitionDelay: `${(i - 1) * 60}ms` }"
          />
        </div>

        <span class="text-xs font-medium txt-primary whitespace-nowrap">
          {{ $t('guest.banner.remaining', { count: remaining }) }}
        </span>

        <template v-if="isSelfSignupOpen(config.auth)">
          <span class="w-px h-3.5 bg-gray-400 dark:bg-gray-500" />

          <router-link
            to="/register"
            data-testid="guest-banner-signup"
            class="group relative text-xs font-semibold text-on-brand whitespace-nowrap px-2.5 py-1 rounded-full bg-brand shadow-sm overflow-hidden transition-shadow duration-300 hover:shadow-md hover:shadow-brand/40 sm:px-3"
          >
            <span class="relative z-10">{{
              config.auth.registrationMode === 'admission'
                ? $t('guest.banner.signUpAdmission')
                : $t('guest.banner.signUp')
            }}</span>
            <span class="cta-shimmer" />
          </router-link>
        </template>

        <button
          data-testid="guest-banner-dismiss"
          class="p-0.5 -mr-0.5 rounded-full hover:bg-black/5 dark:hover:bg-white/10 transition-colors txt-secondary"
          @click="$emit('dismiss')"
        >
          <Icon icon="mdi:close" class="w-3.5 h-3.5" />
        </button>
      </div>
    </div>
  </Transition>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue'
import { useConfigStore } from '@/stores/config'
import { isSelfSignupOpen } from '@/utils/selfSignup'

const config = useConfigStore()

const props = defineProps<{
  visible: boolean
  remaining: number
  maxMessages: number
}>()

defineEmits<{
  dismiss: []
}>()

const messagesUsed = computed(() => props.maxMessages - props.remaining)
</script>

<style scoped>
.slide-down-enter-active,
.slide-down-leave-active {
  transition: all 0.3s ease;
}
.slide-down-enter-from,
.slide-down-leave-to {
  opacity: 0;
  transform: translateY(-8px);
}

@keyframes shimmer {
  0% {
    transform: translateX(-100%);
  }
  100% {
    transform: translateX(100%);
  }
}
.cta-shimmer {
  position: absolute;
  inset: 0;
  background: linear-gradient(
    90deg,
    transparent 0%,
    rgba(255, 255, 255, 0.18) 50%,
    transparent 100%
  );
  animation: shimmer 2.5s ease-in-out infinite;
}
</style>
