import {beforeEach, describe, expect, it, vi} from 'vitest';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
    modal: {show: vi.fn(), hide: vi.fn()},
    toast: vi.fn(),
    countsChanged: vi.fn(),
}));

vi.mock('axios', () => ({default: {post: mocks.post}}));
vi.mock('bootstrap', () => ({Modal: {getOrCreateInstance: () => mocks.modal}}));
vi.mock('../../assets/toast', () => ({showToast: mocks.toast}));
vi.mock('../../assets/sidebarCounts', () => ({notifyCountsChanged: mocks.countsChanged}));

function row(id: number, name: string): string {
    return `
        <tr id='row-${id}'><td>
            <button data-holiday-delete='/delete/${id}' data-name='${name}' data-when='14.03' data-translations='2'></button>
        </td></tr>`;
}

async function open(): Promise<void> {
    document.body.innerHTML = `
        <table><tbody>${row(1, 'Pi')}${row(2, 'Tau')}</tbody></table>
        <div id='holiday-delete-modal' data-csrf-token='csrf'>
            <b data-role='name'></b><i data-role='when'></i><i data-role='translations'></i>
            <button data-role='confirm'></button>
        </div>`;
    vi.resetModules();
    const listen = vi.spyOn(document, 'addEventListener');
    await import('../../assets/holidayList');
    const start = listen.mock.calls.find(([type]) => type === 'DOMContentLoaded')![1] as () => void;
    listen.mockRestore();
    start();
}

function click(selector: string): void {
    document.querySelector<HTMLElement>(selector)!.click();
}

describe('delete on a holiday list', () => {
    beforeEach(async () => {
        vi.clearAllMocks();
        await open();
    });

    it('asks about the chosen holiday before anything is sent', () => {
        click('#row-2 button');

        expect(mocks.modal.show).toHaveBeenCalledOnce();
        expect(document.querySelector('[data-role="name"]')!.textContent).toBe('Tau');
        expect(document.querySelector('[data-role="translations"]')!.textContent).toBe('2');
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('removes only that row and refreshes the counts', async () => {
        mocks.post.mockResolvedValueOnce({data: {success: true}});
        click('#row-2 button');
        click('[data-role="confirm"]');

        await vi.waitFor(() => expect(mocks.modal.hide).toHaveBeenCalledOnce());
        expect(mocks.post).toHaveBeenCalledExactlyOnceWith('/delete/2', {_token: 'csrf'});
        expect(document.getElementById('row-2')).toBeNull();
        expect(document.getElementById('row-1')).not.toBeNull();
        expect(mocks.countsChanged).toHaveBeenCalledOnce();
    });

    it('keeps the row and shows the reason when the server refuses', async () => {
        mocks.post.mockRejectedValueOnce({response: {data: {errors: ['Holiday not found.']}}});
        click('#row-1 button');
        click('[data-role="confirm"]');

        await vi.waitFor(() => expect(mocks.toast).toHaveBeenCalledWith('danger', 'Holiday not found.'));
        expect(document.getElementById('row-1')).not.toBeNull();
        expect(mocks.countsChanged).not.toHaveBeenCalled();
    });
});
