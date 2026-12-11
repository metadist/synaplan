<script setup lang="ts">
/**
 * The badge of an account level: its colour and its name.
 *
 * A stored level is a code, and the code of Legacy Pro is LPRO, which
 * nobody should have to read. The badge shows the name instead: "EDU",
 * "Legacy Pro", "Team". `useLevelName` holds where the names come from.
 */
import { useLevelName } from '@/composables/useLevelName'
import { levelBadgeClass } from '@/utils/accountLevels'

defineProps<{ level: string }>()

const { levelName } = useLevelName()
</script>

<template>
  <span :class="levelBadgeClass(level)">{{ levelName(level) }}</span>
</template>
