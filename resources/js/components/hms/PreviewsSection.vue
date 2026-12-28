<script setup lang="ts">
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import type { HmsContent, Locale } from './content';
import AppointmentsPreview from './previews/AppointmentsPreview.vue';
import ExecutivePreview from './previews/ExecutivePreview.vue';
import FinancePreview from './previews/FinancePreview.vue';
import PatientPreview from './previews/PatientPreview.vue';
import PreviewFrame from './previews/PreviewFrame.vue';
import SectionHeading from './SectionHeading.vue';
import { container } from './ui';

defineProps<{ t: HmsContent; locale: Locale }>();

/** `nav` is the highlighted entry in the mock sidebar. */
const tabs = [
    { key: 'executive', nav: 0, component: ExecutivePreview },
    { key: 'patient', nav: 2, component: PatientPreview },
    { key: 'finance', nav: 4, component: FinancePreview },
    { key: 'appointments', nav: 1, component: AppointmentsPreview },
] as const;
</script>

<template>
    <section class="py-18 sm:py-24">
        <div :class="container">
            <SectionHeading :title="t.previews.title" :text="t.previews.text" />
            <TabsRoot default-value="executive" :dir="locale === 'ar' ? 'rtl' : 'ltr'" class="mt-10">
                <TabsList :aria-label="t.previews.title" class="grid grid-cols-2 gap-1 rounded-xl border border-hms-line bg-white p-1 sm:inline-flex">
                    <TabsTrigger
                        v-for="tab in tabs"
                        :key="tab.key"
                        :value="tab.key"
                        class="min-h-11 cursor-pointer rounded-lg px-5 font-semibold text-hms-muted transition-colors hover:text-hms-blue focus-visible:outline-2 focus-visible:outline-hms-teal data-[state=active]:bg-hms-blue data-[state=active]:text-white"
                        >{{ t.previews.tabs[tab.key] }}</TabsTrigger
                    >
                </TabsList>
                <TabsContent v-for="tab in tabs" :key="tab.key" :value="tab.key" class="mt-5 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-hms-teal">
                    <PreviewFrame :t="t" :title="t.mock[tab.key].title" :active="tab.nav">
                        <component :is="tab.component" :t="t.mock[tab.key] as never" />
                    </PreviewFrame>
                </TabsContent>
            </TabsRoot>
        </div>
    </section>
</template>
