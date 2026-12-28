<script setup lang="ts">
import type { HmsContent } from '../content';
import ColumnChart from './ColumnChart.vue';

/** `compact` drops the lower panels on narrow frames, for the hero. */
defineProps<{ t: HmsContent['mock']['executive']; compact?: boolean }>();

const revenue = [72, 91, 84, 88, 79, 84.5];
const occupancy = 70;
</script>

<template>
    <div class="grid gap-3 text-sm @4xl:gap-4">
        <div class="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-hms-line bg-hms-line @2xl:grid-cols-4">
            <div v-for="stat in t.stats" :key="stat.label" class="bg-white p-3.5 @2xl:p-4">
                <p class="text-hms-muted">{{ stat.label }}</p>
                <p class="mt-1 text-xl font-bold text-hms-ink @2xl:text-2xl">{{ stat.value }}</p>
            </div>
        </div>
        <div class="grid gap-3 @2xl:grid-cols-3 @4xl:gap-4">
            <div class="rounded-lg border border-hms-line bg-white p-4 @2xl:col-span-2">
                <p class="mb-4 font-semibold text-hms-ink">{{ t.revenue }}</p>
                <ColumnChart :labels="t.days" :values="revenue" />
            </div>
            <div class="flex items-center gap-5 rounded-lg border border-hms-line bg-white p-4 @2xl:flex-col @2xl:justify-between @2xl:gap-3">
                <p class="font-semibold text-hms-ink @2xl:self-start">{{ t.occupancy }}</p>
                <div class="relative ms-auto size-24 @2xl:mx-auto @2xl:size-32">
                    <svg viewBox="0 0 100 100" class="-rotate-90">
                        <circle cx="50" cy="50" r="42" fill="none" stroke-width="10" class="stroke-hms-mint" />
                        <circle cx="50" cy="50" r="42" fill="none" stroke-width="10" stroke-linecap="round" pathLength="100" :stroke-dasharray="`${occupancy} 100`" class="stroke-hms-teal" />
                    </svg>
                    <span class="absolute inset-0 flex items-center justify-center text-2xl font-bold text-hms-ink">{{ occupancy }}%</span>
                </div>
                <p class="text-hms-muted">{{ t.occupancyNote }}</p>
            </div>
        </div>
        <div class="gap-3 @2xl:grid-cols-2 @4xl:gap-4" :class="compact ? 'hidden @2xl:grid' : 'grid'">
            <div class="rounded-lg border border-hms-line bg-white p-4">
                <p class="mb-3 font-semibold text-hms-ink">{{ t.departments }}</p>
                <div v-for="row in t.departmentRows" :key="row.label" class="flex items-center gap-3 py-1.5">
                    <span class="w-20 shrink-0 text-hms-muted">{{ row.label }}</span>
                    <span class="flex flex-1 items-center gap-2">
                        <span class="h-3 rounded-e bg-hms-teal" :style="{ width: `${(row.value / 58) * 85}%` }" />
                        <span class="font-semibold text-hms-ink">{{ row.value }}</span>
                    </span>
                </div>
            </div>
            <div class="rounded-lg border border-hms-line bg-white p-4">
                <p class="mb-3 font-semibold text-hms-ink">{{ t.activity }}</p>
                <div v-for="row in t.activityRows" :key="row.time" class="flex gap-3 py-1.5">
                    <span class="w-11 shrink-0 text-hms-muted tabular-nums">{{ row.time }}</span>
                    <span class="text-hms-ink">{{ row.text }}</span>
                </div>
            </div>
        </div>
    </div>
</template>
