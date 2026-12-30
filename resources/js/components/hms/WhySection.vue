<script setup lang="ts">
import { Check, Minus } from 'lucide-vue-next';
import type { HmsContent } from './content';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section class="bg-white py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.why.title" :text="t.why.text" />
            <div role="table" :aria-label="t.why.title" class="mt-10">
                <div role="rowgroup" class="hidden md:block">
                    <div role="row" class="grid grid-cols-[1fr_2fr_2fr] font-semibold">
                        <span role="columnheader" class="px-5 py-4 text-hms-muted">{{ t.why.aspect }}</span>
                        <span role="columnheader" class="px-5 py-4 text-hms-muted">{{ t.why.before }}</span>
                        <span role="columnheader" class="rounded-t-xl bg-hms-blue px-5 py-4 text-white">{{ t.why.after }}</span>
                    </div>
                </div>
                <div role="rowgroup" class="space-y-4 md:space-y-0">
                    <div
                        v-for="row in t.why.rows"
                        :key="row.aspect"
                        role="row"
                        class="overflow-hidden rounded-xl border border-hms-line md:grid md:grid-cols-[1fr_2fr_2fr] md:rounded-none md:border-x-0 md:border-b-0"
                    >
                        <span role="rowheader" class="block px-5 pt-4 text-lg font-semibold text-hms-blue md:py-5 md:text-base">{{ row.aspect }}</span>
                        <span role="cell" class="flex gap-3 px-5 py-4 text-hms-muted md:py-5">
                            <Minus class="mt-1 size-4 shrink-0" aria-hidden="true" />
                            <span><span class="block text-sm font-semibold md:hidden">{{ t.why.before }}</span>{{ row.before }}</span>
                        </span>
                        <span role="cell" class="flex gap-3 bg-hms-mint px-5 py-4 font-medium text-hms-ink md:py-5">
                            <Check class="mt-1 size-4 shrink-0 text-hms-teal-dark" stroke-width="3" aria-hidden="true" />
                            <span><span class="block text-sm font-semibold text-hms-teal-dark md:hidden">{{ t.why.after }}</span>{{ row.after }}</span>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>
