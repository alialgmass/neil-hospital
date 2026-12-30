<script setup lang="ts">
import { computed } from 'vue';
import type { HmsContent } from './content';
import { company, productName } from './content';
import HmsLogo from './HmsLogo.vue';
import { container } from './ui';

const props = defineProps<{ t: HmsContent }>();

/** Entries without a real value yet show as "to be added" instead of a dead link. */
const columns = computed(() => {
    const { footer, nav, audience } = props.t;

    return [
        { title: footer.product, items: nav.items.slice(0, 4).filter((item) => item.href !== '#solutions') },
        { title: footer.solutions, items: audience.items.map((item) => ({ href: '#solutions', label: item.title })) },
        {
            title: footer.company,
            items: [
                nav.items[4],
                { href: company.privacyUrl, label: footer.privacy },
                { href: company.termsUrl, label: footer.terms },
                { href: company.linkedinUrl, label: footer.linkedin },
                { href: company.xUrl, label: footer.x },
            ],
        },
        {
            title: footer.contact,
            items: [
                { href: company.phone && `tel:${company.phone.replace(/[^\d+]/g, '')}`, label: footer.phone, value: company.phone },
                { href: company.email && `mailto:${company.email}`, label: footer.email, value: company.email },
                { href: null, label: footer.address, value: company.address },
            ],
        },
    ] as { title: string; items: { href: string | null; label: string; value?: string | null }[] }[];
});
</script>

<template>
    <footer class="bg-white pt-16 pb-8">
        <div :class="container">
            <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-6">
                <div class="sm:col-span-2">
                    <HmsLogo class="text-hms-blue" />
                    <p class="mt-4 max-w-xs leading-relaxed text-hms-muted">{{ t.footer.text }}</p>
                </div>
                <div v-for="column in columns" :key="column.title">
                    <h2 class="font-semibold text-hms-blue">{{ column.title }}</h2>
                    <ul class="mt-2">
                        <li v-for="item in column.items" :key="item.label">
                            <a v-if="item.href" :href="item.href" class="inline-flex min-h-11 items-center text-hms-ink hover:text-hms-teal-dark hover:underline">
                                <bdi>{{ item.value ?? item.label }}</bdi>
                            </a>
                            <span v-else class="flex min-h-11 flex-col justify-center text-hms-muted">
                                {{ item.value ?? item.label }}<span v-if="!item.value" class="text-xs">{{ t.footer.pending }}</span>
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
            <p class="mt-12 border-t-1 border-hms-line pt-6 text-sm text-hms-muted">© {{ new Date().getFullYear() }} {{ productName }}. {{ t.footer.rights }}.</p>
        </div>
    </footer>
</template>
