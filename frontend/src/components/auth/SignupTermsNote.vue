<template>
  <p
    class="text-center text-[11px] txt-secondary leading-relaxed opacity-60"
    data-testid="text-terms-agree"
  >
    <i18n-t keypath="auth.termsAgree" tag="span" scope="global">
      <template #terms>
        <a
          :href="config.branding.termsUrl"
          target="_blank"
          rel="noopener noreferrer"
          class="text-brand hover:underline underline-offset-2"
          >{{ $t('auth.termsOfService') }}</a
        >
      </template>
      <template #privacy>
        <a
          :href="config.branding.privacyUrl"
          target="_blank"
          rel="noopener noreferrer"
          class="text-brand hover:underline underline-offset-2"
          >{{ $t('auth.privacyPolicy') }}</a
        >
      </template>
    </i18n-t>
  </p>
</template>

<script setup lang="ts">
import { useConfigStore } from '@/stores/config'

const config = useConfigStore()
</script>
