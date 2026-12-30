<script setup lang="ts">
defineProps<{ title: string; text?: string }>();
</script>

<template>
    <div class="max-w-2xl">
        <h2 class="text-3xl leading-tight font-bold text-balance text-hms-blue sm:text-4xl sm:leading-tight">{{ title }}</h2>
        <p v-if="text" class="mt-4 text-lg leading-relaxed text-pretty text-hms-muted">{{ text }}</p>
    </div>
</template>
