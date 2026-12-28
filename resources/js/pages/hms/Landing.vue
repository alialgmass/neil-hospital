<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AboutSection from '@/components/hms/AboutSection.vue';
import AudienceSection from '@/components/hms/AudienceSection.vue';
import BenefitsSection from '@/components/hms/BenefitsSection.vue';
import ConnectivitySection from '@/components/hms/ConnectivitySection.vue';
import ContactSection from '@/components/hms/ContactSection.vue';
import { content } from '@/components/hms/content';
import type { Locale } from '@/components/hms/content';
import type { Intent } from '@/components/hms/DemoRequestForm.vue';
import FaqSection from '@/components/hms/FaqSection.vue';
import HeroSection from '@/components/hms/HeroSection.vue';
import HmsFooter from '@/components/hms/HmsFooter.vue';
import HmsHeader from '@/components/hms/HmsHeader.vue';
import ModulesSection from '@/components/hms/ModulesSection.vue';
import PreviewsSection from '@/components/hms/PreviewsSection.vue';
import SecuritySection from '@/components/hms/SecuritySection.vue';
import WhySection from '@/components/hms/WhySection.vue';
import WorkflowSection from '@/components/hms/WorkflowSection.vue';

const props = defineProps<{ locale: Locale; seo: { title: string } }>();

const t = computed(() => content[props.locale]);
const intent = ref<Intent>('demo');

function setDocumentLanguage(locale: Locale): void {
    document.documentElement.lang = locale;
    document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr';
}

onMounted(() => setDocumentLanguage(props.locale));
watch(() => props.locale, setDocumentLanguage);
// The rest of the system is Arabic only.
onBeforeUnmount(() => setDocumentLanguage('ar'));
</script>

<template>
    <div id="top" class="hms-page min-h-screen bg-hms-bg text-hms-ink scheme-light" :class="locale === 'ar' ? 'font-hms-ar' : 'font-hms'">
        <Head :title="seo.title" />
        <a href="#main" class="sr-only z-50 rounded-md bg-hms-blue px-4 py-3 text-white focus:not-sr-only focus:fixed focus:start-4 focus:top-4">{{ t.skip }}</a>
        <HmsHeader :t="t" :locale="locale" @demo="intent = 'demo'" />
        <main id="main">
            <HeroSection :t="t" @demo="intent = 'demo'" />
            <BenefitsSection :t="t" />
            <ModulesSection :t="t" />
            <WorkflowSection :t="t" />
            <ConnectivitySection :t="t" />
            <PreviewsSection :t="t" :locale="locale" />
            <WhySection :t="t" />
            <SecuritySection :t="t" />
            <AudienceSection :t="t" />
            <AboutSection :t="t" :locale="locale" />
            <FaqSection :t="t" />
            <ContactSection v-model:intent="intent" :t="t" :locale="locale" />
        </main>
        <HmsFooter :t="t" />
    </div>
</template>

<style>
@media (prefers-reduced-motion: no-preference) {
    html:has(.hms-page) {
        scroll-behavior: smooth;
    }
}
</style>
