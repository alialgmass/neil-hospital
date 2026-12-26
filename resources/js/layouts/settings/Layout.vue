<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { toUrl } from '@/lib/utils';
import { index as editAi } from '@/routes/ai';
import { edit as editAppearance } from '@/routes/appearance';
import { index as editMcp } from '@/routes/mcp';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
interface SettingsNavItem {
    title: string;
    href: ReturnType<typeof editProfile>;
    icon: string;
}

const page = usePage<{
    canManageAiSettings?: boolean;
    canUseAssistant?: boolean;
}>();

const navItems = computed<SettingsNavItem[]>(() => {
    const items: SettingsNavItem[] = [
        { title: 'بيانات الحساب', href: editProfile(), icon: '👤' },
        { title: 'الأمان', href: editSecurity(), icon: '🔒' },
        { title: 'المظهر', href: editAppearance(), icon: '🎨' },
    ];

    if (page.props.canManageAiSettings) {
        items.push({ title: 'المساعد الذكي', href: editAi(), icon: '🤖' });
    }

    if (page.props.canUseAssistant) {
        items.push({ title: 'الربط مع Claude', href: editMcp(), icon: '🔌' });
    }

    return items;
});

const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div>
        <!-- Page header -->
        <div class="settings-page-header">
            <h2 class="settings-page-title">⚙️ إعدادات الحساب</h2>
            <p class="settings-page-sub">
                إدارة بياناتك الشخصية وإعدادات الأمان والمظهر
            </p>
        </div>

        <!-- Tab navigation -->
        <nav class="settings-nav">
            <Link
                v-for="item in navItems"
                :key="toUrl(item.href)"
                :href="toUrl(item.href)"
                class="settings-nav-item"
                :class="{
                    'settings-nav-item-active': isCurrentOrParentUrl(item.href),
                }"
            >
                <span>{{ (item as any).icon }}</span>
                {{ item.title }}
            </Link>
        </nav>

        <!-- Content -->
        <div class="settings-content">
            <slot />
        </div>
    </div>
</template>

<style scoped>
.settings-page-header {
    padding: 20px 0 16px;
    border-bottom: 2px solid var(--color-hospital-border, #dde4ef);
    margin-bottom: 0;
}
.settings-page-title {
    font-size: 16px;
    font-weight: 800;
    color: var(--color-hospital-text, #0d1f3c);
    margin-bottom: 3px;
}
.settings-page-sub {
    font-size: 12px;
    color: var(--color-hospital-text-3, #8a96ae);
}

/* ── Tab nav ── */
.settings-nav {
    display: flex;
    gap: 2px;
    background: var(--color-hospital-bg, #f3f6fa);
    border-bottom: 1.5px solid var(--color-hospital-border, #dde4ef);
    padding: 0 2px;
    overflow-x: auto;
}
.settings-nav-item {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 11px 18px;
    font-size: 13px;
    font-weight: 600;
    color: var(--color-hospital-text-2, #4a5878);
    border-bottom: 3px solid transparent;
    white-space: nowrap;
    text-decoration: none;
    transition:
        color 0.15s,
        border-color 0.15s;
    cursor: pointer;
}
.settings-nav-item:hover {
    color: var(--color-hospital-primary, #0a4fa6);
    border-bottom-color: var(--color-hospital-primary, #0a4fa6) 40;
}
.settings-nav-item-active {
    color: var(--color-hospital-primary, #0a4fa6);
    border-bottom-color: var(--color-hospital-primary, #0a4fa6);
    background: transparent;
}

/* ── Content area ── */
.settings-content {
    padding: 20px 0;
    max-width: 860px;
}
</style>
