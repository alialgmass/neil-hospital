<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { MapPin, MessageCircle, Phone } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import ContactSection from '@/components/landing/ContactSection.vue';
import FaqSection from '@/components/landing/FaqSection.vue';
import IrisArt from '@/components/landing/IrisArt.vue';
import LandingHeader from '@/components/landing/LandingHeader.vue';
import ServicesSection from '@/components/landing/ServicesSection.vue';
import type {
    LandingContact,
    LandingSection,
    LandingService,
} from '@/components/landing/types';
import {
    callTone,
    container,
    focusRing,
    phoneLink,
    whatsappLink,
    whatsappTone,
} from '@/components/landing/ui';
import VisitSection from '@/components/landing/VisitSection.vue';

const props = defineProps<{
    contact: LandingContact;
    services: LandingService[];
    seo: { title: string; description: string };
}>();

const page = usePage();
const specialty = computed(() => page.props.settings.hospital_specialty);

const phoneHref = computed(() => phoneLink(props.contact));
const whatsappHref = computed(() => whatsappLink(props.contact));

const canContact = computed(() =>
    Boolean(props.contact.phone || whatsappHref.value || props.contact.email),
);
const hasContactSection = computed(() =>
    Object.entries(props.contact).some(
        ([key, value]) => key !== 'about' && value,
    ),
);
const hasTests = computed(() =>
    props.services.some(({ value }) => ['labs', 'pentacam'].includes(value)),
);

/** Until staff write an introduction, say which departments are open. */
const intro = computed(() => {
    if (props.contact.about) {
        return props.contact.about;
    }

    const labels = props.services.map(({ label }) => label);

    return labels.length
        ? `أقسام المركز: ${new Intl.ListFormat('ar').format(labels)}.`
        : null;
});

const sections = computed<LandingSection[]>(() => [
    ...(props.services.length ? [{ id: 'services', label: 'خدماتنا' }] : []),
    { id: 'visit', label: 'زيارتك' },
    { id: 'faq', label: 'أسئلة شائعة' },
    ...(hasContactSection.value
        ? [{ id: 'contact', label: 'تواصل معنا' }]
        : []),
]);

/** On phones, keep calling within reach once the hero buttons scroll away. */
const heroActions = useTemplateRef<HTMLElement>('heroActions');
const heroActionsPassed = ref(false);
let heroObserver: IntersectionObserver | null = null;

onMounted(() => {
    if (!heroActions.value) {
        return;
    }

    heroObserver = new IntersectionObserver(([entry]) => {
        heroActionsPassed.value =
            !entry.isIntersecting && entry.boundingClientRect.top < 0;
    });
    heroObserver.observe(heroActions.value);
});

onBeforeUnmount(() => heroObserver?.disconnect());

const heroButton = `inline-flex min-h-14 items-center justify-center gap-2 rounded-lg border-2 px-7 py-3 text-lg font-bold transition-colors ${focusRing}`;
const heroPrimary = callTone;
const heroSecondary =
    'border-hms-blue/25 bg-white text-hms-blue hover:border-hms-blue';
const callBarButton = `flex min-h-12 flex-1 items-center justify-center gap-2 rounded-lg border font-bold ${focusRing}`;
</script>

