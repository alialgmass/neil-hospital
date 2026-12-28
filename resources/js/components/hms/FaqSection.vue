<script setup lang="ts">
import { Plus } from 'lucide-vue-next';
import type { HmsContent } from './content';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section class="py-18 sm:py-24">
        <div :class="container" class="gap-14 lg:grid lg:grid-cols-12">
            <div class="lg:col-span-4"><SectionHeading :title="t.faq.title" /></div>
            <div class="mt-8 lg:col-span-8 lg:mt-0">
                <details v-for="(item, index) in t.faq.items" :key="index" name="hms-faq" class="hms-faq group border-b border-hms-line">
                    <summary
                        class="flex min-h-16 cursor-pointer list-none items-center justify-between gap-5 rounded-md py-4 text-lg font-semibold text-hms-ink hover:text-hms-teal-dark focus-visible:outline-2 focus-visible:outline-hms-teal [&::-webkit-details-marker]:hidden"
                    >
                        {{ item.q }}
                        <Plus class="size-5 shrink-0 text-hms-teal-dark transition-transform group-open:rotate-45" aria-hidden="true" />
                    </summary>
                    <p class="max-w-2xl pb-6 leading-relaxed text-hms-muted">{{ item.a }}</p>
                </details>
            </div>
        </div>
    </section>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .hms-faq {
        interpolate-size: allow-keywords;
    }

    .hms-faq::details-content {
        height: 0;
        overflow: clip;
        transition:
            height 0.2s ease,
            content-visibility 0.2s allow-discrete;
    }

    .hms-faq[open]::details-content {
        height: auto;
    }
}
</style>
