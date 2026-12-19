<template>
  <span
    class="status-pill"
    :class="status === 'active' ? 'status-pill--success' : 'status-pill--warning'"
    data-testid="pill-partner-status"
    :data-status="status"
  >
    {{ $t(`salesPartners.status.${status}`) }}
  </span>
</template>

<script setup lang="ts">
import type { SalesPartner } from '@/services/api/salesPartnersApi'

/** Whether a sales partner takes new customers (active) or not (paused). */
defineProps<{ status: SalesPartner['status'] }>()
</script>
