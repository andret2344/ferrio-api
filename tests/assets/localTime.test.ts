import {afterEach, beforeAll, describe, expect, it, vi} from 'vitest';
import {formatExact, formatRelative} from '../../assets/localTime';

const AT = '2026-12-20T14:33:00+00:00';

function element(html: string): HTMLElement {
    document.body.innerHTML = html;
    return document.body.firstElementChild as HTMLElement;
}

beforeAll(() => {
    expect(customElements.get('local-time')).toBeDefined();
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.useRealTimers();
});

describe('<local-time>', () => {
    it('shows the moment in the browser zone, exact on hover with the prefix', () => {
        const el = element(`<local-time datetime='${AT}' format='date' title-prefix='Checked '>2026-12-20 UTC</local-time>`);
        const exact = formatExact(new Date(AT));
        expect(el.textContent).toBe(exact.slice(0, 10));
        expect(el.title).toBe(`Checked ${exact}`);
    });

    it('defaults to the exact moment', () => {
        expect(element(`<local-time datetime='${AT}'>x UTC</local-time>`).textContent).toBe(formatExact(new Date(AT)));
    });

    it('with format title keeps its text and only sets the hover title', () => {
        const el = element(`<local-time datetime='${AT}' format='title' title-prefix='Disabled '>disabled</local-time>`);
        expect(el.textContent).toBe('disabled');
        expect(el.title).toBe(`Disabled ${formatExact(new Date(AT))}`);
    });

    it('leaves the UTC fallback alone for a moment it cannot read', () => {
        expect(element(`<local-time datetime='nonsense' format='date'>2026-12-20 UTC</local-time>`).textContent).toBe('2026-12-20 UTC');
    });

    it('renders itself in a fragment inserted later, with no wiring', () => {
        const host = element('<div></div>');
        host.innerHTML = `<p>Checked <local-time datetime='${AT}' format='datetime'>x UTC</local-time></p>`;
        expect(host.querySelector('local-time')!.textContent).toBe(formatExact(new Date(AT)));
    });

    it('re-renders when its moment changes', () => {
        const el = element(`<local-time datetime='${AT}' format='datetime'>x</local-time>`);
        el.setAttribute('datetime', '2026-01-02T03:04:00Z');
        expect(el.textContent).toBe(formatExact(new Date('2026-01-02T03:04:00Z')));
    });

    it('keeps a relative time current while it is on the page', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-20T14:34:00Z'));
        const el = element(`<local-time datetime='${AT}' format='relative'>x</local-time>`);
        expect(el.textContent).toBe('1 minute ago');
        vi.setSystemTime(new Date('2026-12-20T14:43:00Z'));
        vi.advanceTimersByTime(60_000);
        expect(el.textContent).toBe('11 minutes ago');
    });
});

describe('formatRelative', () => {
    const now = new Date('2026-12-20T12:00:00Z');

    it('steps from just now through minutes, hours and days to a date', () => {
        expect(formatRelative(new Date('2026-12-20T11:59:30Z'), now)).toBe('just now');
        expect(formatRelative(new Date('2026-12-20T11:30:00Z'), now)).toBe('30 minutes ago');
        expect(formatRelative(new Date('2026-12-20T07:00:00Z'), now)).toBe('5 hours ago');
        expect(formatRelative(new Date('2026-12-17T12:00:00Z'), now)).toBe('3 days ago');
        expect(formatRelative(new Date('2026-10-01T12:00:00Z'), now)).toMatch(/^2026-10-0[12]$/);
    });
});
