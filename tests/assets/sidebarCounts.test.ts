import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {notifyCountsChanged, SidebarCounts} from '../../assets/sidebarCounts';

const fetchMock = vi.fn();

function answer(counts: Record<string, number>): object {
    return {ok: true, json: async () => ({counts})};
}

/** The component lives as long as its page, so its document listeners are taken off here, not by itself. */
let listeners: [string, EventListener][] = [];

function mount(): void {
    document.body.innerHTML = `
        <aside>
            <i data-nav-warning='fixed_error floating_error' hidden></i>
            <a data-nav-title='New holidays' data-nav-unit='waiting' title='New holidays'>
                <span class='sidebar-badge' data-nav-count='new_holidays' data-nav-tone='warning' hidden>0</span>
            </a>
            <a data-nav-title='Fixed errors' data-nav-unit='pending' title='Fixed errors'>
                <span class='sidebar-badge' data-nav-count='fixed_error' data-nav-tone='warning'>0</span>
            </a>
            <a data-nav-title='Fixed' data-nav-unit='' title='Fixed (7)'>
                <span class='sidebar-badge' data-nav-count='fixed' data-nav-tone=''>7</span>
            </a>
        </aside>`;
    const listen = vi.spyOn(document, 'addEventListener');
    new SidebarCounts(document.querySelector('aside')!, '/counts');
    listeners = listen.mock.calls.map(([event, listener]) => [event, listener as EventListener]);
    listen.mockRestore();
}

function badge(key: string): HTMLElement {
    return document.querySelector<HTMLElement>(`[data-nav-count='${key}']`)!;
}

function warning(): HTMLElement {
    return document.querySelector<HTMLElement>('[data-nav-warning]')!;
}

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    listeners.forEach(([event, listener]) => document.removeEventListener(event, listener));
    listeners = [];
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('sidebar counts', () => {
    it('fills every badge, title and group warning on load', async () => {
        fetchMock.mockResolvedValue(answer({new_holidays: 3, fixed_error: 1, fixed: 12345}));
        mount();

        await vi.waitFor(() => expect(badge('new_holidays').textContent).toBe('3'));

        expect(badge('new_holidays').hidden).toBe(false);
        expect(badge('new_holidays').className).toBe('sidebar-badge sidebar-badge-warning');
        expect(badge('new_holidays').closest('a')!.title).toBe('New holidays (3 waiting)');
        expect(warning().hidden).toBe(false);
        expect(badge('fixed').textContent).toBe('12 345');
        expect(badge('fixed').className).toBe('sidebar-badge');
        expect(badge('fixed').closest('a')!.title).toBe('Fixed (12 345)');
    });

    it('goes back to a plain 0 when a page reports a change', async () => {
        fetchMock.mockResolvedValueOnce(answer({new_holidays: 1, fixed_error: 1}));
        mount();
        await vi.waitFor(() => expect(badge('new_holidays').textContent).toBe('1'));
        fetchMock.mockResolvedValueOnce(answer({new_holidays: 0, fixed_error: 0}));

        notifyCountsChanged();

        await vi.waitFor(() => expect(badge('new_holidays').textContent).toBe('0'));
        expect(badge('new_holidays').className).toBe('sidebar-badge');
        expect(badge('new_holidays').closest('a')!.title).toBe('New holidays');
        expect(warning().hidden).toBe(true);
    });

    it('asks again when the admin comes back to the tab', async () => {
        fetchMock.mockResolvedValueOnce(answer({fixed: 7}));
        mount();
        fetchMock.mockResolvedValueOnce(answer({fixed: 8}));

        document.dispatchEvent(new Event('visibilitychange'));

        await vi.waitFor(() => expect(badge('fixed').textContent).toBe('8'));
    });

    it('ignores an older answer that arrives after a newer one', async () => {
        let answerFirst: (response: object) => void = () => undefined;
        fetchMock.mockReturnValueOnce(new Promise(resolve => {
            answerFirst = resolve;
        }));
        mount();
        fetchMock.mockResolvedValueOnce(answer({fixed: 8}));
        notifyCountsChanged();
        await vi.waitFor(() => expect(badge('fixed').textContent).toBe('8'));

        answerFirst(answer({fixed: 7}));
        await new Promise(resolve => setTimeout(resolve));

        expect(badge('fixed').textContent).toBe('8');
    });

    it('keeps the last counts when the request fails', async () => {
        fetchMock.mockRejectedValue(new Error('offline'));
        mount();
        await new Promise(resolve => setTimeout(resolve));

        expect(badge('fixed').textContent).toBe('7');
        expect(badge('new_holidays').hidden).toBe(true);
    });
});