<template>
    <Head :title="seo.title">
        <meta
            head-key="description"
            name="description"
            :content="seo.description"
        />
    </Head>

    <div
        id="top"
        class="landing-page flex min-h-screen flex-col bg-hms-bg font-[Cairo,Tajawal,sans-serif] text-lg text-hms-ink scheme-light"
    >
        <LandingHeader
            :name="seo.title"
            :sections="sections"
            :phone-href="phoneHref"
        />

        <main class="flex-1">
            <section class="relative overflow-hidden">
                <div
                    :class="container"
                    class="relative z-1 pt-12 pb-10 md:pt-20 lg:flex lg:min-h-[34rem] lg:items-center lg:py-20"
                >
                    <div
                        class="flex max-w-xl flex-col items-start gap-5 md:gap-6"
                    >
                        <h1
                            class="text-4xl leading-tight font-bold text-balance text-hms-blue md:text-6xl md:leading-tight"
                        >
                            {{ seo.title }}
                        </h1>
                        <p
                            v-if="specialty"
                            class="text-2xl font-semibold text-hms-teal-dark md:text-3xl"
                        >
                            {{ specialty }}
                        </p>
                        <p
                            v-if="intro"
                            class="leading-loose text-pretty whitespace-pre-line text-hms-muted md:text-xl md:leading-loose"
                        >
                            {{ intro }}
                        </p>
                        <div
                            v-if="phoneHref || whatsappHref"
                            ref="heroActions"
                            class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row"
                        >
                            <a
                                v-if="phoneHref"
                                :href="phoneHref"
                                :class="[heroButton, heroPrimary]"
                            >
                                <Phone class="size-5" aria-hidden="true" />
                                اتصل بنا
                                <bdi dir="ltr">{{ contact.phone_dial }}</bdi>
                            </a>
                            <a
                                v-if="whatsappHref"
                                :href="whatsappHref"
                                target="_blank"
                                rel="noopener noreferrer"
                                :class="[
                                    heroButton,
                                    phoneHref ? heroSecondary : heroPrimary,
                                ]"
                            >
                                <MessageCircle
                                    class="size-5"
                                    aria-hidden="true"
                                />
                                راسلنا على واتساب
                            </a>
                        </div>
                        <p
                            v-if="contact.address"
                            class="flex items-start gap-2 text-hms-muted"
                        >
                            <MapPin
                                class="mt-1 size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="whitespace-pre-line">{{
                                contact.address
                            }}</span>
                        </p>
                    </div>
                </div>

                <!-- Below the text on small screens, beside it on large ones. -->
                <div
                    class="h-40 md:h-56 lg:absolute lg:inset-y-0 lg:end-0 lg:h-auto lg:w-1/2"
                >
                    <IrisArt
                        class="mx-auto size-80 md:size-[28rem] lg:absolute lg:-end-20 lg:top-1/2 lg:size-[38rem] lg:-translate-y-1/2"
                    />
                </div>
            </section>

            <ServicesSection v-if="services.length" :services="services" />
            <VisitSection :can-contact="canContact" :has-tests="hasTests" />
            <FaqSection :services="services" :can-contact="canContact" />
            <ContactSection
                v-if="hasContactSection"
                :contact="contact"
                :can-contact="canContact"
            />
        </main>

        <footer
            class="bg-hms-blue-deep text-base text-white"
            :class="heroActionsPassed ? 'pb-24 sm:pb-0' : ''"
        >
            <div
                :class="container"
                class="flex flex-col gap-6 py-10 md:flex-row md:items-center md:justify-between"
            >
                <p>© {{ new Date().getFullYear() }} {{ seo.title }}</p>
                <nav aria-label="روابط أسفل الصفحة">
                    <ul class="flex flex-wrap gap-x-6">
                        <li v-for="section in sections" :key="section.id">
                            <a
                                :href="`#${section.id}`"
                                :class="focusRing"
                                class="inline-flex min-h-11 items-center rounded-md underline-offset-4 hover:underline"
                                >{{ section.label }}</a
                            >
                        </li>
                    </ul>
                </nav>
            </div>
        </footer>

        <div
            v-if="heroActionsPassed"
            class="fixed inset-x-0 bottom-0 z-10 flex gap-3 border-t-1 border-hms-line bg-white px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:hidden"
        >
            <a
                v-if="phoneHref"
                :href="phoneHref"
                :class="[callBarButton, callTone]"
            >
                <Phone class="size-5" aria-hidden="true" />
                اتصل بنا
            </a>
            <a
                v-if="whatsappHref"
                :href="whatsappHref"
                target="_blank"
                rel="noopener noreferrer"
                :class="[callBarButton, whatsappTone]"
            >
                <MessageCircle class="size-5" aria-hidden="true" />
                واتساب
            </a>
        </div>
    </div>
</template>

<style>
/* This page is always light, whatever theme the staff screens use. */
html:has(.landing-page) {
    background-color: var(--color-hms-bg);
}

@media (prefers-reduced-motion: no-preference) {
    html:has(.landing-page) {
        scroll-behavior: smooth;
    }
}
</style>
