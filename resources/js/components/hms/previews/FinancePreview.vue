<script setup lang="ts">
import type { HmsContent } from '../content';
import ColumnChart from './ColumnChart.vue';
import StatusPill from './StatusPill.vue';

defineProps<{ t: HmsContent['mock']['finance'] }>();

const revenue = [1480, 1560, 1710, 1650, 1840, 1920];
</script>

<template>
    <div class="grid gap-3 text-sm @4xl:gap-4">
        <div class="grid gap-px overflow-hidden rounded-lg border border-hms-line bg-hms-line @2xl:grid-cols-3">
            <div v-for="stat in t.stats" :key="stat.label" class="bg-white p-4">
                <p class="text-hms-muted">{{ stat.label }}</p>
                <p class="mt-1 text-2xl font-bold text-hms-ink">{{ stat.value }}</p>
            </div>
        </div>
        <div class="grid gap-3 @2xl:grid-cols-2 @4xl:gap-4">
            <div class="rounded-lg border border-hms-line bg-white p-4">
                <p class="mb-4 font-semibold text-hms-ink">{{ t.chart }}</p>
                <ColumnChart :labels="t.months" :values="revenue" />
            </div>
            <div class="rounded-lg border border-hms-line bg-white p-4">
                <p class="mb-3 font-semibold text-hms-ink">{{ t.claims }}</p>
                <div class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4">
                    <span v-for="header in t.claimHeaders" :key="header" class="pb-2 text-xs text-hms-muted">{{ header }}</span>
                    <template v-for="row in t.claimRows" :key="row.payer">
                        <span class="py-3 text-hms-ink">{{ row.payer }}</span>
                        <span class="font-semibold text-hms-ink tabular-nums">{{ row.amount }}</span>
                        <StatusPill :tone="row.tone">{{ row.status }}</StatusPill>
                    </template>
                </div>
            </div>
        </div>
    </div>
</template>
