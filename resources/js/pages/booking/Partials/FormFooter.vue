<script setup lang="ts">
interface Props {
    processing: boolean;
    isEditMode: boolean;
}

defineProps<Props>();

const emit = defineEmits<{
    (e: 'cancel'): void;
}>();
</script>

<template>
    <!-- Sticky so save/cancel stay visible while the modal body scrolls; offsets cancel Modal's body padding. -->
    <div class="sticky -bottom-5 z-10 -mx-6 -mb-5 mt-4 flex items-center justify-between border-t border-hospital-border bg-hospital-surface px-6 py-3 shadow-[0_-8px_16px_-12px_rgba(7,46,99,0.25)]">
        <div class="flex items-center gap-2">
            <div class="h-2 w-2 rounded-full bg-hospital-success" />
            <span class="text-xs text-hospital-text-3">
                عند السداد سيتم إنشاء الفاتورة أوتوماتيكياً
            </span>
        </div>
        <div class="flex items-center gap-2">
            <button
                type="button"
                class="rounded-lg border border-hospital-border px-4 py-2 text-sm font-medium text-hospital-text-2 transition-colors hover:bg-hospital-bg"
                @click="emit('cancel')"
            >
                إلغاء
            </button>
            <button
                type="submit"
                :disabled="processing"
                class="rounded-lg bg-hospital-primary px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-hospital-primary-light disabled:opacity-60"
            >
                {{ processing ? 'جارٍ الحفظ…' : '💾 حفظ الحجز' }}
            </button>
        </div>
    </div>
</template>