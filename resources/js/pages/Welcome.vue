<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    Aperture,
    BriefcaseMedical,
    Clock,
    Eye,
    Glasses,
    Mail,
    MapPin,
    MessageCircle,
    Phone,
    ScanEye,
    Stethoscope,
    Zap,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import type { Component } from 'vue';
import { dashboard, login } from '@/routes';

const props = defineProps<{
    contact: {
        about: string | null;
        phone: string | null;
        phone_dial: string | null;
        whatsapp: string | null;
        email: string | null;
        address: string | null;
        map_url: string | null;
        working_hours: string | null;
    };
    services: { value: string; label: string; description: string }[];
    seo: { title: string; description: string };
}>();

const page = usePage();
const specialty = computed(() => page.props.settings.hospital_specialty);
const logoUrl = computed(() => page.props.settings.hospital_logo_url);
const logoFailed = ref(false);

const phoneHref = computed(() =>
    props.contact.phone_dial ? `tel:${props.contact.phone_dial}` : null,
);
const whatsappHref = computed(() =>
    props.contact.whatsapp ? `https://wa.me/${props.contact.whatsapp}` : null,
);

type ContactItem = {
    label: string;
    icon: Component;
    value?: string | null;
    href?: string;
    action?: string;
    ltr?: boolean;
    external?: boolean;
    tone?: keyof typeof contactTones;
};

/** Ways to reach the centre, then what is needed to visit it. */
const contactGroups = computed(() => {
    const { phone, email, address, map_url, working_hours } = props.contact;
    const reach: ContactItem[] = [];
    const visit: ContactItem[] = [];

    if (phone) {
        reach.push({
            label: 'الهاتف',
            icon: Phone,
            value: phone,
            href: phoneHref.value ?? undefined,
            ltr: phoneHref.value !== null,
            tone: phoneHref.value !== null ? 'call' : undefined,
        });
    }

    if (whatsappHref.value) {
        reach.push({
            label: 'واتساب',
            icon: MessageCircle,
            action: 'ابدأ محادثة على واتساب',
            href: whatsappHref.value,
            external: true,
            tone: 'whatsapp',
        });
    }

    if (email) {
        reach.push({
            label: 'البريد الإلكتروني',
            icon: Mail,
            value: email,
            href: `mailto:${email}`,
            ltr: true,
        });
    }

    if (address || map_url) {
        visit.push({
            label: 'العنوان',
            icon: MapPin,
            value: address,
            action: map_url ? 'افتح الموقع على الخريطة' : undefined,
            href: map_url ?? undefined,
            external: true,
        });
    }

    if (working_hours) {
        visit.push({
            label: 'مواعيد العمل',
            icon: Clock,
            value: working_hours,
        });
    }

    // Too few details for two rows: show them side by side instead.
    if (reach.length + visit.length <= 3) {
        return [[...reach, ...visit]].filter((group) => group.length > 0);
    }

    return [reach, visit].filter((group) => group.length > 0);
});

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

/** Decorative only; a department without an icon here falls back to the eye. */
const serviceIcons: Record<string, Component> = {
    clinic: Stethoscope,
    labs: ScanEye,
    surgery: BriefcaseMedical,
    lasik: Glasses,
    laser: Zap,
    pentacam: Aperture,
};

const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-hospital-accent';
const heroButton = `inline-flex min-h-14 items-center justify-center gap-2 rounded-lg border-2 px-7 py-3 text-lg font-bold transition-colors ${focusRing}`;
const heroPrimary =
    'border-white bg-white text-hospital-primary-dark hover:border-hospital-primary-pale hover:bg-hospital-primary-pale';
