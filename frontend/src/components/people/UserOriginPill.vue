<template>
  <span
    class="inline-flex flex-col items-start gap-1 min-w-[11rem] max-w-[16rem]"
    data-testid="user-origin"
    :data-origin="kind"
  >
    <span class="pill text-xs">{{ label }}</span>
    <span
      v-if="door || signIn"
      class="flex flex-col text-xs txt-secondary"
      data-testid="user-origin-detail"
    >
      <span v-if="door" class="break-all" data-testid="user-origin-door">{{ door }}</span>
      <span v-if="signIn" data-testid="user-origin-sign-in">{{ signIn }}</span>
    </span>
  </span>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  ESTIMATED_ORIGINS,
  ESTIMATED_ORIGIN_REF,
  NAMED_ORIGIN_REFS,
  isAccountOrigin,
} from '@/utils/accountOrigins'

const props = defineProps<{
  /** How the account was created; absent from a server that does not say. */
  origin?: string | null
  /** Which door of that kind: a sign-up method, an issuer, an integration, an admin's id. */
  originRef?: string | null
  /** The sign-in provider, which this column showed before it showed the origin. */
  providerId?: string | null
}>()

const { t } = useI18n()

const kind = computed(() => (isAccountOrigin(props.origin) ? props.origin : 'unknown'))
const label = computed(() => t(`admin.users.origin.kind.${kind.value}`))

const door = computed(() => {
  const ref = props.originRef ?? ''
  if (ref === '') {
    return kind.value === 'unknown' ? t('admin.users.origin.noRecord') : ''
  }
  if (ref === ESTIMATED_ORIGIN_REF && ESTIMATED_ORIGINS.includes(kind.value)) {
    return t('admin.users.origin.estimated')
  }
  if (kind.value === 'admin') {
    return t('admin.users.origin.byAdmin', { id: ref })
  }
  return NAMED_ORIGIN_REFS[kind.value]?.includes(ref)
    ? t(`admin.users.origin.ref.${kind.value}.${ref}`)
    : ref
})

const signIn = computed(() =>
  props.providerId ? t('admin.users.origin.signIn', { provider: props.providerId }) : ''
)
</script>
