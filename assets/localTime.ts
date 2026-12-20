/**
 * Rewrites every `<time data-local>` (Twig's `local_time()`) in the browser's time zone; the server
 * runs in UTC. Covers fragments inserted later (inbox rows, tiles) and refreshes relative times.
 */

const EXACT = new Intl.DateTimeFormat('sv-SE', {
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
});
const DAY = new Intl.DateTimeFormat('sv-SE', {year: 'numeric', month: '2-digit', day: '2-digit'});
const RELATIVE = new Intl.RelativeTimeFormat('en', {numeric: 'auto'});
const RELATIVE_REFRESH_MS = 60_000;

/** "2026-12-20 15:33" in the browser's time zone. */
export function formatExact(date: Date): string {
    return EXACT.format(date);
}

function formatRelative(date: Date, now: Date): string {
    const seconds = Math.round((date.getTime() - now.getTime()) / 1000);
    const past = Math.abs(seconds);
    if (past < 45) {
        return 'just now';
    }
    if (past < 45 * 60) {
        return RELATIVE.format(Math.round(seconds / 60), 'minute');
    }
    if (past < 22 * 3600) {
        return RELATIVE.format(Math.round(seconds / 3600), 'hour');
    }
    if (past < 30 * 86400) {
        return RELATIVE.format(Math.round(seconds / 86400), 'day');
    }
    return DAY.format(date);
}

function render(el: HTMLElement, now: Date): void {
    const date = new Date(el.getAttribute('datetime') ?? '');
    if (Number.isNaN(date.getTime())) {
        return;
    }
    const exact = formatExact(date);
    el.title = `${el.dataset.localTitlePrefix ?? ''}${exact}`;
    switch (el.dataset.local) {
        case 'datetime':
            el.textContent = exact;
            break;
        case 'date':
            el.textContent = DAY.format(date);
            break;
        case 'relative':
            el.textContent = formatRelative(date, now);
            break;
    }
}

/** "2026-12-20T15:33" for a datetime-local input, in the browser's time zone. */
function toLocalInput(date: Date): string {
    return formatExact(date).replace(' ', 'T');
}

/**
 * A `datetime-local` input marked `data-utc-input` holds UTC on the server (Symfony's `single_text` in the
 * server's zone): it is shown in the browser's zone and turned back to UTC when its form is sent.
 */
function attachUtcInputs(): void {
    document.querySelectorAll<HTMLInputElement>('input[data-utc-input]').forEach(input => {
        if (input.value) {
            input.value = toLocalInput(new Date(`${input.value}Z`));
        }
        input.form?.addEventListener('submit', () => {
            if (input.value) {
                input.value = new Date(input.value).toISOString().slice(0, 16);
            }
        });
    });
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    document.querySelectorAll<HTMLElement>('[data-local-zone]').forEach(el => {
        el.textContent = zone;
    });
}

function renderWithin(root: ParentNode, now: Date): void {
    if (root instanceof HTMLElement && root.matches('[data-local]')) {
        render(root, now);
    }
    root.querySelectorAll<HTMLElement>('[data-local]').forEach(el => render(el, now));
}

document.addEventListener('DOMContentLoaded', () => {
    renderWithin(document, new Date());
    attachUtcInputs();
    // Text nodes the rendering itself adds are not elements, so this never feeds itself.
    new MutationObserver(records => {
        const now = new Date();
        records.forEach(record => record.addedNodes.forEach(node => {
            if (node instanceof HTMLElement) {
                renderWithin(node, now);
            }
        }));
    }).observe(document.body, {childList: true, subtree: true});
    setInterval(() => {
        const now = new Date();
        document.querySelectorAll<HTMLElement>('[data-local="relative"]').forEach(el => render(el, now));
    }, RELATIVE_REFRESH_MS);
});
