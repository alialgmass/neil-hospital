<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue';
import { findActiveNavEntry, navGroups } from '@/components/layout/navigation';
import type { NavGroup } from '@/components/layout/navigation';
import { usePermissions } from '@/composables/usePermissions';

const page = usePage<{ permissions?: string[]; moduleStatus?: Record<string, boolean> }>();
const moduleStatus = computed<Record<string, boolean>>(() => (page.props.moduleStatus as Record<string, boolean>) ?? {});

const { can } = usePermissions();

function moduleEnabled(module: string): boolean {
    return moduleStatus.value[module] !== false;
}


const visibleGroups = computed(() =>
    navGroups
        .map((group) => ({
            ...group,
            items: group.items.filter((item) =>
                (!item.permission || can(item.permission)) && (!item.module || moduleEnabled(item.module)),
            ),
        }))
        .filter((group) => group.items.length > 0),
);

const activeEntry = computed(() => findActiveNavEntry(page.url));

function isActive(href: string): boolean {
    return activeEntry.value?.href === href;
}

function groupHasActive(group: NavGroup): boolean {
    return group.items.some((item) => isActive(item.href));
}

// Collapsible state — open all groups by default
const openGroups = ref<Set<string>>(new Set(
    navGroups.map((g) => g.label)
));


function toggleGroup(label: string) {
    if (openGroups.value.has(label)) {
        openGroups.value.delete(label);
    } else {
        openGroups.value.add(label);
    }
}

function isOpen(label: string): boolean {
    return openGroups.value.has(label);
}

const navElement = useTemplateRef<HTMLElement>('navElement');

/** Bring the current page's entry into view when it sits outside the visible part of the menu. */
async function revealActiveLink(): Promise<void> {
    await nextTick();
    const nav = navElement.value;
    const activeLink = nav?.querySelector<HTMLElement>('[aria-current="page"]');

    if (!nav || !activeLink) {
        return;
    }

    const isHidden = activeLink.offsetTop < nav.scrollTop
        || activeLink.offsetTop + activeLink.offsetHeight > nav.scrollTop + nav.clientHeight;

    if (isHidden) {
        nav.scrollTop = activeLink.offsetTop - nav.clientHeight / 2;
    }
}

onMounted(revealActiveLink);
watch(() => activeEntry.value?.href, revealActiveLink);
</script>

<template>
    <nav ref="navElement" class="nav relative flex flex-col py-3 overflow-y-auto flex-1 select-none" dir="rtl">
        <template v-for="group in visibleGroups" :key="group.label">
            <!-- Group Header -->
            <button
                class="group-header flex w-full items-center gap-2.5 px-4 py-2.5 mt-2 text-right transition-all duration-200 hover:text-white"
                :class="groupHasActive(group) ? 'text-white/80' : 'text-white/40'"
                @click="toggleGroup(group.label)"
            >
                <component :is="group.icon" class="h-4 w-4 shrink-0 transition-colors" />
                <span class="flex-1 text-[11px] font-bold uppercase tracking-[1px]">{{ group.label }}</span>
                <ChevronDown
                    class="h-3.5 w-3.5 shrink-0 transition-transform duration-300"
                    :class="isOpen(group.label) ? 'rotate-0' : 'rotate-180 opacity-40'"
                />
            </button>

            <!-- Items -->
            <div
                v-if="isOpen(group.label)"
                class="flex flex-col gap-0.5 mt-1"
            >
                <Link
                    v-for="item in group.items"
                    :key="item.href"
                    :href="item.href"
                    :aria-current="isActive(item.href) ? 'page' : undefined"
                    class="nav-item relative mx-2 mb-0.5 flex items-center gap-3 rounded-lg px-3 py-2 text-[13px] transition-all duration-200"
                    :class="isActive(item.href)
                        ? 'bg-white/15 font-bold text-white shadow-sm'
                        : 'text-white/60 hover:bg-white/10 hover:text-white'"
                >
                    <!-- Active accent bar -->
                    <div
                        v-if="isActive(item.href)"
                        class="absolute inset-y-2 right-0 w-[3px] rounded-l-full bg-hospital-accent shadow-[0_0_8px_rgba(0,181,164,0.3)]"
                    />

                    <component
                        :is="item.icon"
                        class="h-[17px] w-[17px] shrink-0 transition-colors"
                        :class="isActive(item.href) ? 'text-hospital-accent' : 'opacity-50'"
                    />
                    <span class="truncate">{{ item.title }}</span>
                </Link>
            </div>


        </template>

        <!-- Bottom padding -->
        <div class="h-6 shrink-0" />
    </nav>

</template>

<style scoped>
.nav {
    scrollbar-width: thin;
    scrollbar-color: rgba(255, 255, 255, 0.1) transparent;
}
.nav::-webkit-scrollbar {
    width: 5px;
}
.nav::-webkit-scrollbar-track {
    background: transparent;
}
.nav::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.15);
    border-radius: 10px;
}
.nav::-webkit-scrollbar-thumb:hover {
    background: rgba(255, 255, 255, 0.3);
}
.group-header {
    cursor: pointer;
    border: none;
    background: none;
}
</style>
