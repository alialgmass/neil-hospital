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
    <div class="flex shrink-0 items-center justify-between rounded-b-2xl border-t border-hospital-border bg-hospital-surface px-6 py-3">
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