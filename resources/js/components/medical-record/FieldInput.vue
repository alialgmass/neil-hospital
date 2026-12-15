<script setup lang="ts">
import { computed } from 'vue';
import type { FieldDef } from '@/types/medical-record';

defineProps<{
    field: FieldDef;
    disabled: boolean;
    reference?: string | number | null;
    error?: string;
    compact?: boolean;
}>();

const model = defineModel<unknown>();

const inputClass =
    'w-full rounded-lg border border-hospital-border bg-white px-3 py-1.5 text-sm focus:border-hospital-primary focus:outline-none disabled:bg-hospital-bg disabled:text-hospital-text-2';

const list = computed<string[]>(() =>
    Array.isArray(model.value) ? (model.value as string[]) : [],
);

const checklist = computed<Record<string, string>>(() =>
    model.value &&
    typeof model.value === 'object' &&
    !Array.isArray(model.value)
        ? (model.value as Record<string, string>)
        : {},
);

const rows = computed<Record<string, unknown>[]>(() =>
    Array.isArray(model.value)
        ? (model.value as Record<string, unknown>[])
        : [],
);

function toggle(option: string): void {
    model.value = list.value.includes(option)
        ? list.value.filter((v) => v !== option)
        : [...list.value, option];
}

function setChecklist(item: string, value: string): void {
    model.value = { ...checklist.value, [item]: value };
}

function addRow(): void {
    model.value = [...rows.value, {}];
}

function removeRow(index: number): void {
    model.value = rows.value.filter((_, i) => i !== index);
}

function setCell(index: number, key: string, value: unknown): void {
    model.value = rows.value.map((row, i) =>
        i === index ? { ...row, [key]: value } : row,
    );
}

const checklistValues: Record<string, string> = {
    done: 'تم',
    not_done: 'لم يتم',
    na: 'لا ينطبق',
};
</script>

<template>
    <div :class="field.type === 'table' ? 'md:col-span-2' : ''">
        <label
            v-if="!compact"
            class="mb-1 block text-xs font-medium text-hospital-text-2"
        >
            {{ field.label }}
            <span v-if="field.required" class="text-hospital-danger">*</span>
        </label>

        <div
            v-if="field.type === 'reference'"
            class="rounded-lg border border-dashed border-hospital-border bg-hospital-bg px-3 py-1.5 text-sm text-hospital-text-2"
            title="قيمة من سجل قائم — للعرض فقط"
        >
            {{ reference ?? '—' }}
        </div>

        <textarea
            v-else-if="field.type === 'textarea'"
            v-model="model as string"
            :disabled="disabled"
            rows="3"
            :class="inputClass"
        />

        <input
            v-else-if="['text', 'number', 'date', 'time'].includes(field.type)"
            v-model="model"
            :type="field.type === 'text' ? 'text' : field.type"
            :disabled="disabled"
            :class="inputClass"
        />

        <label
            v-else-if="field.type === 'boolean'"
            class="flex items-center gap-2 text-sm"
        >
            <input
                type="checkbox"
                :checked="Boolean(model)"
                :disabled="disabled"
                @change="model = ($event.target as HTMLInputElement).checked"
            />
            <span v-if="compact">{{ field.label }}</span>
        </label>

        <div
            v-else-if="field.type === 'choice'"
            class="flex flex-wrap gap-x-4 gap-y-1"
        >
            <label
                v-for="(label, value) in field.options"
                :key="value"
                class="flex items-center gap-1.5 text-sm"
            >
                <input
                    type="radio"
                    :value="value"
                    :checked="model === value"
                    :disabled="disabled"
                    @change="model = value"
                />
                {{ label }}
            </label>
        </div>

        <div
            v-else-if="field.type === 'multi'"
            class="flex flex-wrap gap-x-4 gap-y-1"
        >
            <label
                v-for="(label, value) in field.options"
                :key="value"
                class="flex items-center gap-1.5 text-sm"
            >
                <input
                    type="checkbox"
                    :checked="list.includes(String(value))"
                    :disabled="disabled"
                    @change="toggle(String(value))"
                />
                {{ label }}
            </label>
        </div>

        <div v-else-if="field.type === 'checklist'" class="space-y-1">
            <div
                v-for="(label, item) in field.options"
                :key="item"
                class="flex flex-wrap items-center justify-between gap-2 border-b border-hospital-border py-1 text-sm last:border-0"
            >
                <span>{{ label }}</span>
                <div class="flex gap-3">
                    <label
                        v-for="(valueLabel, value) in checklistValues"
                        :key="value"
                        class="flex items-center gap-1 text-xs"
                    >
                        <input
                            type="radio"
                            :name="`${field.key}-${item}`"
                            :checked="checklist[String(item)] === value"
                            :disabled="disabled"
                            @change="setChecklist(String(item), String(value))"
                        />
                        {{ valueLabel }}
                    </label>
                </div>
            </div>
        </div>

        <div v-else-if="field.type === 'table'" class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="bg-hospital-bg text-hospital-text-3">
                    <tr>
                        <th
                            v-for="column in field.columns"
                            :key="column.key"
                            class="p-1.5 text-start font-medium"
                        >
                            {{ column.label }}
                        </th>
                        <th v-if="!disabled" class="w-8" />
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(row, index) in rows"
                        :key="index"
                        class="border-t border-hospital-border"
                    >
                        <td
                            v-for="column in field.columns"
                            :key="column.key"
                            class="p-1 align-top"
                        >
                            <FieldInput
                                :field="column"
                                :disabled="disabled"
                                compact
                                :model-value="row[column.key]"
                                @update:model-value="
                                    setCell(index, column.key, $event)
                                "
                            />
                        </td>
                        <td v-if="!disabled" class="p-1 text-center">
                            <button
                                type="button"
                                class="text-hospital-danger"
                                title="حذف السطر"
                                @click="removeRow(index)"
                            >
                                ×
                            </button>
                        </td>
                    </tr>
                    <tr v-if="rows.length === 0">
                        <td
                            :colspan="field.columns.length + 1"
                            class="p-2 text-center text-hospital-text-3"
                        >
                            لا توجد سطور
                        </td>
                    </tr>
                </tbody>
            </table>
            <button
                v-if="!disabled"
                type="button"
                class="mt-1 text-xs text-hospital-primary"
                @click="addRow"
            >
                + إضافة سطر
            </button>
        </div>

        <p v-if="error" class="mt-1 text-xs text-hospital-danger">
            {{ error }}
        </p>
    </div>
</template>
