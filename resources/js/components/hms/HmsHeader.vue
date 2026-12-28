<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Languages, Menu, X } from 'lucide-vue-next';
import { computed, ref, useTemplateRef } from 'vue';
import { dashboard, login } from '@/routes';
import { show } from '@/routes/hms';
import type { HmsContent, Locale } from './content';
import HmsLogo from './HmsLogo.vue';
import { container } from './ui';

const props = defineProps<{ t: HmsContent; locale: Locale }>();
defineEmits<{ demo: [] }>();

const page = usePage();
const account = computed(() =>
    page.props.auth?.user ? { href: dashboard.url(), label: props.t.nav.dashboard } : { href: login.url(), label: props.t.nav.login },
);
const otherLocale = computed<Locale>(() => (props.locale === 'ar' ? 'en' : 'ar'));
const languageHref = computed(() => (otherLocale.value === 'ar' ? show.url() : show.url('en')));

const open = ref(false);
const toggle = useTemplateRef<HTMLButtonElement>('toggle');

function closeWithKeyboard(): void {
    if (open.value) {
        open.value = false;
        toggle.value?.focus();
    }
}
</script>

<template>
    <header class="sticky top-0 z-40 border-b border-hms-line bg-white" @keydown.esc="closeWithKeyboard">
        <div :class="container" class="flex h-18 items-center gap-6">
            <a href="#top" class="inline-flex min-h-11 items-center rounded-md text-hms-blue focus-visible:outline-3 focus-visible:outline-hms-teal"><HmsLogo /></a>

            <nav :aria-label="t.nav.label" class="hidden flex-1 justify-center xl:flex">
                <ul class="flex items-center gap-1">
                    <li v-for="item in t.nav.items" :key="item.href">
                        <a
                            :href="item.href"
                            class="rounded-md px-3 py-2.5 text-[15px] font-medium text-hms-ink hover:bg-hms-mint focus-visible:outline-2 focus-visible:outline-hms-teal"
                            >{{ item.label }}</a
                        >
                    </li>
                </ul>
            </nav>

            <div class="ms-auto flex items-center gap-1 sm:gap-2 xl:ms-0">
                <Link
                    :href="languageHref"
                    :lang="otherLocale"
                    preserve-scroll
                    preserve-state
                    class="inline-flex min-h-11 items-center gap-1.5 rounded-md px-2.5 text-[15px] font-medium text-hms-ink hover:bg-hms-mint focus-visible:outline-2 focus-visible:outline-hms-teal"
                >
                    <Languages class="size-4.5" aria-hidden="true" />{{ t.nav.otherLanguage }}
                </Link>
                <Link
                    :href="account.href"
                    class="hidden min-h-11 items-center rounded-md px-3 text-[15px] font-medium text-hms-ink hover:bg-hms-mint focus-visible:outline-2 focus-visible:outline-hms-teal md:inline-flex"
                    >{{ account.label }}</Link
                >
                <a
                    href="#contact"
                    class="hidden min-h-11 items-center rounded-lg bg-hms-teal-dark px-5 text-[15px] font-semibold text-white transition-colors hover:bg-hms-blue focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-hms-teal sm:inline-flex"
                    @click="$emit('demo')"
                    >{{ t.nav.demo }}</a
                >
                <button
                    ref="toggle"
                    type="button"
                    class="inline-flex size-11 items-center justify-center rounded-md text-hms-blue hover:bg-hms-mint focus-visible:outline-2 focus-visible:outline-hms-teal xl:hidden"
                    :aria-expanded="open"
                    aria-controls="hms-menu"
                    :aria-label="open ? t.nav.closeMenu : t.nav.openMenu"
                    @click="open = !open"
                >
                    <component :is="open ? X : Menu" class="size-6" aria-hidden="true" />
                </button>
            </div>
        </div>

        <Transition name="hms-menu">
            <nav
                v-if="open"
                id="hms-menu"
                :aria-label="t.nav.label"
                class="absolute inset-x-0 top-full max-h-[calc(100dvh-4.5rem)] overflow-y-auto border-b border-hms-line bg-white shadow-xl shadow-hms-blue/10 xl:hidden"
            >
                <ul :class="container" class="py-3">
                    <li v-for="item in t.nav.items" :key="item.href" class="border-b border-hms-line">
                        <a :href="item.href" class="flex min-h-13 items-center text-lg font-medium text-hms-ink" @click="open = false">{{ item.label }}</a>
                    </li>
                    <li class="grid grid-cols-2 gap-3 py-5">
                        <Link
                            :href="account.href"
                            class="inline-flex min-h-12 items-center justify-center rounded-lg border border-hms-blue/25 font-semibold text-hms-blue"
                            >{{ account.label }}</Link
                        >
                        <a
                            href="#contact"
                            class="inline-flex min-h-12 items-center justify-center rounded-lg bg-hms-teal-dark font-semibold text-white"
                            @click="
                                open = false;
                                $emit('demo');
                            "
                            >{{ t.nav.demo }}</a
                        >
                    </li>
                </ul>
            </nav>
        </Transition>
    </header>
</template>

<style scoped>
.hms-menu-enter-active,
.hms-menu-leave-active {
    transition:
        opacity 0.16s ease,
        translate 0.16s ease;
}

.hms-menu-enter-from,
.hms-menu-leave-to {
    opacity: 0;
    translate: 0 -8px;
}
</style>
