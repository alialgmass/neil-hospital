<script setup lang="ts">
import { BarChart3, CalendarDays, House, Plus, Landmark, Package, UserRound, Activity } from 'lucide-vue-next';
import type { HmsContent } from '../content';

defineProps<{ t: HmsContent; title: string; active: number }>();

const navIcons = [House, CalendarDays, UserRound, Activity, Landmark, Package, BarChart3];
</script>

<template>
    <figure>
        <div
            role="img"
            :aria-label="`${title}. ${t.previewLabel}`"
            class="@container overflow-hidden rounded-xl border border-hms-line bg-hms-bg shadow-2xl shadow-hms-blue-deep/20 select-none"
        >
            <div class="flex">
                <div class="hidden w-48 shrink-0 bg-hms-blue-deep px-3 py-5 text-sm text-white/75 @4xl:block">
                    <div class="mb-6 flex items-center gap-2 px-2 text-base font-bold text-white">
                        <span class="inline-flex size-7 items-center justify-center rounded-md bg-hms-teal"><Plus class="size-4" stroke-width="3" /></span>HMS
                    </div>
                    <div
                        v-for="(label, index) in t.mock.nav"
                        :key="label"
                        class="flex items-center gap-2.5 rounded-md px-2.5 py-2.5"
                        :class="index === active && 'bg-white/12 font-semibold text-white'"
                    >
                        <component :is="navIcons[index]" class="size-4" />{{ label }}
                    </div>
                </div>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center justify-between gap-3 border-b border-hms-line bg-white px-4 py-3 @2xl:px-6">
                        <span class="font-bold text-hms-ink">{{ title }}</span>
                        <span class="rounded-md bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-950">{{ t.demoData }}</span>
                    </div>
                    <div class="p-3 @2xl:p-5"><slot /></div>
                </div>
            </div>
        </div>
    </figure>
</template>
