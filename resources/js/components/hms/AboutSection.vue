<script setup lang="ts">
import type { HmsContent } from './content';
import { company } from './content';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent; locale: 'ar' | 'en' }>();
</script>

<template>
    <section id="about" class="scroll-mt-18 bg-white py-18 sm:py-24">
        <div :class="container" class="gap-14 lg:grid lg:grid-cols-2">
            <SectionHeading :title="t.about.title" />
            <div class="mt-5 text-lg leading-relaxed text-hms-ink lg:mt-0">
                <p>{{ t.about.text }}</p>
                <p class="mt-5" :class="!company.profile && 'rounded-lg border border-dashed border-hms-muted/50 px-4 py-3 text-base text-hms-muted'">
                    {{ company.profile?.[locale] ?? t.about.placeholder }}
                </p>
            </div>
        </div>
    </section>
</template>
