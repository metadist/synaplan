<template>
  <!-- Sign-in partners sit below the form, so each listed partner adds to the
       end of the page and never pushes the password form off a small screen. -->
  <section
    v-if="partners.length > 0"
    class="mt-6 space-y-2.5"
    :aria-label="$t('auth.partnerSignInHeading')"
    data-testid="section-partner-sign-in"
  >
    <p class="text-xs txt-secondary text-center">{{ $t('auth.partnerSignInHeading') }}</p>
    <button
      v-for="partner in partners"
      :key="partner.id"
      type="button"
      class="btn-secondary w-full px-4 py-2.5 text-sm font-medium flex items-center justify-center gap-2.5"
      :data-testid="`btn-social-${partner.id}`"
      @click="emit('select', partner.id)"
    >
      <Icon icon="mdi:key-variant" class="w-4.5 h-4.5" aria-hidden="true" />
      <span>{{ partner.name }}</span>
    </button>
  </section>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'
import type { SocialProvider } from '@/composables/useSocialAuth'

defineProps<{ partners: SocialProvider[] }>()

const emit = defineEmits<{ select: [id: string] }>()
</script>
