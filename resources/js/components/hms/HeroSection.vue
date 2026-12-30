<script setup lang="ts">
import type { HmsContent } from './content';
import ExecutivePreview from './previews/ExecutivePreview.vue';
import PreviewFrame from './previews/PreviewFrame.vue';
import { buttonPrimary, buttonSecondary, container } from './ui';

defineProps<{ t: HmsContent }>();
defineEmits<{ demo: [] }>();
</script>

<template>
    <section class="relative overflow-hidden">
        <div :class="container" class="pt-12 pb-10 sm:pt-16 lg:grid lg:grid-cols-12 lg:items-end lg:gap-12 lg:pt-20 lg:pb-14">
            <h1 class="text-[2.35rem] leading-[1.2] font-bold text-balance text-hms-blue sm:text-5xl sm:leading-[1.2] lg:col-span-7 lg:text-[3.5rem] lg:leading-[1.15]">
                {{ t.hero.title }}
            </h1>
            <div class="mt-6 lg:col-span-5 lg:mt-0">
                <p class="max-w-xl text-lg leading-relaxed text-pretty text-hms-muted">{{ t.hero.text }}</p>
                <div class="mt-7 flex flex-col gap-3 sm:flex-row">
                    <a href="#contact" :class="buttonPrimary" @click="$emit('demo')">{{ t.hero.primary }}</a>
                    <a href="#features" :class="buttonSecondary">{{ t.hero.secondary }}</a>
                </div>
            </div>
        </div>
        <div class="relative pb-14 sm:pb-20">
            <div class="absolute inset-x-0 top-24 bottom-0 bg-hms-blue sm:top-36" aria-hidden="true" />
            <div :class="container" class="hms-hero-preview relative">
                <PreviewFrame :t="t" :title="t.mock.executive.title" :active="0">
                    <ExecutivePreview :t="t.mock.executive" compact />
                </PreviewFrame>
            </div>
        </div>
    </section>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .hms-hero-preview {
        animation: hms-rise 0.7s cubic-bezier(0.2, 0.7, 0.2, 1) both;
    }
}

@keyframes hms-rise {
    from {
        translate: 0 36px;
    }
}
</style>
