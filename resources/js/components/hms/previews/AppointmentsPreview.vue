<script setup lang="ts">
import type { HmsContent } from '../content';
import StatusPill from './StatusPill.vue';

defineProps<{ t: HmsContent['mock']['appointments'] }>();
</script>

<template>
    <div class="grid gap-3 text-sm @3xl:grid-cols-3 @4xl:gap-4">
        <div class="rounded-lg border border-hms-line bg-white p-4 @3xl:col-span-2">
            <div class="mb-4 flex gap-1.5 overflow-hidden">
                <span
                    v-for="(day, index) in t.days"
                    :key="day"
                    class="rounded-md px-3 py-1.5 whitespace-nowrap"
                    :class="index === 0 ? 'bg-hms-blue font-semibold text-white' : 'text-hms-muted'"
                    >{{ day }}</span
                >
            </div>
            <div class="grid grid-cols-[2.75rem_repeat(3,minmax(0,1fr))] gap-1.5">
                <span />
                <span v-for="clinic in t.clinics" :key="clinic" class="pb-1 text-center font-semibold text-hms-ink">{{ clinic }}</span>
                <template v-for="slot in t.slots" :key="slot.time">
                    <span class="self-center text-hms-muted tabular-nums">{{ slot.time }}</span>
                    <span
                        v-for="(cell, index) in slot.cells"
                        :key="index"
                        class="rounded-md px-2 py-4 text-center"
                        :class="cell ? 'bg-hms-mint font-medium text-hms-blue' : 'border border-dashed border-hms-line text-hms-muted'"
                        >{{ cell || t.free }}</span
                    >
                </template>
            </div>
        </div>
        <div class="rounded-lg border border-hms-line bg-white p-4">
            <p class="mb-2 font-semibold text-hms-ink">{{ t.queue }}</p>
            <div v-for="row in t.queueRows" :key="row.file" class="flex items-center justify-between gap-2 border-b border-hms-line py-3.5 last:border-b-0">
                <span class="text-hms-ink">{{ row.file }}</span>
                <StatusPill :tone="row.tone">{{ row.status }}</StatusPill>
            </div>
        </div>
    </div>
</template>
