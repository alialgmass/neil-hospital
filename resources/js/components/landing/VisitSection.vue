<script setup lang="ts">
import { computed } from 'vue';
import { container, sectionHeading } from './ui';

const props = defineProps<{ canContact: boolean; hasTests: boolean }>();

const steps = computed(() => [
    props.canContact
        ? {
              title: 'تواصل معنا',
              text: 'اشرح لنا سبب الزيارة، ونتفق معك على الموعد المناسب.',
          }
        : {
              title: 'سجّل بياناتك',
              text: 'ابدأ من الاستقبال بتسجيل بياناتك وسبب الزيارة.',
          },
    {
        title: 'الكشف',
        text: 'يسمع الطبيب شكواك ويفحص عينيك.',
    },
    ...(props.hasTests
        ? [
              {
                  title: 'الفحوصات عند الحاجة',
                  text: 'إذا احتاج الطبيب إلى تفاصيل أكثر، يطلب الفحص المناسب لحالتك.',
              },
          ]
        : []),
    {
        title: 'خطة العلاج',
        text: 'يشرح لك الطبيب النتيجة والخطوة التالية: علاج أو إجراء أو متابعة.',
    },
]);

const toBring = [
    'نظارتك الحالية أو عبوة عدساتك اللاصقة',
    'التقارير والفحوصات السابقة إن وُجدت',
    'أسماء الأدوية والقطرات التي تستخدمها',
];
</script>

<template>
    <section
        id="visit"
        aria-labelledby="visit-heading"
        class="scroll-mt-18 border-y border-hospital-border bg-hospital-surface dark:border-slate-800 dark:bg-slate-900"
    >
        <div
            :class="container"
            class="grid gap-12 py-16 md:py-24 lg:grid-cols-[3fr_2fr] lg:gap-20"
        >
            <div class="flex flex-col gap-10">
                <h2 id="visit-heading" :class="sectionHeading">
                    كيف تتم زيارتك؟
                </h2>
                <ol>
                    <li
                        v-for="(step, index) in steps"
                        :key="step.title"
                        class="relative flex gap-5 pb-8 last:pb-0"
                    >
                        <span
                            v-if="index < steps.length - 1"
                            aria-hidden="true"
                            class="absolute start-6 top-12 bottom-0 w-px bg-hospital-border dark:bg-slate-700"
                        ></span>
                        <span
                            aria-hidden="true"
                            class="flex size-12 shrink-0 items-center justify-center rounded-full bg-hospital-primary text-xl font-bold text-white"
                            >{{ index + 1 }}</span
                        >
                        <div class="flex flex-col gap-1 pt-1.5">
                            <h3 class="text-xl font-bold">{{ step.title }}</h3>
                            <p
                                class="leading-relaxed text-pretty text-hospital-text-2 dark:text-slate-300"
                            >
                                {{ step.text }}
                            </p>
                        </div>
                    </li>
                </ol>
            </div>

            <div
                class="flex flex-col gap-5 self-start rounded-2xl bg-hospital-accent-pale p-7 md:p-9 dark:bg-teal-950"
            >
                <h3 class="text-2xl font-bold">أحضر معك</h3>
                <ul class="flex flex-col gap-4">
                    <li
                        v-for="item in toBring"
                        :key="item"
                        class="flex gap-3 leading-relaxed"
                    >
                        <span
                            aria-hidden="true"
                            class="mt-3 size-2 shrink-0 rounded-full bg-teal-700 dark:bg-teal-300"
                        ></span>
                        {{ item }}
                    </li>
                </ul>
                <p
                    class="border-t-1 border-teal-700/25 pt-5 leading-relaxed text-pretty dark:border-teal-300/25"
                >
                    قد يحتاج الكشف إلى قطرة توسّع حدقة العين وتشوّش الرؤية لعدة
                    ساعات، فالأفضل أن يرافقك أحد وألا تقود بعدها.
                </p>
            </div>
        </div>
    </section>
</template>
