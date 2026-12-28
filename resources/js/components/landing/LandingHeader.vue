<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Eye, Menu, Phone, X } from 'lucide-vue-next';
import { computed, onMounted, ref, useTemplateRef } from 'vue';
import { dashboard, login } from '@/routes';
import type { LandingSection } from './types';
import { callTone, container, focusRing } from './ui';

defineProps<{
    name: string;
    sections: LandingSection[];
    phoneHref: string | null;
}>();

const page = usePage();
const logoUrl = computed(() => page.props.settings.hospital_logo_url);
const account = computed(() =>
    page.props.auth.user
        ? { href: dashboard(), label: 'لوحة التحكم' }
        : { href: login(), label: 'تسجيل الدخول' },
);

const logo = useTemplateRef<HTMLImageElement>('logo');
const logoFailed = ref(false);

// A server-rendered image can fail before the error listener is attached.
onMounted(() => {
    if (logo.value?.complete && logo.value.naturalWidth === 0) {
        logoFailed.value = true;
    }
});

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
    <header
        class="sticky top-0 z-20 border-b border-hospital-border bg-hospital-surface dark:border-slate-800 dark:bg-slate-900"
        @keydown.esc="closeWithKeyboard"
    >
        <div
            :class="container"
            class="flex min-h-18 items-center justify-between gap-4 py-2"
        >
            <a
                href="#top"
                :class="focusRing"
                class="flex min-h-11 min-w-0 items-center gap-3 rounded-md"
            >
                <img
                    v-if="logoUrl && !logoFailed"
                    ref="logo"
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
                    >{{ name }}</span
                >
            </a>

            <nav aria-label="أقسام الصفحة" class="hidden lg:block">
                <ul class="flex items-center gap-1">
                    <li v-for="section in sections" :key="section.id">
                        <a
                            :href="`#${section.id}`"
                            :class="focusRing"
                            class="inline-flex min-h-11 items-center rounded-md px-3 text-base font-medium hover:bg-hospital-primary-pale hover:text-hospital-primary dark:hover:bg-slate-800 dark:hover:text-sky-300"
                            >{{ section.label }}</a
                        >
                    </li>
                </ul>
            </nav>

            <div class="flex shrink-0 items-center gap-4">
                <Link
                    :href="account.href"
                    :class="focusRing"
                    class="hidden min-h-11 items-center rounded-md text-base font-medium text-hospital-text-2 underline underline-offset-4 hover:text-hospital-primary sm:inline-flex dark:text-slate-100 dark:hover:text-sky-300"
                    >{{ account.label }}</Link
                >
                <a
                    v-if="phoneHref"
                    :href="phoneHref"
                    :class="[callTone, focusRing]"
                    class="hidden min-h-11 items-center gap-2 rounded-lg border px-5 text-base font-bold sm:inline-flex"
                >
                    <Phone class="size-4.5" aria-hidden="true" />
                    اتصل بنا
                </a>
                <button
                    ref="toggle"
                    type="button"
                    :class="focusRing"
                    class="inline-flex size-11 items-center justify-center rounded-md hover:bg-hospital-primary-pale lg:hidden dark:hover:bg-slate-800"
                    :aria-expanded="open"
                    aria-controls="landing-menu"
                    :aria-label="open ? 'إغلاق القائمة' : 'فتح القائمة'"
                    @click="open = !open"
                >
                    <component
                        :is="open ? X : Menu"
                        class="size-6"
                        aria-hidden="true"
                    />
                </button>
            </div>
        </div>

        <nav
            v-if="open"
            id="landing-menu"
            aria-label="أقسام الصفحة"
            class="absolute inset-x-0 top-full max-h-[calc(100dvh-4.5rem)] overflow-y-auto border-b border-hospital-border bg-hospital-surface shadow-xl shadow-slate-950/10 lg:hidden dark:border-slate-800 dark:bg-slate-900"
        >
            <ul
                :class="container"
                class="divide-y divide-hospital-border py-2 dark:divide-slate-800"
            >
                <li v-for="section in sections" :key="section.id">
                    <a
                        :href="`#${section.id}`"
                        :class="focusRing"
                        class="flex min-h-13 items-center text-lg font-medium"
                        @click="open = false"
                        >{{ section.label }}</a
                    >
                </li>
                <li class="sm:hidden">
                    <Link
                        :href="account.href"
                        :class="focusRing"
                        class="flex min-h-13 items-center text-lg font-medium text-hospital-primary dark:text-sky-300"
                        >{{ account.label }}</Link
                    >
                </li>
            </ul>
        </nav>
    </header>
</template>
