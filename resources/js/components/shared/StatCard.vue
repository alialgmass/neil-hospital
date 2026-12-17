<script setup lang="ts">
import type { Component } from 'vue';

interface Props {
    label: string;
    value: string | number;
    /** Optional trend: positive = green, negative = red */
    change?: string;
    changePositive?: boolean;
    /** Color accent: primary | accent | success | warning | danger */
    color?: 'primary' | 'accent' | 'success' | 'warning' | 'danger';
    /** Icon component shown in the tinted square (the #icon slot also works). */
    icon?: Component;
    /** Small unit after the value, e.g. «ج.م». */
    unit?: string;
}

withDefaults(defineProps<Props>(), {
    change: '',
    changePositive: true,
    color: 'primary',
    icon: undefined,
    unit: '',
});

/** One KPI card style for the whole system: white card, tinted icon square, large value. */
const colorMap: Record<string, string> = {
    primary: 'bg-hospital-primary-pale text-hospital-primary',
    accent: 'bg-hospital-accent-pale text-hospital-accent',
    success: 'bg-hospital-success-pale text-hospital-success',
    warning: 'bg-hospital-warning-pale text-hospital-warning',
    danger: 'bg-hospital-danger-pale text-hospital-danger',
};
</script>

<template>
    <div
        class="stat flex items-center gap-3 rounded-[var(--rl)] border border-hospital-border bg-hospital-surface p-4 [box-shadow:var(--sh)]"
    >
        <div
            v-if="icon || $slots.icon"
            :class="[
                'flex h-11 w-11 shrink-0 items-center justify-center rounded-xl [&_svg]:h-5 [&_svg]:w-5',
                colorMap[color],
            ]"
        >
            <slot name="icon">
                <component :is="icon" />
            </slot>
        </div>

        <div class="min-w-0 flex-1">
            <p class="stat-lbl text-xs leading-snug font-semibold text-hospital-text-3">
                {{ label }}
            </p>
            <p class="mt-1 flex items-baseline gap-1 leading-none">
                <span class="stat-val font-sans text-[22px] font-bold text-hospital-text tabular-nums">
                    {{ value }}
                </span>
                <span v-if="unit" class="text-xs font-medium text-hospital-text-3">{{ unit }}</span>
            </p>
            <p
                v-if="change"
                :class="[
                    'stat-ch mt-1 text-[11px]',
                    changePositive ? 'text-hospital-success' : 'text-hospital-danger',
                ]"
            >
                {{ change }}
            </p>
        </div>
    </div>
</template>
