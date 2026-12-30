<script setup lang="ts">
import type { HmsContent } from './content';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section id="overview" class="scroll-mt-18 bg-hms-mint py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.workflow.title" />
            <ol class="mt-12 grid gap-0 lg:grid-cols-4">
                <li v-for="(step, index) in t.workflow.steps" :key="step.title" class="group relative flex gap-5 pb-9 last:pb-0 lg:block lg:pe-8 lg:pb-0">
                    <span
                        class="absolute start-[21px] top-0 bottom-0 w-0.5 bg-hms-teal group-last:hidden lg:start-0 lg:end-0 lg:top-[21px] lg:bottom-auto lg:h-0.5 lg:w-full"
                        aria-hidden="true"
                    />
                    <span class="relative inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-hms-blue text-lg font-bold text-white">{{ index + 1 }}</span>
                    <div class="lg:mt-6">
                        <h3 class="text-xl font-semibold text-hms-blue">{{ step.title }}</h3>
                        <p class="mt-2 leading-relaxed text-hms-ink">{{ step.text }}</p>
                    </div>
                </li>
            </ol>
        </div>
    </section>
</template>
