<script setup lang="ts">
/**
 * Hospital shell layout — wraps every authenticated hospital page.
 * Composed of:
 *   - Fixed sidebar (hospital blue, RTL, role-aware nav)
 *   - Fixed topbar (search, new-booking, user menu)
 *   - Scrollable main content area
 */
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import AssistantWidget from '@/components/ai/AssistantWidget.vue';
import HospitalSidebar from '@/components/layout/Sidebar.vue';
import HospitalTopbar from '@/components/layout/Topbar.vue';
import { Toaster } from '@/components/ui/sonner';
import type { Auth } from '@/types';

interface PageProps {
    auth: Auth;
    flash: {
        success: string | null;
        error: string | null;
        warning: string | null;
        info: string | null;
    };
    settings: {
        hospital_name: string;
        hospital_specialty: string;
        hospital_logo_url: string | null;
    };
    [key: string]: unknown;
}

const page = usePage<PageProps>();
const user = computed(() => page.props.auth?.user);
const userName = computed(() => user.value?.name ?? 'المستخدم');
const userRole = computed(() => user.value?.role ?? 'مسؤول');
const userInitial = computed(() => userName.value.charAt(0).toUpperCase());
const hospitalName = computed(() => {
    const val = page.props.settings?.hospital_name;

    if (typeof val === 'string') {
        return val;
    }

    if (val && typeof val === 'object' && 'value' in val) {
        return (val as any).value ?? 'مستشفى النور';
    }

    return 'مستشفى النور';
});
const hospitalSpecialty = computed(() => {
    const val = page.props.settings?.hospital_specialty;

    if (typeof val === 'string') {
        return val;
    }

    if (val && typeof val === 'object' && 'value' in val) {
        return (val as any).value ?? 'طب وجراحة العيون';
    }

    return 'طب وجراحة العيون';
});
const hospitalLogoUrl = computed(() => {
    const val = page.props.settings?.hospital_logo_url;

    return typeof val === 'string' ? val : null;
});

/** True once the configured logo fails to load, so the built-in mark is shown instead of a broken image. */
const logoFailed = ref(false);

watch(hospitalLogoUrl, () => {
    logoFailed.value = false;
});

function showFlash(flash: PageProps['flash']) {
    if (flash.success) {
        toast.success(flash.success);
    }

    if (flash.error) {
        toast.error(flash.error);
    }

    if (flash.warning) {
        toast.warning(flash.warning);
    }

    if (flash.info) {
        toast.info(flash.info);
    }
}

onMounted(() => showFlash(page.props.flash));

watch(() => page.props.flash, showFlash, { deep: true });
</script>

<template>
    <div
        class="flex h-screen overflow-hidden bg-hospital-bg font-sans"
        dir="rtl"
    >
        <!-- Sidebar — 240px fixed width -->
        <aside
            class="sidebar relative flex w-[240px] shrink-0 flex-col overflow-hidden bg-hospital-primary-dark"
        >
            <!-- Decorative circle from reference HTML -->
            <div
                class="pointer-events-none absolute -top-[60px] -left-[60px] h-[220px] w-[220px] rounded-full bg-white/3"
            ></div>

            <!-- Sidebar Logo Area -->
            <div
                class="sidebar-logo z-10 flex items-center gap-2.5 border-b border-white/8 px-4 py-[18px]"
            >
                <div
                    class="logo-icon flex h-[38px] w-[38px] shrink-0 items-center justify-center overflow-hidden rounded-[9px] bg-hospital-accent"
                >
                    <img
                        v-if="hospitalLogoUrl && !logoFailed"
                        :src="hospitalLogoUrl"
                        alt=""
                        class="h-full w-full object-cover"
                        @error="logoFailed = true"
                    />
                    <svg
                        v-else
                        width="20"
                        height="14"
                        viewBox="0 0 20 14"
                        fill="none"
                    >
                        <path
                            d="M10 0C6 0 2.7 2.3 1 5c1.7 2.7 5 5 9 5s7.3-2.3 9-5C17.3 2.3 14 0 10 0z"
                            fill="rgba(255,255,255,0.25)"
                        />
                        <circle
                            cx="10"
                            cy="5"
                            r="3"
                            fill="rgba(255,255,255,0.6)"
                        />
                        <circle cx="10" cy="5" r="1.5" fill="#00B5A4" />
                    </svg>
                </div>
                <div class="leading-[1.2]">
                    <p class="logo-name text-sm font-bold text-white">
                        {{ hospitalName }}
                    </p>
                    <p class="logo-sub text-[10px] text-white/45">
                        {{ hospitalSpecialty }}
                    </p>
                </div>
            </div>

            <!-- Navigation -->
            <div class="z-10 flex min-h-0 flex-1 flex-col overflow-hidden">
                <HospitalSidebar />
            </div>

            <AssistantWidget class="z-10 shrink-0" />

            <!-- Sidebar Footer -->
            <div
                class="sidebar-footer z-10 flex items-center gap-2.5 border-t border-white/8 px-4 py-3"
            >
                <div
                    class="usr-av flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-hospital-primary-light text-xs font-bold text-white"
                >
                    {{ userInitial }}
                </div>
                <div class="flex min-w-0 flex-col leading-tight">
                    <span
                        class="usr-name truncate text-[11px] font-semibold text-white/85"
                        >{{ userName }}</span
                    >
                    <span class="usr-role text-[10px] text-white/40">{{
                        userRole
                    }}</span>
                </div>
            </div>
        </aside>

        <!-- Main column: topbar + page content -->
        <div class="flex flex-1 flex-col overflow-hidden">
            <HospitalTopbar />
            <main class="content flex-1 overflow-y-auto scroll-smooth p-5">
                <slot />
            </main>
        </div>
    </div>
    <Toaster />
</template>
