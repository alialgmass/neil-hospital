<script setup lang="ts">
import type { HmsContent } from './content';
import { icons } from './icons';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section id="solutions" class="scroll-mt-18 py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.audience.title" />
            <ul class="mt-10 grid gap-3 sm:grid-cols-2 lg:grid-cols-6 lg:gap-4">
                <li
                    v-for="(item, index) in t.audience.items"
                    :key="item.title"
                    class="rounded-xl p-6"
                    :class="[index < 2 ? 'bg-hms-mint lg:col-span-3 lg:p-8' : 'border border-hms-line bg-white lg:col-span-2', index === 4 && 'sm:col-span-2 lg:col-span-2']"
                >
                    <component :is="icons[item.icon]" class="size-8 text-hms-teal-dark" stroke-width="1.5" aria-hidden="true" />
                    <h3 class="mt-5 text-xl font-semibold text-hms-blue">{{ item.title }}</h3>
                    <p class="mt-2 leading-relaxed" :class="index < 2 ? 'text-hms-ink' : 'text-hms-muted'">{{ item.text }}</p>
                </li>
            </ul>
        </div>
    </section>
</template>
