<script setup lang="ts">
/**
 * The badge of an account level: its colour and its name.
 *
 * A stored level is a code, and the code of Legacy Pro is LPRO, which
 * nobody should have to read. The badge shows the name instead: "EDU",
 * "Legacy Pro", "Team". The names live in `admin.users.levelName`, a
 * namespace every signed-in page has loaded. A code without a name is shown
 * as it is.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { levelBadgeClass } from '@/utils/accountLevels'

const props = defineProps<{ level: string }>()

const { t, te } = useI18n()

const name = computed(() => {
  const key = `admin.users.levelName.${props.level}`
  return te(key) ? t(key) : props.level
})
</script>

<template>
  <span :class="levelBadgeClass(level)">{{ name }}</span>
</template>
