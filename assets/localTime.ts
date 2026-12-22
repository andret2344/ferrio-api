/**
 * `<local-time>` (Twig's `local_time()`): a moment shown in the browser's time zone, as the server runs
 * in UTC. A custom element renders itself when it enters the page, so fragments inserted later (inbox
 * rows, tiles, cards) need no wiring; the text inside is the UTC fallback until the script runs.
 *
 *   <local-time datetime="2026-12-20T14:33:00+00:00" format="date" title-prefix="Checked ">2026-12-20 UTC</local-time>
 *
 * Formats: `datetime` (2026-12-20 15:33), `date` (2026-12-20), `relative` (5 hours ago, refreshed every
 * minute) and `title` (the text is left alone, only the hover title shows the moment). Every format
 * puts the exact moment in the title.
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

export function formatRelative(date: Date, now: Date): string {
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

export class LocalTime extends HTMLElement {
    static readonly observedAttributes = ['datetime', 'format', 'title-prefix'];

    /** The relative ones on the page, refreshed by one shared timer that runs only while there are any. */
    private static readonly relative = new Set<LocalTime>();
    private static timer: ReturnType<typeof setInterval> | null = null;

    connectedCallback(): void {
        this.render(new Date());
        this.track();
    }

    disconnectedCallback(): void {
        LocalTime.relative.delete(this);
        LocalTime.stopWhenIdle();
    }

    attributeChangedCallback(): void {
        if (this.isConnected) {
            this.render(new Date());
            this.track();
        }
    }

    render(now: Date): void {
        const date = new Date(this.getAttribute('datetime') ?? '');
        if (Number.isNaN(date.getTime())) {
            return;
        }
        const exact = formatExact(date);
        this.title = `${this.getAttribute('title-prefix') ?? ''}${exact}`;
        switch (this.getAttribute('format') ?? 'datetime') {
            case 'datetime':
                this.textContent = exact;
                break;
            case 'date':
                this.textContent = DAY.format(date);
                break;
            case 'relative':
                this.textContent = formatRelative(date, now);
                break;
        }
    }

    private track(): void {
        if (this.getAttribute('format') === 'relative') {
            LocalTime.relative.add(this);
            LocalTime.timer ??= setInterval(() => LocalTime.refresh(), RELATIVE_REFRESH_MS);
        } else {
            LocalTime.relative.delete(this);
            LocalTime.stopWhenIdle();
        }
    }

    private static refresh(): void {
        const now = new Date();
        LocalTime.relative.forEach(element => element.render(now));
    }

    private static stopWhenIdle(): void {
        if (LocalTime.relative.size === 0 && LocalTime.timer !== null) {
            clearInterval(LocalTime.timer);
            LocalTime.timer = null;
        }
    }
}

if (!customElements.get('local-time')) {
    customElements.define('local-time', LocalTime);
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

document.addEventListener('DOMContentLoaded', attachUtcInputs);
