<template>
  <button
    v-if="link"
    type="button"
    class="v2-drawer-account"
    :class="active ? 'v2-drawer-account--active' : 'txt-primary'"
    :data-nav-active="active ? 'true' : undefined"
    :data-testid="`btn-mobile-more-${link.key}`"
    @click="emit('open', link.path)"
  >
    <component :is="link.icon" class="w-5 h-5" />
    <span>{{ link.label }}</span>
  </button>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { usePartnerRoleLinks, type PartnerRoleLinkKey } from '@/composables/usePartnerNav'

/**
 * One account row of the phone drawer for a partner role: My partners for a
 * distributor, My customers for a partner's manager. Renders nothing for an
 * account without that role.
 *
 * The button stays the root element: `v2-drawer-account` is a scoped style of
 * MobileNav, and a child's root element takes its parent's scope. MobileNav
 * itself is on the size ledger and cannot take two more rows.
 */
const props = defineProps<{ linkKey: PartnerRoleLinkKey }>()
const emit = defineEmits<{ open: [path: string] }>()

const route = useRoute()
const links = usePartnerRoleLinks()

const link = computed(() => links.value.find((entry) => entry.key === props.linkKey) ?? null)
const active = computed(() => link.value !== null && route.path.startsWith(link.value.path))
</script>
