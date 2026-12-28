<script setup lang="ts">
import { productName } from './content';
</script>

<template>
    <span class="inline-flex items-center gap-2.5" dir="ltr">
        <svg viewBox="0 0 36 36" class="size-9 shrink-0" aria-hidden="true">
            <rect width="36" height="36" rx="9" fill="#16a6a1" />
            <path d="M18 8v20M8 18h20" stroke="#fff" stroke-width="3" stroke-linecap="round" />
            <circle cx="18" cy="18" r="5" fill="#123b5d" stroke="#fff" stroke-width="2.5" />
        </svg>
        <span class="text-xl font-bold tracking-tight">{{ productName }}</span>
    </span>
</template>
