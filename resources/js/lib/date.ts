/**
 * Formats a date using Western (en-US) digits, matching the numeric
 * formatting standard already used across the app (see money/count
 * formatting via toLocaleString('en-US', ...)).
 */
export function formatDate(date: string | Date, opts: Intl.DateTimeFormatOptions = {}): string {
    const d = date instanceof Date ? date : new Date(date);

    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'long',
        day: 'numeric',
        ...opts,
    });
}

/**
 * The app's one compact date form for tables: DD/MM/YYYY with Western digits.
 * Date-only and ISO strings are read from their Y-M-D parts so the shown day never
 * shifts with the viewer's time zone.
 */
export function formatShortDate(date: string | Date | null | undefined): string {
    if (!date) {
        return '—';
    }

    if (typeof date === 'string') {
        const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);

        if (match) {
            return `${match[3]}/${match[2]}/${match[1]}`;
        }
    }

    const d = date instanceof Date ? date : new Date(date);

    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    const pad = (n: number) => String(n).padStart(2, '0');

    return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`;
}

/**
 * Trims an ISO/datetime string down to the YYYY-MM-DD form expected by
 * <input type="date">.
 */
export function toInputDate(date: string | Date | null | undefined): string {
    if (!date) {
        return '';
    }

    const value = date instanceof Date ? date.toISOString() : date;

    return value.slice(0, 10);
}
