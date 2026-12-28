<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 40 41"
        :class="className"
        v-bind="$attrs"
    >
        <path
            fill="currentColor"
            fill-rule="evenodd"
            clip-rule="evenodd"
            d="M20 9C11 9 4.5 14.5 1.5 20.5 4.5 26.5 11 32 20 32s15.5-5.5 18.5-11.5C35.5 14.5 29 9 20 9Zm0 4a7.5 7.5 0 1 1 0 15 7.5 7.5 0 0 1 0-15Zm0 4a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7Z"
        />
    </svg>
</template>
