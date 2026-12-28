<script setup lang="ts">
import { computed } from 'vue';

/** Single-series columns; every column carries its value, so there is no axis. */
const props = defineProps<{ labels: string[]; values: number[] }>();

const highest = computed(() => Math.max(...props.values));
</script>

<template>
    <div class="flex h-44 items-end border-b border-hms-line">
        <div v-for="(value, index) in values" :key="labels[index]" class="flex h-full flex-1 flex-col items-center justify-end">
            <span class="mb-1 text-xs font-semibold text-hms-ink">{{ value.toLocaleString('en') }}</span>
            <span class="w-6 max-w-[60%] rounded-t bg-hms-teal" :style="{ height: `${(value / highest) * 80}%` }" />
        </div>
    </div>
    <div class="mt-2 flex text-xs text-hms-muted">
        <span v-for="label in labels" :key="label" class="flex-1 text-center">{{ label }}</span>
    </div>
</template>
