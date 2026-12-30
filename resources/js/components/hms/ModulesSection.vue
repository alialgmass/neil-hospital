<script setup lang="ts">
import { CircleCheck, CircleDashed } from 'lucide-vue-next';
import type { HmsContent } from './content';
import { icons } from './icons';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section id="modules" class="scroll-mt-18 py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.modules.title" :text="t.modules.text" />
            <div class="mt-12 space-y-12 lg:space-y-16">
                <div v-for="group in t.modules.groups" :key="group.title" class="lg:grid lg:grid-cols-12 lg:gap-8">
                    <h3 class="text-xl font-bold text-hms-blue lg:sticky lg:top-24 lg:col-span-3 lg:self-start">{{ group.title }}</h3>
                    <ul class="mt-5 grid gap-3 sm:grid-cols-2 lg:col-span-9 lg:mt-0" :class="group.items.length > 4 && 'xl:grid-cols-3'">
                        <li
                            v-for="item in group.items"
                            :key="item.title"
                            class="flex flex-col rounded-xl border p-4 sm:p-5"
                            :class="item.status === 'available' ? 'border-hms-line bg-white' : 'border-dashed border-hms-muted/50'"
                        >
                            <div class="flex items-center gap-3">
                                <span
                                    class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg"
                                    :class="item.status === 'available' ? 'bg-hms-mint text-hms-blue' : 'border border-hms-line text-hms-muted'"
                                >
                                    <component :is="icons[item.icon]" class="size-5.5" stroke-width="1.75" aria-hidden="true" />
                                </span>
                                <h4 class="text-[17px] leading-snug font-semibold text-hms-ink">{{ item.title }}</h4>
                            </div>
                            <p class="mt-3 leading-relaxed sm:mb-4 text-hms-muted">{{ item.text }}</p>
                            <p class="mt-auto flex items-center gap-1.5 text-sm font-medium" :class="item.status === 'available' ? 'text-hms-teal-dark max-sm:sr-only' : 'text-hms-muted max-sm:pt-3'">
                                <component :is="item.status === 'available' ? CircleCheck : CircleDashed" class="size-4 shrink-0" aria-hidden="true" />
                                {{ item.status === 'available' ? t.modules.available : t.modules.unconfirmed }}
                            </p>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</template>
