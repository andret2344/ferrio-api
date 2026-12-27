import {afterEach, describe, expect, it, vi} from 'vitest';

vi.mock('bootstrap', () => ({Modal: {getOrCreateInstance: vi.fn(() => ({show: vi.fn(), hide: vi.fn()}))}}));
vi.mock('../../assets/toast', () => ({showToast: vi.fn()}));

function escape(value: string): string {
    return value.replace(/&/g, '&amp;').replace(/'/g, '&#39;').replace(/</g, '&lt;');
}

/** One card with one side-by-side diff, as templates/admin/corrections/_card.html.twig renders it. */
async function openCard(left: string, right: string, queue = '', format = ''): Promise<HTMLElement> {
    document.body.innerHTML = `
        <div data-corrections-page data-csrf-token='token' ${queue ? 'data-corrections-queue' : ''}>
            ${queue}
            <article data-correction='1'>
                <div class='corr-sbs' data-diff-left='${escape(left)}' data-diff-right='${escape(right)}' data-diff-heads='Now|Proposed' data-diff-format='${format}'></div>
            </article>
        </div>`;
    vi.resetModules();
    const listen = vi.spyOn(document, 'addEventListener');
    await import('../../assets/corrections');
    const start = [...listen.mock.calls].reverse().find(([event]) => event === 'DOMContentLoaded')?.[1] as () => void;
    listen.mockRestore();
    start();
    return document.querySelector<HTMLElement>('.corr-sbs')!;
}

function texts(box: HTMLElement, selector: string): string[] {
    return Array.from(box.querySelectorAll(selector)).map(cell => cell.textContent ?? '');
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('correction diff', () => {
    it('shows a long paragraph with one changed word whole on both sides, the word marked', async () => {
        const paragraph = (year: string) => `Pierwsze zdanie. Obchodzone od ${year} roku. Trzecie zdanie. Czwarte zdanie.`;

        const box = await openCard(paragraph('1998'), paragraph('1988'));

        expect(texts(box, '.corr-del')).toEqual([paragraph('1998')]);
        expect(texts(box, '.corr-add')).toEqual([paragraph('1988')]);
        expect(texts(box, '.corr-del del')).toEqual(['1998']);
        expect(texts(box, '.corr-add ins')).toEqual(['1988']);
    });

    it('keeps one unchanged paragraph around a change and folds longer runs behind a button', async () => {
        const left = ['A.', 'B.', 'C.', 'D.', 'E stare.'].join('\n');
        const right = ['A.', 'B.', 'C.', 'D.', 'E nowe.'].join('\n');

        const box = await openCard(left, right);

        const fold = box.querySelector<HTMLButtonElement>('.corr-fold')!;
        expect(fold.textContent).toBe('3 unchanged paragraphs - show');
        expect(texts(box, '.corr-ctx:not(.corr-ctx-right)')).toEqual(['D.']);

        fold.click();
        expect(box.querySelector('.corr-fold')).toBeNull();
        expect(texts(box, '.corr-ctx:not(.corr-ctx-right)')).toEqual(['A.', 'B.', 'C.', 'D.']);
    });

    it('compares JSON by line and folds the lines far from the change', async () => {
        const dates = (last: string) => JSON.stringify({2026: '1.5', 2027: '1.5', 2028: '1.5', 2029: '1.5', 2030: '3.5', 2031: last}, null, 4);

        const box = await openCard(dates('4.5'), dates('5.5'), '', 'json');

        expect(texts(box, '.corr-del del')).toEqual(['"4.5"']);
        expect(texts(box, '.corr-add ins')).toEqual(['"5.5"']);
        expect(box.querySelector('.corr-fold')!.textContent).toBe('5 unchanged lines - show');
        expect(texts(box, '.corr-ctx:not(.corr-ctx-right)')).toEqual(['    "2030": "3.5",', '}']);
    });

    it('shows a short JSON whole', async () => {
        const args = (inclusive: boolean) => JSON.stringify({day: 27, dayOfWeek: 3, inclusive, month: 4}, null, 4);

        const box = await openCard(args(false), args(true), '', 'json');

        expect(box.querySelector('.corr-fold')).toBeNull();
        expect(texts(box, '.corr-ctx-right')).toHaveLength(5);
    });

    it('shows a value that was empty as nothing against the whole new one', async () => {
        const box = await openCard('', 'Nowy opis.');

        expect(texts(box, '.corr-empty')).toEqual(['(nothing)']);
        expect(texts(box, '.corr-add')).toEqual(['Nowy opis.']);
    });
});

describe('a decision', () => {
    it('swaps the card in and tells the sidebar that the counts changed', async () => {
        const changed = vi.fn();
        document.addEventListener('ferrio:counts-changed', changed);
        vi.stubGlobal('fetch', vi.fn(async () => ({
            ok: true,
            json: async () => ({html: `<article data-correction='1' class='decided'></article>`, errors: []}),
        })));
        await openCard('a', 'b');
        const card = document.querySelector<HTMLElement>('[data-correction]')!;
        card.insertAdjacentHTML('beforeend', `<button data-correction-accept='4'>Accept</button>`);
        card.querySelector('button')!.click();

        await vi.waitFor(() => expect(document.querySelector('.decided')).not.toBeNull());

        expect(changed).toHaveBeenCalledTimes(1);
        document.removeEventListener('ferrio:counts-changed', changed);
        vi.unstubAllGlobals();
    });

    it.each([
        {total: 2, count: '0 of 1 waiting', shown: 'next'},
        {total: 1, count: '0 waiting', shown: 'empty'},
    ])('takes a finished card out of a queue of $total', async ({total, count, shown}) => {
        const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => ({ok: true, json: async () => ({html: '', errors: []})}));
        vi.stubGlobal('fetch', fetchMock);
        await openCard('a', 'b', `
            <span data-corrections-count='${total}'></span>
            <p data-corrections-empty hidden></p>
            <p data-corrections-next hidden></p>`);
        const card = document.querySelector<HTMLElement>('[data-correction]')!;
        card.insertAdjacentHTML('beforeend', `<button data-correction-reject='4'>Reject</button>`);
        card.querySelector('button')!.click();

        await vi.waitFor(() => expect(document.querySelector('[data-correction]')).toBeNull());

        expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toMatchObject({reject: [4], pending_only: true});
        expect(document.querySelector('[data-corrections-count]')!.textContent).toBe(count);
        expect(document.querySelector<HTMLElement>('[data-corrections-empty]')!.hidden).toBe(shown !== 'empty');
        expect(document.querySelector<HTMLElement>('[data-corrections-next]')!.hidden).toBe(shown !== 'next');
        vi.unstubAllGlobals();
    });
});
