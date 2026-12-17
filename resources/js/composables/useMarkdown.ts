/**
 * A small, safe Markdown renderer for the assistant's replies: headings,
 * bold, inline code, bullet / numbered lists and pipe tables. The text is
 * HTML-escaped first, so the output only ever contains the tags built here.
 */

const CACHE_LIMIT = 300;
const cache = new Map<string, string>();

function escapeHtml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function inline(text: string): string {
    return escapeHtml(text)
        .replace(/`([^`]+)`/g, '<code>$1</code>')
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/__([^_]+)__/g, '<strong>$1</strong>');
}

function isTableRow(line: string): boolean {
    const trimmed = line.trim();

    return (
        trimmed.startsWith('|') && trimmed.endsWith('|') && trimmed.length > 1
    );
}

function isTableDivider(line: string): boolean {
    return /^\s*\|?(\s*:?-{2,}:?\s*\|)+\s*:?-*:?\s*\|?\s*$/.test(line);
}

function cells(line: string): string[] {
    return line
        .trim()
        .replace(/^\|/, '')
        .replace(/\|$/, '')
        .split('|')
        .map((cell) => cell.trim());
}

function renderTable(rows: string[]): string {
    const [head, , ...body] = rows;
    const headCells = cells(head)
        .map((cell) => `<th>${inline(cell)}</th>`)
        .join('');
    const bodyRows = body
        .map(
            (row) =>
                `<tr>${cells(row)
                    .map((cell) => `<td>${inline(cell)}</td>`)
                    .join('')}</tr>`,
        )
        .join('');

    return `<div class="md-table"><table><thead><tr>${headCells}</tr></thead><tbody>${bodyRows}</tbody></table></div>`;
}

function render(markdown: string): string {
    const lines = markdown.replace(/\r\n?/g, '\n').split('\n');
    const html: string[] = [];
    let paragraph: string[] = [];
    let list: { ordered: boolean; items: string[] } | null = null;

    const flushParagraph = () => {
        if (paragraph.length) {
            html.push(`<p>${paragraph.map(inline).join('<br>')}</p>`);
            paragraph = [];
        }
    };

    const flushList = () => {
        if (list) {
            const tag = list.ordered ? 'ol' : 'ul';
            html.push(
                `<${tag}>${list.items.map((item) => `<li>${inline(item)}</li>`).join('')}</${tag}>`,
            );
            list = null;
        }
    };

    for (let index = 0; index < lines.length; index++) {
        const line = lines[index];

        if (
            isTableRow(line) &&
            index + 1 < lines.length &&
            isTableDivider(lines[index + 1])
        ) {
            flushParagraph();
            flushList();

            const rows = [line, lines[index + 1]];
            index += 2;

            while (index < lines.length && isTableRow(lines[index])) {
                rows.push(lines[index]);
                index++;
            }

            index--;
            html.push(renderTable(rows));
            continue;
        }

        const heading = line.match(/^\s*(#{1,4})\s+(.*)$/);
        const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
        const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);

        if (heading) {
            flushParagraph();
            flushList();
            html.push(`<p class="md-heading">${inline(heading[2])}</p>`);
        } else if (bullet || numbered) {
            flushParagraph();
            const ordered = Boolean(numbered);

            if (list && list.ordered !== ordered) {
                flushList();
            }

            list ??= { ordered, items: [] };
            list.items.push((bullet ?? numbered)![1]);
        } else if (line.trim() === '') {
            flushParagraph();
            flushList();
        } else {
            flushList();
            paragraph.push(line);
        }
    }

    flushParagraph();
    flushList();

    return html.join('');
}

export function renderMarkdown(markdown: string): string {
    const cached = cache.get(markdown);

    if (cached !== undefined) {
        return cached;
    }

    const output = render(markdown);

    if (cache.size >= CACHE_LIMIT) {
        cache.delete(cache.keys().next().value as string);
    }

    cache.set(markdown, output);

    return output;
}
