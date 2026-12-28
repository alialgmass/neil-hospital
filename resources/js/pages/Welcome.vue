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
import { computed, ref } from 'vue';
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
const hasContact = computed(() => {
    const { phone, whatsapp, email, address, map_url, working_hours } =
        props.contact;

    return [phone, whatsapp, email, address, map_url, working_hours].some(
        Boolean,
    );
});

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
const contactLink = `rounded-sm font-semibold text-hospital-primary underline underline-offset-4 dark:text-sky-300 ${focusRing}`;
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
                            'inline-flex min-h-11 items-center rounded-lg px-2 text-base text-hospital-text-2 underline-offset-4 hover:text-hospital-primary hover:underline dark:text-slate-300 dark:hover:text-sky-300',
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
                    class="pointer-events-none absolute -end-40 top-1/2 size-[36rem] -translate-y-1/2 text-hospital-accent opacity-15 md:-end-16 md:opacity-60"
                    fill="none"
                    stroke="currentColor"
                >
                    <circle cx="200" cy="200" r="190" stroke-width="1" />
                    <circle
                        cx="200"
                        cy="200"
                        r="135"
                        stroke-width="50"
                        stroke-dasharray="2 9"
                    />
                    <circle cx="200" cy="200" r="100" stroke-width="2" />
                    <circle
                        cx="200"
                        cy="200"
                        r="62"
                        fill="currentColor"
                        stroke="none"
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
                        class="flex items-start gap-4 rounded-xl border border-hospital-border bg-hospital-surface p-6 dark:border-slate-800 dark:bg-slate-900"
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
                                class="leading-relaxed text-hospital-text-2 dark:text-slate-300"
                            >
                                {{ service.description }}
                            </p>
                        </div>
                    </li>
                </ul>
            </section>

            <section
                v-if="hasContact"
                aria-labelledby="contact-heading"
                class="border-t-1 border-hospital-border bg-hospital-surface dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="mx-auto flex max-w-6xl flex-col gap-8 px-5 py-16">
                    <h2 id="contact-heading" class="text-3xl font-bold">
                        تواصل معنا
                    </h2>
                    <dl class="grid gap-8 sm:grid-cols-2 lg:grid-cols-3">
                        <div v-if="contact.phone" class="flex flex-col gap-1">
                            <dt class="flex items-center gap-2 font-bold">
                                <Phone class="size-5" aria-hidden="true" />
                                الهاتف
                            </dt>
                            <dd>
                                <a
                                    v-if="phoneHref"
                                    :href="phoneHref"
                                    :class="contactLink"
                                >
                                    <bdi dir="ltr">{{ contact.phone }}</bdi>
                                </a>
                                <template v-else>{{ contact.phone }}</template>
                            </dd>
                        </div>
                        <div v-if="whatsappHref" class="flex flex-col gap-1">
                            <dt class="flex items-center gap-2 font-bold">
                                <MessageCircle
                                    class="size-5"
                                    aria-hidden="true"
                                />
                                واتساب
                            </dt>
                            <dd>
                                <a
                                    :href="whatsappHref"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :class="contactLink"
                                >
                                    ابدأ محادثة على واتساب
                                </a>
                            </dd>
                        </div>
                        <div v-if="contact.email" class="flex flex-col gap-1">
                            <dt class="flex items-center gap-2 font-bold">
                                <Mail class="size-5" aria-hidden="true" />
                                البريد الإلكتروني
                            </dt>
                            <dd class="break-words">
                                <a
                                    :href="`mailto:${contact.email}`"
                                    :class="contactLink"
                                >
                                    <bdi dir="ltr">{{ contact.email }}</bdi>
                                </a>
                            </dd>
                        </div>
                        <div
                            v-if="contact.address || contact.map_url"
                            class="flex flex-col gap-1"
                        >
                            <dt class="flex items-center gap-2 font-bold">
                                <MapPin class="size-5" aria-hidden="true" />
                                العنوان
                            </dt>
                            <dd v-if="contact.address">
                                {{ contact.address }}
                            </dd>
                            <dd v-if="contact.map_url">
                                <a
                                    :href="contact.map_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :class="contactLink"
                                >
                                    افتح الموقع على الخريطة
                                </a>
                            </dd>
                        </div>
                        <div
                            v-if="contact.working_hours"
                            class="flex flex-col gap-1"
                        >
                            <dt class="flex items-center gap-2 font-bold">
                                <Clock class="size-5" aria-hidden="true" />
                                مواعيد العمل
                            </dt>
                            <dd class="whitespace-pre-line">
                                {{ contact.working_hours }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </section>
        </main>

        <footer
            class="border-t-1 border-hospital-border px-5 py-6 text-center text-base text-hospital-text-2 dark:border-slate-800 dark:text-slate-300"
        >
            © {{ new Date().getFullYear() }} {{ seo.title }}
        </footer>
    </div>
</template>
