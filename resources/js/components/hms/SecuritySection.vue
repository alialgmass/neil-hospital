<script setup lang="ts">
import { Check, CircleDashed, Minus, ShieldCheck } from 'lucide-vue-next';
import type { HmsContent } from './content';
import { container } from './ui';

defineProps<{ t: HmsContent }>();
</script>

<template>
    <section class="bg-hms-blue py-18 text-white sm:py-24">
        <div :class="container" class="gap-14 lg:grid lg:grid-cols-2 lg:items-center">
            <div>
                <h2 class="text-3xl leading-tight font-bold text-balance sm:text-4xl sm:leading-tight">{{ t.security.title }}</h2>
                <p class="mt-4 text-lg leading-relaxed text-white/85">{{ t.security.text }}</p>
                <ul class="mt-9 space-y-5">
                    <li v-for="item in t.security.items" :key="item.title" class="flex gap-4">
                        <component
                            :is="item.status === 'available' ? ShieldCheck : CircleDashed"
                            class="mt-0.5 size-6 shrink-0"
                            :class="item.status === 'available' ? 'text-hms-teal' : 'text-white/70'"
                            aria-hidden="true"
                        />
                        <div>
                            <h3 class="font-semibold">{{ item.title }}</h3>
                            <p class="mt-0.5 text-white/80">{{ item.text }}</p>
                        </div>
                    </li>
                </ul>
            </div>
            <div class="mt-12 overflow-x-auto rounded-xl bg-white p-4 text-hms-ink sm:p-6 lg:mt-0">
                <table class="w-full text-sm sm:text-base">
                    <caption class="pb-4 text-start text-lg font-bold text-hms-blue">{{ t.security.matrix.title }}</caption>
                    <thead>
                        <tr class="text-hms-muted">
                            <th scope="col" class="py-3 text-start font-medium">{{ t.security.matrix.role }}</th>
                            <th v-for="area in t.security.matrix.areas" :key="area" scope="col" class="px-1 py-3 text-center font-medium">{{ area }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="role in t.security.matrix.roles" :key="role.name" class="border-t-1 border-hms-line">
                            <th scope="row" class="py-4 text-start font-semibold">{{ role.name }}</th>
                            <td v-for="(allowed, index) in role.access" :key="index" class="px-1 py-4 text-center">
                                <span
                                    class="inline-flex size-8 items-center justify-center rounded-full"
                                    :class="allowed ? 'bg-hms-mint text-hms-teal-dark' : 'text-hms-muted'"
                                >
                                    <component :is="allowed ? Check : Minus" class="size-4" stroke-width="3" aria-hidden="true" />
                                    <span class="sr-only">{{ allowed ? t.security.matrix.yes : t.security.matrix.no }}</span>
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</template>
