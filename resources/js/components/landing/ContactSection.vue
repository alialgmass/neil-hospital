<script setup lang="ts">
import { Clock, Mail, MapPin, MessageCircle, Phone } from 'lucide-vue-next';
import { computed } from 'vue';
import type { Component } from 'vue';
import type { LandingContact } from './types';
import {
    callTone,
    container,
    focusRing,
    phoneLink,
    sectionHeading,
    whatsappLink,
    whatsappTone,
} from './ui';

const props = defineProps<{ contact: LandingContact; canContact: boolean }>();

type ContactItem = {
    label: string;
    icon: Component;
    value?: string | null;
    href?: string;
    action?: string;
    ltr?: boolean;
    external?: boolean;
    tone?: 'call' | 'whatsapp';
};

const tones = {
    plain: 'border-hms-line bg-white [&>svg]:text-hms-blue',
    call: callTone,
    whatsapp: whatsappTone,
};

const items = computed<ContactItem[]>(() => {
    const { phone, email, address, map_url, working_hours } = props.contact;
    const phoneHref = phoneLink(props.contact);
    const whatsappHref = whatsappLink(props.contact);
    const list: ContactItem[] = [];

    if (phone) {
        list.push({
            label: 'الهاتف',
            icon: Phone,
            value: phone,
            href: phoneHref ?? undefined,
            ltr: phoneHref !== null,
            tone: phoneHref !== null ? 'call' : undefined,
        });
    }

    if (whatsappHref) {
        list.push({
            label: 'واتساب',
            icon: MessageCircle,
            action: 'ابدأ محادثة على واتساب',
            href: whatsappHref,
            external: true,
            tone: 'whatsapp',
        });
    }

    if (address || map_url) {
        list.push({
            label: 'العنوان',
            icon: MapPin,
            value: address,
            action: map_url ? 'افتح الموقع على الخريطة' : undefined,
            href: map_url ?? undefined,
            external: true,
        });
    }

    if (working_hours) {
        list.push({
            label: 'مواعيد العمل',
            icon: Clock,
            value: working_hours,
        });
    }

    if (email) {
        list.push({
            label: 'البريد الإلكتروني',
            icon: Mail,
            value: email,
            href: `mailto:${email}`,
            ltr: true,
        });
    }

    return list;
});
</script>

<template>
    <section
        id="contact"
        aria-labelledby="contact-heading"
        class="scroll-mt-18"
    >
        <div
            :class="container"
            class="grid gap-8 py-16 md:py-24 lg:grid-cols-[1fr_2fr] lg:gap-16"
        >
            <div class="flex flex-col gap-3">
                <h2 id="contact-heading" :class="sectionHeading">تواصل معنا</h2>
                <p
                    v-if="canContact"
                    class="leading-relaxed text-pretty text-hms-muted"
                >
                    للحجز أو الاستفسار قبل زيارتك.
                </p>
            </div>
            <ul
                class="grid gap-4 sm:grid-cols-2 sm:[&>li:last-child:nth-child(odd)]:col-span-2"
            >
                <li v-for="item in items" :key="item.label" class="min-w-0">
                    <component
                        :is="item.href ? 'a' : 'div'"
                        :href="item.href"
                        :target="item.external ? '_blank' : undefined"
                        :rel="item.external ? 'noopener noreferrer' : undefined"
                        :class="[tones[item.tone ?? 'plain'], focusRing]"
                        class="flex h-full min-h-28 items-center gap-4 rounded-xl border p-6"
                    >
                        <component
                            :is="item.icon"
                            class="size-7 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="flex min-w-0 flex-col">
                            <span class="font-bold">{{ item.label }}</span>
                            <span
                                v-if="item.value"
                                class="whitespace-pre-line"
                                :class="{
                                    'text-2xl font-bold': item.tone === 'call',
                                }"
                            >
                                <bdi
                                    v-if="item.ltr"
                                    dir="ltr"
                                    class="wrap-anywhere"
                                    :class="{
                                        'font-semibold text-hms-blue underline underline-offset-4':
                                            !item.tone,
                                    }"
                                    >{{ item.value }}</bdi
                                >
                                <template v-else>{{ item.value }}</template>
                            </span>
                            <span
                                v-if="item.action"
                                class="font-semibold underline underline-offset-4"
                                :class="{
                                    'text-hms-blue': !item.tone,
                                }"
                                >{{ item.action }}</span
                            >
                        </span>
                    </component>
                </li>
            </ul>
        </div>
    </section>
</template>
