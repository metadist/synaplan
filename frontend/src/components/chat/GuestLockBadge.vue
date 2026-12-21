<template>
  <LockClosedIcon
    class="w-3 h-3 text-[var(--status-warning-text)] absolute -top-0.5 -right-0.5"
    aria-hidden="true"
  />
</template>

<script setup lang="ts">
import { LockClosedIcon } from '@heroicons/vue/24/outline'

/**
 * The small lock on the corner of a reply action a guest cannot use yet.
 * The parent button is `relative`; the warning token keeps the lock at AA
 * in light, dark and OLED.
 */
</script>
