<template>
  <!-- Tokens and cost, shown while a mouse is over the message. Touch has no
       hover, there the info popover holds the same numbers.
       The badge never costs the footer a second row: it asks for no width
       (`basis-0`, and `-ml-2` takes back the gap of the row) and gets the room
       that is left before the pager does. Where that is too little it slips
       into a line of its own below the visible one, so it shows whole or not at
       all. The empty `before:` item is what it slips away from. -->
  <div
    class="-ml-2 flex h-4 min-w-0 max-w-max basis-0 grow-[99999] flex-wrap overflow-hidden pointer-coarse:hidden before:h-4 before:content-[''] print:hidden"
  >
    <span
      class="pl-2 text-xs txt-secondary whitespace-nowrap tabular-nums transition-opacity duration-200 pointer-fine:opacity-0 pointer-fine:group-hover/bubble:opacity-100"
      data-testid="message-usage-badge"
    >
      {{ tokens }} · {{ cost }}
    </span>
  </div>
</template>

<script setup lang="ts">
defineProps<{ tokens: string; cost: string }>()
</script>
