<script setup lang="ts">
import {
    Aperture,
    BriefcaseMedical,
    Eye,
    Glasses,
    ScanEye,
    Stethoscope,
    Zap,
} from 'lucide-vue-next';
import { computed } from 'vue';
import type { Component } from 'vue';
import type { LandingService } from './types';
import { container, sectionHeading } from './ui';

const props = defineProps<{ services: LandingService[] }>();

/** Decorative only; a department without an icon here falls back to the eye. */
const icons: Record<string, Component> = {
    clinic: Stethoscope,
    labs: ScanEye,
    surgery: BriefcaseMedical,
    lasik: Glasses,
    laser: Zap,
    pentacam: Aperture,
};

const diagnostic = ['clinic', 'labs', 'pentacam'];

const groups = computed(() =>
    [
        {
            title: 'الكشف والتشخيص',
            services: props.services.filter(({ value }) =>
                diagnostic.includes(value),
            ),
        },
        {
            title: 'العلاج والعمليات',
            services: props.services.filter(
                ({ value }) => !diagnostic.includes(value),
            ),
        },
    ].filter((group) => group.services.length > 0),
);
</script>

<template>
    <section
        id="services"
        aria-labelledby="services-heading"
        class="scroll-mt-18"
    >
        <div
            :class="container"
            class="flex flex-col gap-10 py-16 md:gap-12 md:py-24"
        >
            <h2 id="services-heading" :class="sectionHeading">خدماتنا</h2>
            <div
                class="grid gap-12 lg:gap-16"
                :class="{ 'lg:grid-cols-2': groups.length > 1 }"
            >
                <div v-for="group in groups" :key="group.title">
                    <h3
                        class="border-b-2 border-hospital-accent pb-3 text-xl font-bold text-hospital-primary dark:text-sky-300"
                    >
                        {{ group.title }}
                    </h3>
                    <ul
                        class="divide-y divide-hospital-border dark:divide-slate-800"
                    >
                        <li
                            v-for="service in group.services"
                            :key="service.value"
                            class="flex items-start gap-5 py-6"
                        >
                            <span
                                class="flex size-14 shrink-0 items-center justify-center rounded-full bg-hospital-accent-pale text-teal-700 dark:bg-teal-950 dark:text-teal-300"
                            >
                                <component
                                    :is="icons[service.value] ?? Eye"
                                    class="size-7"
                                    aria-hidden="true"
                                />
                            </span>
                            <div class="flex flex-col gap-1">
                                <h4 class="text-xl font-bold">
                                    {{ service.label }}
                                </h4>
                                <p
                                    class="leading-relaxed text-pretty text-hospital-text-2 dark:text-slate-300"
                                >
                                    {{ service.description }}
                                </p>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</template>
