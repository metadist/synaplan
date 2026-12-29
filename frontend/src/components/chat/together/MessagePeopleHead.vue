<template>
  <p
    v-if="visible"
    class="flex min-h-6 max-w-full items-center gap-2 text-sm txt-secondary"
    data-testid="message-people-head"
  >
    <template v-if="message.role === 'user'">
      <UserAvatar :person="member(person)" size="sm" class="md:hidden" />
      <span class="min-w-0 truncate font-medium txt-primary" data-testid="message-author">
        {{ name }}
      </span>
    </template>
    <span v-else-if="name" class="min-w-0 truncate" data-testid="message-reply-to">
      {{ $t('chat.together.replyTo', { name }) }}
    </span>
  </p>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import UserAvatar from '@/components/common/UserAvatar.vue'
import { useMessagePeople } from '@/composables/useMessagePeople'
import type { Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { isOwnTurn, personOf } from '@/utils/messagePeople'

/**
 * Who wrote this message, and whom an answer is for. An own message needs no
 * name, and once writing together is switched off nobody is named.
 */
const props = defineProps<{ message: Message }>()

const shared = useSharedChatStore()
const { member, nameOf, readerId } = useMessagePeople()

const person = computed(() => (props.message.people ? personOf(props.message.people) : null))
const name = computed(() => nameOf(person.value))
const visible = computed(
  () =>
    props.message.people !== undefined &&
    (shared.active || name.value !== '') &&
    (props.message.role === 'assistant' || !isOwnTurn(props.message, readerId.value))
)
</script>