const heroSecondary = 'border-white/60 text-white hover:bg-white/10';
const contactTile = `flex h-full min-h-24 items-center gap-4 rounded-xl border p-5 ${focusRing}`;
const contactTones = {
    plain: 'border-hospital-border bg-hospital-bg [&>svg]:text-hospital-primary dark:border-slate-700 dark:bg-slate-800 dark:[&>svg]:text-sky-300',
    call: 'border-hospital-primary bg-hospital-primary text-white transition-colors hover:bg-hospital-primary-dark',
    whatsapp:
        'border-teal-700 bg-teal-700 text-white transition-colors hover:bg-teal-800',
};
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
        class="flex min-h-screen flex-col bg-hospital-bg font-[Cairo,Tajawal,sans-serif] text-lg text-hospital-text dark:bg-slate-950 dark:text-slate-100"
    >
        <header
            class="border-b border-hospital-border bg-hospital-surface dark:border-slate-800 dark:bg-slate-900"
        >
            <div
                class="mx-auto flex w-full max-w-6xl items-center justify-between gap-4 px-5 py-3"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <img
                        v-if="logoUrl && !logoFailed"
                        :src="logoUrl"
                        alt=""
                        class="size-11 shrink-0 rounded-md object-contain"
                        @error="logoFailed = true"
                    />
                    <Eye
                        v-else
                        aria-hidden="true"
                        class="size-9 shrink-0 text-hospital-primary dark:text-sky-300"
                    />
                    <span
                        class="text-base leading-snug font-bold text-balance sm:text-lg"
                    >
                        {{ seo.title }}
                    </span>
                </div>
                <nav aria-label="دخول النظام" class="shrink-0">
                    <Link
                        :href="page.props.auth.user ? dashboard() : login()"
                        :class="[
                            'inline-flex min-h-11 items-center rounded-lg text-base font-medium text-hospital-text-2 underline underline-offset-4 hover:text-hospital-primary dark:text-slate-100 dark:hover:text-sky-300',
                            focusRing,
                        ]"
                    >
                        {{
                            page.props.auth.user
                                ? 'لوحة التحكم'
                                : 'تسجيل الدخول'
                        }}
                    </Link>
                </nav>
            </div>
        </header>

        <main class="flex-1">
            <section
                class="relative overflow-hidden bg-hospital-primary-dark text-white"
            >
                <svg
                    aria-hidden="true"
                    viewBox="0 0 400 400"
                    class="pointer-events-none absolute -end-40 top-8 size-60 text-hospital-accent min-[380px]:-end-28 md:-end-32 md:size-80 lg:-end-16 lg:top-1/2 lg:size-[36rem] lg:-translate-y-1/2"
                    fill="none"
                    stroke="currentColor"
                >
                    <circle
                        cx="200"
                        cy="200"
                        r="190"
                        stroke-width="2"
                        opacity="0.5"
                    />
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
                        class="fill-slate-950"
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
                <div class="relative mx-auto max-w-6xl px-5 py-20 md:py-28">
                    <div class="flex max-w-2xl flex-col items-start gap-6">
                        <h1
                            class="text-4xl leading-tight font-bold text-balance md:text-5xl md:leading-tight"
                        >
                            {{ seo.title }}
                        </h1>
                        <p v-if="specialty" class="text-2xl font-semibold">
                            {{ specialty }}
                        </p>
                        <p
                            v-if="contact.about"
                            class="text-lg leading-loose text-balance whitespace-pre-line text-white/90"
                        >
                            {{ contact.about }}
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
                    </div>
                </div>
            </section>

            <section
                v-if="services.length"
                aria-labelledby="services-heading"
                class="mx-auto flex max-w-6xl flex-col gap-8 px-5 py-16"
            >
                <h2 id="services-heading" class="text-3xl font-bold">
                    خدماتنا
                </h2>
                <ul class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                    <li
                        v-for="service in services"
                        :key="service.value"
                        class="flex items-start gap-4 rounded-xl border border-hospital-border bg-hospital-surface p-6 sm:flex-col dark:border-slate-800 dark:bg-slate-900"
                    >
                        <span
                            class="flex size-14 shrink-0 items-center justify-center rounded-full bg-hospital-accent-pale text-teal-700 dark:bg-teal-950 dark:text-teal-300"
                        >
                            <component
                                :is="serviceIcons[service.value] ?? Eye"
                                class="size-7"
                                aria-hidden="true"
                            />
                        </span>
                        <div class="flex flex-col gap-1">
                            <h3
                                class="text-xl font-bold text-hospital-primary dark:text-sky-300"
                            >
                                {{ service.label }}
                            </h3>
                            <p
                                class="leading-relaxed text-balance text-hospital-text-2 dark:text-slate-300"
                            >
                                {{ service.description }}
                            </p>
                        </div>
                    </li>
                </ul>
            </section>

            <section
                v-if="contactGroups.length"
                aria-labelledby="contact-heading"
                class="border-t-1 border-hospital-border bg-hospital-surface dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="mx-auto flex max-w-6xl flex-col gap-8 px-5 py-16">
                    <h2 id="contact-heading" class="text-3xl font-bold">
                        تواصل معنا
                    </h2>
                    <div class="flex flex-col gap-4">
                        <ul
                            v-for="(group, index) in contactGroups"
                            :key="index"
                            class="grid gap-4 lg:grid-cols-3 lg:[&>li:last-child:nth-child(2)]:col-span-2 lg:[&>li:only-child]:col-span-3"
                        >
                            <li
                                v-for="item in group"
                                :key="item.label"
                                class="min-w-0 flex-1"
                            >
                                <component
                                    :is="item.href ? 'a' : 'div'"
                                    :href="item.href"
                                    :target="
                                        item.external ? '_blank' : undefined
                                    "
                                    :rel="
                                        item.external
                                            ? 'noopener noreferrer'
                                            : undefined
                                    "
                                    :class="[
                                        contactTile,
                                        contactTones[item.tone ?? 'plain'],
                                    ]"
                                >
                                    <component
                                        :is="item.icon"
                                        class="size-7 shrink-0"
                                        aria-hidden="true"
                                    />
                                    <span class="flex min-w-0 flex-col">
                                        <span class="font-bold">{{
                                            item.label
                                        }}</span>
                                        <span
                                            v-if="item.value"
                                            class="whitespace-pre-line"
                                            :class="{
                                                'text-2xl font-bold':
                                                    item.tone === 'call',
                                            }"
                                        >
                                            <bdi
                                                v-if="item.ltr"
                                                dir="ltr"
                                                class="break-words"
                                                :class="{
                                                    'font-semibold text-hospital-primary underline underline-offset-4 dark:text-sky-300':
                                                        !item.tone,
                                                }"
                                                >{{ item.value }}</bdi
                                            >
                                            <template v-else>{{
                                                item.value
                                            }}</template>
                                        </span>
                                        <span
                                            v-if="item.action"
                                            class="font-semibold underline underline-offset-4"
                                            :class="{
                                                'text-hospital-primary dark:text-sky-300':
                                                    !item.tone,
                                            }"
                                            >{{ item.action }}</span
                                        >
                                    </span>
                                </component>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>
        </main>

        <footer
            class="border-t-1 border-hospital-border px-5 pt-6 text-center text-base text-hospital-text-2 dark:border-slate-800 dark:text-slate-300"
            :class="heroActionsPassed ? 'pb-28 sm:pb-6' : 'pb-6'"
        >
            © {{ new Date().getFullYear() }} {{ seo.title }}
        </footer>

        <div
            v-if="heroActionsPassed"
            class="fixed inset-x-0 bottom-0 z-10 flex gap-3 border-t-1 border-hospital-border bg-hospital-surface px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:hidden dark:border-slate-700 dark:bg-slate-900"
        >
            <a
                v-if="phoneHref"
                :href="phoneHref"
                :class="[callBarButton, contactTones.call]"
            >
                <Phone class="size-5" aria-hidden="true" />
                اتصل بنا
            </a>
            <a
                v-if="whatsappHref"
                :href="whatsappHref"
                target="_blank"
                rel="noopener noreferrer"
                :class="[callBarButton, contactTones.whatsapp]"
            >
                <MessageCircle class="size-5" aria-hidden="true" />
                واتساب
            </a>
        </div>
    </div>
</template>
