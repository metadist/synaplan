<template>
  <span
    ><template v-for="(part, index) in parts" :key="index"
      ><mark
        v-if="part.match"
        class="rounded-sm bg-[var(--brand-alpha-light)] font-semibold txt-primary"
        >{{ part.text }}</mark
      ><template v-else>{{ part.text }}</template></template
    ></span
  >
</template>

<script setup lang="ts">
import type { SearchPart } from '@/services/api/projectSearchApi'

/** A found text with the searched words marked. */
defineProps<{ parts: SearchPart[] }>()
</script>
