<script lang="ts">
export type Intent = 'demo' | 'sales';
</script>

<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, LoaderCircle } from 'lucide-vue-next';
import { nextTick, ref, useTemplateRef, watch } from 'vue';
import { store } from '@/routes/hms/demo-requests';
import type { HmsContent, Locale } from './content';
import { buttonPrimary, buttonSecondary } from './ui';

const props = defineProps<{ t: HmsContent['form']; locale: Locale; intent: Intent }>();

const form = useForm({
    full_name: '',
    organization_name: '',
    job_title: '',
    phone: '',
    email: '',
    organization_type: '',
    message: '',
    website: '',
});

/** Short text fields, in reading order. */
const fields = [
    { name: 'full_name', type: 'text', autocomplete: 'name', max: 120 },
    { name: 'job_title', type: 'text', autocomplete: 'organization-title', max: 120 },
    { name: 'organization_name', type: 'text', autocomplete: 'organization', max: 160 },
    { name: 'phone', type: 'tel', autocomplete: 'tel', max: 30 },
    { name: 'email', type: 'email', autocomplete: 'email', max: 160 },
] as const;

const sent = ref(false);
const failure = ref<'tooMany' | 'failed' | null>(null);
const root = useTemplateRef<HTMLElement>('root');
const confirmation = useTemplateRef<HTMLElement>('confirmation');

const control =
    'block min-h-12 w-full rounded-lg border border-hms-muted/50 bg-white px-3.5 py-2.5 text-base text-hms-ink outline-none focus:border-hms-teal-dark focus:ring-3 focus:ring-hms-teal/30 aria-invalid:border-red-700';

function focusFirstField(): void {
    root.value?.querySelector<HTMLElement>('input:not([tabindex="-1"])')?.focus();
}

function fail(reason: 'tooMany' | 'failed'): false {
    failure.value = reason;

    return false;
}

function submit(): void {
    failure.value = null;
    form.transform((data) => ({ ...data, intent: props.intent, locale: props.locale })).post(store.url(), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: async () => {
            sent.value = true;
            form.reset();
            await nextTick();
            confirmation.value?.focus();
        },
        onError: async () => {
            await nextTick();
            root.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
        },
        onHttpException: (response) => fail(response.status === 429 ? 'tooMany' : 'failed'),
        onNetworkError: () => fail('failed'),
    });
}

// Messages come from the server in the language they were requested in.
watch(
    () => props.locale,
    () => form.clearErrors(),
);

// Asking again after a request was sent brings the form back.
watch(
    () => props.intent,
    () => {
        sent.value = false;
    },
);

defineExpose({ focusFirstField });
</script>

<template>
    <div ref="root" class="rounded-2xl bg-white p-5 text-hms-ink sm:p-8">
        <div v-if="sent" ref="confirmation" role="status" tabindex="-1" class="flex h-full min-h-80 flex-col items-center justify-center text-center outline-none">
            <CircleCheck class="size-14 text-hms-teal-dark" stroke-width="1.5" aria-hidden="true" />
            <h3 class="mt-5 text-2xl font-bold text-hms-blue">{{ t.successTitle }}</h3>
            <p class="mt-2 max-w-sm leading-relaxed text-hms-muted">{{ t.successText }}</p>
            <button type="button" :class="buttonSecondary" class="mt-7 cursor-pointer" @click="sent = false">{{ t.again }}</button>
        </div>

        <form v-else novalidate @submit.prevent="submit">
            <h3 class="text-2xl font-bold text-hms-blue">{{ intent === 'demo' ? t.demoTitle : t.salesTitle }}</h3>
            <p class="mt-1.5 text-hms-muted">{{ t.required }}</p>

            <div class="mt-6 grid gap-x-4 gap-y-5 sm:grid-cols-2">
                <div v-for="field in fields" :key="field.name">
                    <label :for="`hms-${field.name}`" class="mb-1.5 block font-medium">{{ t[field.name] }}</label>
                    <input
                        :id="`hms-${field.name}`"
                        v-model="form[field.name]"
                        :type="field.type"
                        :name="field.name"
                        :autocomplete="field.autocomplete"
                        :maxlength="field.max"
                        :dir="field.type === 'text' ? 'auto' : 'ltr'"
                        :class="[control, locale === 'ar' ? 'text-right' : 'text-left']"
                        required
                        :aria-invalid="form.errors[field.name] ? true : undefined"
                        :aria-describedby="form.errors[field.name] ? `hms-${field.name}-error` : undefined"
                    />
                    <p v-if="form.errors[field.name]" :id="`hms-${field.name}-error`" class="mt-1.5 text-sm font-medium text-red-700">{{ form.errors[field.name] }}</p>
                </div>
                <div>
                    <label for="hms-organization_type" class="mb-1.5 block font-medium">{{ t.organization_type }}</label>
                    <select
                        id="hms-organization_type"
                        v-model="form.organization_type"
                        name="organization_type"
                        :class="control"
                        required
                        :aria-invalid="form.errors.organization_type ? true : undefined"
                        :aria-describedby="form.errors.organization_type ? 'hms-organization_type-error' : undefined"
                    >
                        <option value="" disabled>{{ t.choose }}</option>
                        <option v-for="(label, value) in t.types" :key="value" :value="value">{{ label }}</option>
                    </select>
                    <p v-if="form.errors.organization_type" id="hms-organization_type-error" class="mt-1.5 text-sm font-medium text-red-700">
                        {{ form.errors.organization_type }}
                    </p>
                </div>
                <div class="sm:col-span-2">
                    <label for="hms-message" class="mb-1.5 block font-medium">{{ t.message }}</label>
                    <textarea
                        id="hms-message"
                        v-model="form.message"
                        name="message"
                        rows="3"
                        maxlength="2000"
                        :class="control"
                        :aria-invalid="form.errors.message ? true : undefined"
                        :aria-describedby="form.errors.message ? 'hms-message-error' : undefined"
                    />
                    <p v-if="form.errors.message" id="hms-message-error" class="mt-1.5 text-sm font-medium text-red-700">{{ form.errors.message }}</p>
                </div>
                <div class="hidden" aria-hidden="true">
                    <input v-model="form.website" type="text" name="website" tabindex="-1" autocomplete="off" />
                </div>
            </div>

            <p v-if="failure" role="alert" class="mt-5 flex gap-2.5 rounded-lg bg-red-50 px-4 py-3 text-red-900">
                <CircleAlert class="mt-0.5 size-5 shrink-0" aria-hidden="true" />{{ t[failure] }}
            </p>

            <button type="submit" :class="buttonPrimary" class="mt-6 w-full cursor-pointer disabled:cursor-wait disabled:opacity-75" :disabled="form.processing">
                <LoaderCircle v-if="form.processing" class="size-5 animate-spin" aria-hidden="true" />
                {{ form.processing ? t.sending : intent === 'demo' ? t.submitDemo : t.submitSales }}
            </button>
        </form>
    </div>
</template>
