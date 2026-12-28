<script setup lang="ts">
import { ChartLine, HeartHandshake, Layers, Share2, Timer, Wallet } from 'lucide-vue-next';
import type { HmsContent } from './content';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();

const benefitIcons = [Layers, HeartHandshake, Timer, Wallet, ChartLine, Share2];
</script>

<template>
    <section id="features" class="scroll-mt-18 bg-white py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.benefits.title" :text="t.benefits.text" />
            <ul class="mt-12 grid gap-x-10 gap-y-9 sm:grid-cols-2 lg:grid-cols-3 lg:gap-y-12">
                <li v-for="(item, index) in t.benefits.items" :key="item.title" class="flex gap-4">
                    <component :is="benefitIcons[index]" class="mt-0.5 size-7 shrink-0 text-hms-teal-dark" stroke-width="1.75" aria-hidden="true" />
                    <div>
                        <h3 class="text-lg font-semibold text-hms-ink">{{ item.title }}</h3>
                        <p class="mt-1.5 leading-relaxed text-hms-muted">{{ item.text }}</p>
                    </div>
                </li>
            </ul>
        </div>
    </section>
</template>
