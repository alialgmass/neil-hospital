<script setup lang="ts">
import type { HmsContent } from './content';
import HmsLogo from './HmsLogo.vue';
import { icons } from './icons';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent }>();

/** Four departments above the platform, four below; percentages of the diagram box. */
const columns = [12.5, 37.5, 62.5, 87.5];

function position(index: number): { x: number; y: number } {
    return { x: columns[index % 4], y: index < 4 ? 13 : 87 };
}

/** Inner departments drop straight into the platform; outer ones enter from its side. */
function line(index: number): string {
    const { x, y } = position(index);
    const isOuter = index % 4 === 0 || index % 4 === 3;

    return isOuter ? `M ${x} ${y} V ${index < 4 ? 46 : 54} H 50` : `M ${x} ${y} V 50`;
}
</script>

<template>
    <section class="bg-white py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.connectivity.title" :text="t.connectivity.text" />

            <div class="relative mt-12 lg:h-[30rem]">
                <svg
                    class="absolute inset-0 hidden h-full w-full lg:block rtl:-scale-x-100"
                    viewBox="0 0 100 100"
                    preserveAspectRatio="none"
                    role="img"
                    :aria-label="t.connectivity.label"
                >
                    <template v-for="(node, index) in t.connectivity.nodes" :key="node.title">
                        <path
                            :d="line(index)"
                            fill="none"
                            vector-effect="non-scaling-stroke"
                            stroke-width="2"
                            :class="node.status === 'available' ? 'stroke-hms-teal' : 'stroke-hms-muted/60'"
                            :stroke-dasharray="node.status === 'available' ? undefined : '5 6'"
                        />
                        <path
                            v-if="node.status === 'available'"
                            :d="line(index)"
                            fill="none"
                            vector-effect="non-scaling-stroke"
                            stroke-width="4"
                            stroke-linecap="round"
                            class="hms-signal stroke-hms-blue"
                            :style="{ animationDelay: `${index * 0.55}s` }"
                        />
                    </template>
                </svg>

                <div
                    class="relative z-10 flex items-center justify-center rounded-2xl bg-hms-blue px-8 py-7 text-white lg:absolute lg:top-1/2 lg:left-1/2 lg:w-96 lg:py-9 lg:-translate-x-1/2 lg:-translate-y-1/2"
                >
                    <HmsLogo /><span class="sr-only">{{ t.connectivity.hub }}</span>
                </div>

                <ul class="ms-6 border-s-2 border-hms-teal lg:ms-0 lg:border-0">
                    <li
                        v-for="(node, index) in t.connectivity.nodes"
                        :key="node.title"
                        class="hms-node relative ps-6 pt-3 lg:absolute lg:w-52 lg:p-0"
                        :style="{ '--x': `${position(index).x}%`, '--y': `${position(index).y}%` }"
                    >
                        <span class="absolute start-0 top-1/2 mt-1.5 h-0.5 w-6 bg-hms-teal lg:hidden" aria-hidden="true" />
                        <div
                            class="flex items-center gap-3 rounded-xl border bg-white px-4 py-3.5"
                            :class="node.status === 'available' ? 'border-hms-line shadow-sm shadow-hms-blue/5' : 'border-dashed border-hms-muted/60'"
                        >
                            <component :is="icons[node.icon]" class="size-6 shrink-0 text-hms-teal-dark" stroke-width="1.75" aria-hidden="true" />
                            <div>
                                <p class="font-semibold text-hms-ink">{{ node.title }}</p>
                                <p class="text-sm text-hms-muted">{{ node.text }}</p>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>

<style scoped>
@media (min-width: 64rem) {
    .hms-node {
        inset-inline-start: var(--x);
        top: var(--y);
        translate: -50% -50%;
    }

    .hms-node:dir(rtl) {
        translate: 50% -50%;
    }
}

.hms-signal {
    stroke-dasharray: 10 2000;
    opacity: 0;
}

@media (prefers-reduced-motion: no-preference) {
    .hms-signal {
        animation: hms-signal 5s linear infinite;
    }
}

@keyframes hms-signal {
    0% {
        stroke-dashoffset: 0;
        opacity: 1;
    }

    55% {
        stroke-dashoffset: -600;
        opacity: 1;
    }

    56%,
    100% {
        stroke-dashoffset: -600;
        opacity: 0;
    }
}
</style>
