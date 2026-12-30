<script setup lang="ts">
import { computed, ref } from 'vue'
import type { PowerRange } from './types'
import { formatPower } from './types'

/**
 * Click-to-count lens power grid: each click on a power adds one lens,
 * the red badge removes one. v-model is { "21.50": 2, ... }.
 * With `available` set, only those powers are shown (issue / exchange-out).
 */
const props = defineProps<{
    range: PowerRange
    available?: Record<string, number>
    single?: boolean
}>()

const model = defineModel<Record<string, number>>({ required: true })

const sign = ref<'+' | '-'>('+')
const halves = ref(true)
const quickFrom = ref('')
const quickTo = ref('')
const quickQty = ref(1)

const key = (p: number) => p.toFixed(2)

const powers = computed<number[]>(() => {
    if (props.available) {
        return Object.keys(props.available).map(Number).sort((a, b) => a - b)
    }

    const list: number[] = []
    const step = halves.value ? props.range.step : Math.max(1, props.range.step)

    for (let p = props.range.min; p <= props.range.max + 0.0001; p += step) {
        const v = Math.round(p * 100) / 100

        if ((sign.value === '+' && v >= 0) || (sign.value === '-' && v < 0)) {
            list.push(v)
        }
    }

    return sign.value === '-' ? list.reverse() : list
})

const allPowers = computed(() => {
    const list: number[] = []

    for (let p = props.range.min; p <= props.range.max + 0.0001; p += props.range.step) {
        list.push(Math.round(p * 100) / 100)
    }

    return list
})

const total = computed(() => Object.values(model.value).reduce((s, q) => s + q, 0))

function add(p: number) {
    const k = key(p)
    const current = model.value[k] ?? 0

    if (props.available && current >= (props.available[k] ?? 0)) {
        return
    }

    model.value = props.single ? { [k]: 1 } : { ...model.value, [k]: current + 1 }
}

function remove(p: number) {
    const k = key(p)
    const next = { ...model.value }

    if ((next[k] ?? 0) <= 1) {
        delete next[k]
    } else {
        next[k] -= 1
    }

    model.value = next
}

function quickFill() {
    if (quickFrom.value === '' || quickTo.value === '') {
        return
    }

    const [a, b] = [Number(quickFrom.value), Number(quickTo.value)].sort((x, y) => x - y)
    const next = { ...model.value }

    allPowers.value.filter((p) => p >= a && p <= b).forEach((p) => {
        next[key(p)] = (next[key(p)] ?? 0) + quickQty.value
    })

    model.value = next
}
</script>

<template>
    <div>
        <div v-if="!available" class="mb-2 flex flex-wrap items-center gap-3">
            <div class="inline-flex overflow-hidden rounded-lg border border-hospital-border">
                <button type="button" class="px-5 py-1.5 font-bold" :class="sign === '+' ? 'bg-hospital-primary text-white' : 'text-hospital-text-2'" @click="sign = '+'">موجب +</button>
                <button type="button" class="px-5 py-1.5 font-bold" :class="sign === '-' ? 'bg-hospital-primary text-white' : 'text-hospital-text-2'" @click="sign = '-'">سالب −</button>
            </div>
            <label class="flex items-center gap-1 text-sm"><input v-model="halves" type="checkbox" /> أنصاف (.50)</label>
            <span class="ms-auto text-sm font-bold text-hospital-primary">{{ total }} عدسة</span>
        </div>

        <div v-if="!available && !single" class="mb-2 flex flex-wrap items-center gap-2 rounded-lg bg-hospital-bg p-2 text-sm">
            ⚡ تعبئة سريعة: من
            <select v-model="quickFrom" class="input-field !w-24 !py-1">
                <option value="" />
                <option v-for="p in allPowers" :key="p" :value="p">{{ formatPower(p) }}</option>
            </select>
            إلى
            <select v-model="quickTo" class="input-field !w-24 !py-1">
                <option value="" />
                <option v-for="p in allPowers" :key="p" :value="p">{{ formatPower(p) }}</option>
            </select>
            كمية
            <select v-model.number="quickQty" class="input-field !w-16 !py-1">
                <option v-for="q in [1, 2, 3, 4, 5, 10]" :key="q" :value="q">{{ q }}</option>
            </select>
            <button type="button" class="btn-primary !px-3 !py-1 text-xs" @click="quickFill">املأ</button>
            <button type="button" class="btn-secondary !px-3 !py-1 text-xs" @click="model = {}">مسح الكل</button>
        </div>

        <div class="grid max-h-80 grid-cols-[repeat(auto-fill,minmax(76px,1fr))] gap-1.5 overflow-y-auto rounded-xl border border-hospital-border bg-hospital-bg p-2">
            <div
                v-for="p in powers"
                :key="p"
                class="relative cursor-pointer select-none rounded-lg border-[1.5px] bg-white px-1 pb-1.5 pt-2 text-center transition hover:border-hospital-primary"
                :class="model[key(p)] ? 'border-hospital-primary bg-hospital-primary-pale' : 'border-hospital-border'"
                @click="add(p)"
            >
                <div dir="ltr" class="font-mono text-sm font-bold">{{ formatPower(p) }}</div>
                <div v-if="available" class="text-[10px] text-hospital-success">متاح {{ available[key(p)] }}</div>
                <span v-if="model[key(p)]" class="absolute -left-2 -top-2 h-[22px] min-w-[22px] rounded-full bg-hospital-primary px-1 text-xs font-bold leading-[22px] text-white">{{ model[key(p)] }}</span>
                <button
                    v-if="model[key(p)]"
                    type="button"
                    class="absolute -right-2 -top-2 h-5 w-5 rounded-full bg-hospital-danger text-sm leading-[18px] text-white"
                    @click.stop="remove(p)"
                >
                    −
                </button>
            </div>
            <div v-if="!powers.length" class="col-span-full py-6 text-center text-hospital-text-3">مفيش باورات</div>
        </div>
    </div>
</template>
