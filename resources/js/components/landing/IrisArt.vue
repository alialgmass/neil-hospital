<template>
    <svg
        aria-hidden="true"
        viewBox="0 0 400 400"
        class="pointer-events-none text-hospital-accent"
        fill="none"
        stroke="currentColor"
    >
        <circle cx="200" cy="200" r="190" stroke-width="2" opacity="0.5" />
        <circle
            cx="200"
            cy="200"
            r="165"
            fill="currentColor"
            stroke="none"
            opacity="0.2"
        />
        <circle
            cx="200"
            cy="200"
            r="122"
            stroke-width="70"
            stroke-dasharray="3 6"
            opacity="0.75"
        />
        <circle
            cx="200"
            cy="200"
            r="78"
            class="pupil fill-slate-950"
            stroke-width="4"
        />
        <circle
            cx="232"
            cy="166"
            r="16"
            class="fill-white"
            stroke="none"
            opacity="0.9"
        />
    </svg>
</template>

<style scoped>
/* The pupil narrows once on load, as an eye does when it meets the light. */
@media (prefers-reduced-motion: no-preference) {
    .pupil {
        transform-origin: 200px 200px;
        animation: pupil-narrows 1.4s cubic-bezier(0.22, 1, 0.36, 1) 0.2s
            backwards;
    }
}

@keyframes pupil-narrows {
    from {
        transform: scale(1.5);
    }
}
</style>
