import type { FormStatus } from '@/types/medical-record';

/** Formats a server ISO timestamp as date + 24h time with Western digits. */
export function formatDateTime(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    const d = new Date(value);

    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleString('en-GB', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
}

export const formStatusLabels: Record<FormStatus, string> = {
    pending: 'لم يبدأ',
    in_progress: 'جارٍ الاستكمال',
    completed: 'مكتمل',
    cancelled: 'ملغي',
};

export const formStatusVariants: Record<
    FormStatus,
    'draft' | 'warning' | 'success' | 'danger'
> = {
    pending: 'draft',
    in_progress: 'warning',
    completed: 'success',
    cancelled: 'danger',
};
