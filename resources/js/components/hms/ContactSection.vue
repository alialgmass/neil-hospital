<script setup lang="ts">
import { nextTick, useTemplateRef } from 'vue';
import type { HmsContent, Locale } from './content';
import DemoRequestForm from './DemoRequestForm.vue';
import type { Intent } from './DemoRequestForm.vue';
import { container } from './ui';

defineProps<{ t: HmsContent; locale: Locale }>();
const intent = defineModel<Intent>('intent', { required: true });

const form = useTemplateRef<InstanceType<typeof DemoRequestForm>>('form');

async function choose(choice: Intent): Promise<void> {
    intent.value = choice;
    await nextTick();
    form.value?.focusFirstField();
}
</script>

<template>
    <section id="contact" class="scroll-mt-18 bg-hms-blue-deep py-18 text-white sm:py-24">
        <div :class="container" class="gap-14 lg:grid lg:grid-cols-2">
            <div>
                <h2 class="text-3xl leading-tight font-bold text-balance sm:text-5xl sm:leading-tight">{{ t.cta.title }}</h2>
                <p class="mt-5 max-w-lg text-lg leading-relaxed text-white/85">{{ t.cta.text }}</p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    <button
                        v-for="choice in ['demo', 'sales'] as const"
                        :key="choice"
                        type="button"
                        :aria-pressed="intent === choice"
                        class="min-h-12 cursor-pointer rounded-lg border px-6 font-semibold transition-colors focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-hms-teal"
                        :class="intent === choice ? 'border-hms-mint bg-hms-mint text-hms-blue-deep' : 'border-white/40 text-white hover:border-white'"
                        @click="choose(choice)"
                    >
                        {{ t.cta[choice] }}
                    </button>
                </div>
                <div class="mt-12 hidden lg:block">
                    <h3 class="font-semibold">{{ t.cta.next }}</h3>
                    <ol class="mt-4 space-y-3 text-white/85">
                        <li v-for="(step, index) in t.cta.steps" :key="step" class="flex gap-3">
                            <span class="font-bold text-hms-teal">{{ index + 1 }}</span
                            >{{ step }}
                        </li>
                    </ol>
                </div>
            </div>
            <DemoRequestForm ref="form" :t="t.form" :locale="locale" :intent="intent" class="mt-10 lg:mt-0" />
        </div>
    </section>
</template>
