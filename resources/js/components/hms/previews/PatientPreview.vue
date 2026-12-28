<script setup lang="ts">
import { Check, Clock, UserRound } from 'lucide-vue-next';
import type { HmsContent } from '../content';
import StatusPill from './StatusPill.vue';

defineProps<{ t: HmsContent['mock']['patient'] }>();
</script>

<template>
    <div class="grid gap-3 text-sm @4xl:gap-4">
        <div class="flex flex-wrap items-center gap-x-10 gap-y-4 rounded-lg border border-hms-line bg-white p-4 @2xl:p-5">
            <div class="flex items-center gap-3">
                <span class="inline-flex size-12 items-center justify-center rounded-full bg-hms-mint text-hms-blue"><UserRound class="size-6" /></span>
                <div>
                    <p class="text-lg font-bold text-hms-ink">{{ t.name }}</p>
                    <p class="text-hms-muted">{{ t.file }}</p>
                </div>
            </div>
            <div class="grid grow grid-cols-2 gap-4 @2xl:grid-cols-4">
                <div v-for="fact in t.facts" :key="fact.label">
                    <p class="text-hms-muted">{{ fact.label }}</p>
                    <p class="mt-0.5 font-semibold text-hms-ink">{{ fact.value }}</p>
                </div>
            </div>
        </div>
        <div class="grid gap-3 @2xl:grid-cols-5 @4xl:gap-4">
            <div class="rounded-lg border border-hms-line bg-white p-4 @2xl:col-span-3 @2xl:p-5">
                <p class="mb-4 font-semibold text-hms-ink">{{ t.timeline }}</p>
                <div v-for="(row, index) in t.timelineRows" :key="row.time" class="relative flex gap-4 pb-6 last:pb-0">
                    <span v-if="index < t.timelineRows.length - 1" class="absolute start-[13px] top-7 bottom-0 w-0.5 bg-hms-line" />
                    <span class="inline-flex size-7 shrink-0 items-center justify-center rounded-full" :class="row.done ? 'bg-hms-teal-dark text-white' : 'bg-amber-100 text-amber-950'">
                        <component :is="row.done ? Check : Clock" class="size-4" />
                    </span>
                    <div class="flex-1">
                        <p class="font-semibold text-hms-ink">{{ row.title }}</p>
                        <p class="text-hms-muted">{{ row.text }}</p>
                    </div>
                    <span class="text-hms-muted tabular-nums">{{ row.time }}</span>
                </div>
            </div>
            <div class="rounded-lg border border-hms-line bg-white p-4 @2xl:col-span-2 @2xl:p-5">
                <p class="mb-2 font-semibold text-hms-ink">{{ t.forms }}</p>
                <div v-for="row in t.formRows" :key="row.label" class="flex flex-wrap items-center justify-between gap-2 border-b border-hms-line py-3.5 last:border-b-0">
                    <span class="text-hms-ink">{{ row.label }}</span>
                    <StatusPill :tone="row.done ? 'good' : 'warn'">{{ row.done ? t.signed : t.pending }}</StatusPill>
                </div>
            </div>
        </div>
    </div>
</template>
