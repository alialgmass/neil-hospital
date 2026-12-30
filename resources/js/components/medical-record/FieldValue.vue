<script setup lang="ts">
import { computed } from 'vue';
import type { FieldDef } from '@/types/medical-record';

const props = defineProps<{
    field: FieldDef;
    value: unknown;
    reference?: string | number | null;
}>();

const checklistLabels: Record<string, string> = {
    done: '✓ تم',
    not_done: '✗ لم يتم',
    na: 'لا ينطبق',
};

const text = computed<string>(() => {
    const { field, value } = props;

    if (field.type === 'reference') {
        return props.reference == null ? '—' : String(props.reference);
    }

    if (value === null || value === undefined || value === '') {
        return '—';
    }

    if (field.type === 'boolean') {
        return value ? '✓' : '✗';
    }

    if (field.type === 'choice') {
        return field.options[String(value)] ?? String(value);
    }

    if (field.type === 'multi' && Array.isArray(value)) {
        return (
            value
                .map((v) => field.options[String(v)] ?? String(v))
                .join('، ') || '—'
        );
    }

    return String(value);
});

const rows = computed<Record<string, unknown>[]>(() =>
    Array.isArray(props.value)
        ? (props.value as Record<string, unknown>[])
        : [],
);

const checklist = computed<Record<string, string>>(() =>
    props.value &&
    typeof props.value === 'object' &&
    !Array.isArray(props.value)
        ? (props.value as Record<string, string>)
        : {},
);
</script>

<template>
    <div
        class="print-field"
        :class="
            field.type === 'table' || field.type === 'checklist'
                ? 'col-span-2'
                : ''
        "
    >
        <span class="font-semibold">{{ field.label }}:</span>

        <table v-if="field.type === 'table'" class="print-table mt-1">
            <thead>
                <tr>
                    <th v-for="column in field.columns" :key="column.key">
                        {{ column.label }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in rows" :key="index">
                    <td v-for="column in field.columns" :key="column.key">
                        <FieldValue
                            :field="{ ...column, label: '' }"
                            :value="row[column.key]"
                            class="inline"
                        />
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td :colspan="field.columns.length">—</td>
                </tr>
            </tbody>
        </table>

        <ul
            v-else-if="field.type === 'checklist'"
            class="mt-1 grid grid-cols-2 gap-x-4"
        >
            <li v-for="(label, item) in field.options" :key="item">
                {{ label }}:
                <b>{{ checklistLabels[checklist[String(item)]] ?? '—' }}</b>
            </li>
        </ul>

        <span v-else class="ms-1 whitespace-pre-line">{{ text }}</span>
    </div>
</template>
