<script setup lang="ts">
import { CircleCheck, Clock, Send } from 'lucide-vue-next';

defineProps<{ tone: string }>();

const tones: Record<string, { classes: string; icon: typeof Clock }> = {
    good: { classes: 'bg-emerald-100 text-emerald-900', icon: CircleCheck },
    info: { classes: 'bg-sky-100 text-sky-900', icon: Send },
    warn: { classes: 'bg-amber-100 text-amber-950', icon: Clock },
};
</script>

<template>
    <span class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-semibold whitespace-nowrap" :class="tones[tone].classes">
        <component :is="tones[tone].icon" class="size-3.5" /><slot />
    </span>
</template>
