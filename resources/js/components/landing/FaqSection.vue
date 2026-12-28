<script setup lang="ts">
import { ChevronDown } from 'lucide-vue-next';
import { computed } from 'vue';
import type { LandingService } from './types';
import { container, focusRing, sectionHeading } from './ui';

const props = defineProps<{
    services: LandingService[];
    canContact: boolean;
}>();

const offers = (department: string): boolean =>
    props.services.some(({ value }) => value === department);

const questions = computed(() => [
    ...(props.canContact
        ? [
              {
                  question: 'كيف أحجز موعدًا؟',
                  answer: 'تواصل معنا بإحدى الوسائل الموجودة في أسفل الصفحة، واذكر اسمك وسبب الزيارة لنحدد معك الموعد.',
              },
          ]
        : []),
    ...(offers('lasik')
        ? [
              {
                  question: 'هل يناسبني الليزك؟',
                  answer: 'لا يمكن معرفة ذلك قبل الكشف. يفحص الطبيب عينيك وسمك القرنية وشكلها وثبات مقاس النظر، ثم يخبرك إن كان الإجراء مناسبًا لك.',
              },
              {
                  question: 'أرتدي عدسات لاصقة، هل أوقفها قبل فحوصات الليزك؟',
                  answer: 'غالبًا نعم، لأن العدسات تؤثر مؤقتًا في شكل القرنية. تختلف المدة حسب نوع العدسة، فاسأل المركز قبل موعدك.',
              },
          ]
        : []),
    ...(offers('pentacam')
        ? [
              {
                  question: 'هل فحص البنتكام مؤلم؟',
                  answer: 'لا. هو تصوير لا يلامس العين، وكل المطلوب أن تثبّت نظرك على نقطة لثوانٍ.',
              },
          ]
        : []),
    {
        question: 'متى أذهب إلى الطوارئ فورًا؟',
        answer: 'إذا فقدت النظر فجأة، أو أصيبت عينك، أو دخلتها مادة كيميائية، أو ظهرت ومضات وأجسام عائمة كثيرة فجأة، فاذهب إلى أقرب طوارئ فورًا. وفي حالة المادة الكيميائية، اغسل عينك أولًا بماء نظيف وفير.',
    },
]);
</script>

<template>
    <section id="faq" aria-labelledby="faq-heading" class="scroll-mt-18">
        <div
            :class="container"
            class="grid gap-8 py-16 md:py-24 lg:grid-cols-[1fr_2fr] lg:gap-16"
        >
            <h2 id="faq-heading" :class="sectionHeading">أسئلة شائعة</h2>
            <div
                class="divide-y divide-hospital-border border-y border-hospital-border dark:divide-slate-800 dark:border-slate-800"
            >
                <details
                    v-for="item in questions"
                    :key="item.question"
                    name="landing-faq"
                    class="group"
                >
                    <summary
                        :class="focusRing"
                        class="flex min-h-16 cursor-pointer list-none items-center justify-between gap-4 rounded-md py-4 text-lg font-bold hover:text-hospital-primary md:text-xl dark:hover:text-sky-300 [&::-webkit-details-marker]:hidden"
                    >
                        {{ item.question }}
                        <ChevronDown
                            class="size-6 shrink-0 text-hospital-primary transition-transform group-open:rotate-180 motion-reduce:transition-none dark:text-sky-300"
                            aria-hidden="true"
                        />
                    </summary>
                    <p
                        class="max-w-[65ch] pb-6 leading-loose text-pretty text-hospital-text-2 dark:text-slate-300"
                    >
                        {{ item.answer }}
                    </p>
                </details>
            </div>
        </div>
    </section>
</template>
