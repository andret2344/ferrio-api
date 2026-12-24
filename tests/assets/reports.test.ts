import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {byId, mountReports, reportRow, RowOptions} from './reportsFixture';

/**
 * Bootstrap's modals and popovers, reduced to what the reports script relies on: show(trigger) fires
 * show.bs.modal with the trigger as relatedTarget, hide() fires hidden.bs.modal once it returns.
 */
const bootstrapMock = vi.hoisted(() => {
    const modals = new Map<HTMLElement, {show: (trigger?: HTMLElement) => void; hide: () => void; shown: boolean}>();
    const popovers = new Map<HTMLElement, {dispose: () => void}>();
    function modal(element: HTMLElement) {
        let instance = modals.get(element);
        if (!instance) {
            const created = {
                shown: false,
                show(trigger?: HTMLElement) {
                    created.shown = true;
                    const event = new Event('show.bs.modal');
                    Object.defineProperty(event, 'relatedTarget', {value: trigger ?? null});
                    element.dispatchEvent(event);
                },
                hide() {
                    created.shown = false;
                    // Bootstrap fires it after the closing animation, never inside hide().
                    queueMicrotask(() => element.dispatchEvent(new Event('hidden.bs.modal')));
                },
            };
            instance = created;
            modals.set(element, created);
        }
        return instance;
    }
    class Popover {
        constructor(readonly element: HTMLElement) {
            popovers.set(element, this);
        }

        static getInstance(element: HTMLElement): Popover | undefined {
            return popovers.get(element) as Popover | undefined;
        }

        dispose(): void {
            popovers.delete(this.element);
        }
    }
    return {modals, popovers, Modal: {getOrCreateInstance: modal, getInstance: (element: HTMLElement) => modals.get(element) ?? null}, Popover};
});

vi.mock('bootstrap', () => ({Modal: bootstrapMock.Modal, Popover: bootstrapMock.Popover}));
vi.mock('../../assets/modalStack', () => ({liftModal: vi.fn()}));
vi.mock('../../assets/userIdCopy', () => ({initUserIdCopy: vi.fn()}));
vi.mock('../../assets/users', () => ({USER_UPDATED_EVENT: 'ferrio:user-updated'}));

const fetchMock = vi.fn();

function answer(status: number, payload: unknown): void {
    fetchMock.mockResolvedValueOnce({ok: status < 400, status, json: async () => payload});
}

function lastBody(): Record<string, unknown> {
    return JSON.parse(fetchMock.mock.calls[fetchMock.mock.calls.length - 1][1].body as string);
}

async function open(rows: readonly RowOptions[], error = false): Promise<void> {
    mountReports(rows, error);
    bootstrapMock.modals.clear();
    bootstrapMock.popovers.clear();
    vi.resetModules();
    const listen = vi.spyOn(document, 'addEventListener');
    await import('../../assets/reports');
    const start = [...listen.mock.calls].reverse().find(([event]) => event === 'DOMContentLoaded')?.[1] as () => void;
    listen.mockRestore();
    start();
}

async function settle(): Promise<void> {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

function shown(id: string): boolean {
    return bootstrapMock.modals.get(byId(id))?.shown ?? false;
}

function pickState(modalId: string, state: string): void {
    byId(modalId).querySelector<HTMLButtonElement>(`.state-dropdown-menu [data-value='${state}']`)!.click();
}

function type(id: string, value: string): void {
    const field = byId<HTMLInputElement | HTMLTextAreaElement>(id);
    field.value = value;
    field.dispatchEvent(new Event('input', {bubbles: true}));
}

function text(id: string): string {
    return byId(id).textContent ?? '';
}

beforeEach(() => {
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('opening a suggestion', () => {
    it('fills the modal from the row and starts with Save disabled', async () => {
        await open([{id: 5, state: 'ON_HOLD', comment: 'Later.', holidayId: '12', userAvatar: 'https://example.org/a.png'}]);

        reportRow(5)!.click();

        expect(shown('moderateSuggestionModal')).toBe(true);
        expect(text('suggestionReportName')).toBe('Dzień Kota');
        expect(text('suggestionReportDate')).toBe('17.02');
        expect(text('suggestionReportCountry')).toBe('PL');
        expect(text('suggestionReportDescription')).toBe('Opis.');
        expect(text('suggestionReportDatetime')).toMatch(/^2026-12-20 \d\d:33$/);
        expect(text('suggestionReportUser')).toBe('Ala (ala@example.com)');
        expect(byId<HTMLInputElement>('suggestionKind').value).toBe('fixed_suggestion');
        expect(byId<HTMLInputElement>('suggestionId').value).toBe('5');
        expect(byId<HTMLInputElement>('suggestionState').value).toBe('ON_HOLD');
        expect(byId('moderateSuggestionModal').querySelector('[data-role="state-toggle-badge"]')!.className)
            .toBe('badge report-state report-state-on_hold');
        expect(byId<HTMLTextAreaElement>('suggestionComment').value).toBe('Later.');
        expect(byId<HTMLInputElement>('suggestionHolidayId').value).toBe('12');
        expect(byId<HTMLButtonElement>('suggestionSave').disabled).toBe(true);
        expect(byId<HTMLImageElement>('suggestionReportAvatar').querySelector('img')!.src).toBe('https://example.org/a.png');
        expect(byId('suggestionReportUserId').dataset.userId).toBe('uid-1');
        expect(byId('suggestionReportUserId').classList.contains('d-none')).toBe(false);
    });

    it('shows every device slot, a missing one as a muted dash', async () => {
        await open([{id: 1, realDevice: '', appVersion: '', appBuild: '77', deviceCountry: 'pl'}]);

        reportRow(1)!.click();

        const pills = Array.from(byId('suggestionReportPills').querySelectorAll('.device-pill'));
        expect(pills.map(pill => pill.textContent)).toEqual(['Android', '—', '🇵🇱PL', 'OS 16', 'build 77']);
        expect(pills[1].classList.contains('device-pill-empty')).toBe(true);
    });

    it('shows an empty field as a muted dash and a missing user by e-mail only', async () => {
        await open([{id: 1, description: '', userName: '', userEmail: 'ala@example.com'}]);

        reportRow(1)!.click();

        expect(text('suggestionReportDescription')).toBe('—');
        expect(byId('suggestionReportDescription').classList.contains('report-content-empty')).toBe(true);
        expect(text('suggestionReportUser')).toBe('ala@example.com');
    });

    it('shows the reporter ban state with the reason', async () => {
        await open([{id: 1, banned: true, banReason: 'Spam'}, {id: 2, userId: 'uid-2'}]);

        reportRow(1)!.click();
        expect(byId('suggestionReportBanBadge').classList.contains('d-none')).toBe(false);
        expect(byId('suggestionReportBanBadge').title).toBe('Spam');
        expect(byId('suggestionReportBanBtn').classList.contains('d-none')).toBe(true);
        expect(byId('suggestionReportUnbanBtn').classList.contains('d-none')).toBe(false);
        expect(text('suggestionReportRole')).toBe('Reporter · banned');

        reportRow(2)!.click();
        expect(byId('suggestionReportBanBadge').classList.contains('d-none')).toBe(true);
        expect(byId('suggestionReportBanBtn').dataset.userId).toBe('uid-2');
        expect(text('suggestionReportRole')).toBe('Reporter');
    });

    it('does not open from a link or button inside the row, and opens with Enter', async () => {
        await open([{id: 1}]);

        reportRow(1)!.querySelector<HTMLAnchorElement>('a')!.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(shown('moderateSuggestionModal')).toBe(false);

        reportRow(1)!.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        expect(shown('moderateSuggestionModal')).toBe(true);
    });
});

describe('saving a decision', () => {
    it('enables Save only while something differs from what the row had', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        const saveButton = byId<HTMLButtonElement>('suggestionSave');

        type('suggestionComment', 'Duplicate.');
        expect(saveButton.disabled).toBe(false);
        type('suggestionComment', '');
        expect(saveButton.disabled).toBe(true);
        pickState('moderateSuggestionModal', 'APPLIED');
        expect(saveButton.disabled).toBe(false);
        pickState('moderateSuggestionModal', 'REPORTED');
        type('suggestionHolidayId', '3');
        expect(saveButton.disabled).toBe(false);
    });

    it('posts the decision and updates the row, its comment and the pending count', async () => {
        await open([{id: 1}, {id: 2}]);
        reportRow(1)!.click();
        pickState('moderateSuggestionModal', 'APPLIED');
        type('suggestionComment', 'Added.');
        type('suggestionHolidayId', '9');
        answer(200, {report_state: 'APPLIED', comment: 'Added.', holiday_id: 9});

        byId('suggestionSave').click();
        await settle();

        expect(fetchMock.mock.calls[0][0]).toBe('/admin/reports/moderate');
        expect(lastBody()).toEqual({kind: 'fixed_suggestion', id: 1, report_state: 'APPLIED', comment: 'Added.', holiday_id: '9'});
        const row = reportRow(1)!;
        expect(row.dataset.state).toBe('APPLIED');
        expect(row.dataset.comment).toBe('Added.');
        expect(row.dataset.holidayId).toBe('9');
        expect(row.querySelector('[data-role="state-badge"]')!.className).toBe('badge report-state report-state-applied');
        const comment = row.querySelector<HTMLElement>('[data-role="comment-popover"]')!;
        expect(comment.classList.contains('d-none')).toBe(false);
        expect(comment.dataset.bsContent).toBe('Added.');
        expect(bootstrapMock.popovers.has(comment)).toBe(true);
        expect(document.querySelector('[data-role="pending-count"]')!.textContent).toBe('1');
        expect(shown('moderateSuggestionModal')).toBe(false);
    });

    it('tells the sidebar that the counts changed', async () => {
        const changed = vi.fn();
        document.addEventListener('ferrio:counts-changed', changed);
        await open([{id: 1}]);
        reportRow(1)!.click();
        pickState('moderateSuggestionModal', 'DECLINED');
        answer(200, {report_state: 'DECLINED', comment: null, holiday_id: null});

        byId('suggestionSave').click();
        await settle();

        document.removeEventListener('ferrio:counts-changed', changed);
        expect(changed).toHaveBeenCalledTimes(1);
    });

    it('hides the pending pill once nothing is pending', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        pickState('moderateSuggestionModal', 'DECLINED');
        answer(200, {report_state: 'DECLINED', comment: ''});

        byId('suggestionSave').click();
        await settle();

        expect(document.querySelector('[data-role="pending-pill"]')!.classList.contains('d-none')).toBe(true);
        expect(reportRow(1)!.querySelector('[data-role="comment-popover"]')!.classList.contains('d-none')).toBe(true);
    });

    it('marks a refused holiday id and shows the error, keeping the modal open', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        type('suggestionHolidayId', '999');
        answer(422, {error: 'No such holiday.', field: 'holiday_id'});

        byId('suggestionSave').click();
        await settle();

        expect(byId('suggestionHolidayId').classList.contains('is-invalid')).toBe(true);
        expect(text('suggestionError')).toBe('No such holiday.');
        expect(byId('suggestionError').classList.contains('d-none')).toBe(false);
        expect(byId<HTMLButtonElement>('suggestionSave').disabled).toBe(false);
        expect(shown('moderateSuggestionModal')).toBe(true);

        type('suggestionHolidayId', '998');
        expect(byId('suggestionHolidayId').classList.contains('is-invalid')).toBe(false);
    });

    it('clears the previous error when the modal opens again', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        type('suggestionComment', 'x');
        answer(500, {});
        byId('suggestionSave').click();
        await settle();
        expect(text('suggestionError')).toBe('HTTP 500');

        reportRow(1)!.click();
        expect(byId('suggestionError').classList.contains('d-none')).toBe(true);
        expect(text('suggestionError')).toBe('');
    });
});

describe('deleting a report', () => {
    it('asks first, then removes the row and updates the totals', async () => {
        await open([{id: 1}, {id: 2, state: 'APPLIED'}]);
        reportRow(1)!.click();

        byId('suggestionDelete').click();
        expect(shown('reportDeleteConfirmModal')).toBe(true);
        expect(fetchMock).not.toHaveBeenCalled();

        answer(200, {});
        byId('reportDeleteConfirm').click();
        await settle();

        expect(fetchMock.mock.calls[0][0]).toBe('/admin/reports/delete');
        expect(lastBody()).toEqual({kind: 'fixed_suggestion', id: 1});
        expect(reportRow(1)).toBeNull();
        expect(document.querySelector('[data-role="total-count"]')!.textContent).toBe('1');
        expect(document.querySelector('[data-role="total-noun"]')!.textContent).toBe('report');
        expect(document.querySelector('[data-role="pending-pill"]')!.classList.contains('d-none')).toBe(true);
        expect(shown('moderateSuggestionModal')).toBe(false);
    });

    it('does nothing when the confirmation is closed without confirming', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        byId('suggestionDelete').click();
        bootstrapMock.modals.get(byId('reportDeleteConfirmModal'))!.hide();
        await settle();

        byId('reportDeleteConfirm').click();
        await settle();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(reportRow(1)).not.toBeNull();
    });

    it('shows a refused delete in the modal', async () => {
        await open([{id: 1}]);
        reportRow(1)!.click();
        byId('suggestionDelete').click();
        answer(403, {error: 'Forbidden.'});

        byId('reportDeleteConfirm').click();
        await settle();

        expect(text('suggestionError')).toBe('Forbidden.');
        expect(reportRow(1)).not.toBeNull();
        expect(byId<HTMLButtonElement>('suggestionDelete').disabled).toBe(false);
    });
});

describe('error reports', () => {
    it('show the report type and the referred holiday, which opens its page', async () => {
        await open([{
            id: 3, referredName: 'Dzień Kota', referredDescription: 'O kotach.', referredLang: 'en',
            detailHref: '/admin/holiday/fixed/1',
        }], true);

        reportRow(3)!.click();

        expect(shown('moderateErrorModal')).toBe(true);
        expect(text('errorReportType')).toBe('Wrong date');
        expect(text('referredHolidayName')).toBe('Dzień Kota');
        expect(text('referredHolidayLang')).toBe('EN');
        expect(text('referredHolidayDescription')).toBe('O kotach.');
        expect(byId('referredHolidayEmpty').classList.contains('d-none')).toBe(true);
        expect(byId('referredHolidayContent').classList.contains('clickable')).toBe(true);
        expect(byId('referredHolidayContent').getAttribute('role')).toBe('button');
        expect(byId<HTMLInputElement>('errorKind').value).toBe('fixed_error');
    });

    it('say so when no holiday is referred', async () => {
        await open([{id: 3}], true);

        reportRow(3)!.click();

        expect(byId('referredHolidayEmpty').classList.contains('d-none')).toBe(false);
        expect(byId('referredHolidayContent').classList.contains('d-none')).toBe(true);
        expect(byId('referredHolidayContent').classList.contains('clickable')).toBe(false);
    });

    it('save without a holiday id', async () => {
        await open([{id: 3}], true);
        reportRow(3)!.click();
        pickState('moderateErrorModal', 'APPLIED');
        answer(200, {report_state: 'APPLIED', comment: ''});

        byId('errorSave').click();
        await settle();

        expect(lastBody()).toEqual({kind: 'fixed_error', id: 3, report_state: 'APPLIED', comment: ''});
    });
});

describe('a ban changed elsewhere', () => {
    it('patches the rows and the open modal of that user', async () => {
        await open([{id: 1}, {id: 2, userId: 'uid-2'}]);
        reportRow(1)!.click();

        document.dispatchEvent(new CustomEvent('ferrio:user-updated', {
            detail: {userId: 'uid-1', banned: true, reason: 'Spam', deletedReports: 0},
        }));

        const badge = reportRow(1)!.querySelector<HTMLElement>('[data-role="user-ban-badge"]')!;
        expect(badge.classList.contains('d-none')).toBe(false);
        expect(badge.title).toBe('Spam');
        expect(reportRow(1)!.dataset.reportUserBanned).toBe('1');
        expect(reportRow(2)!.querySelector('[data-role="user-ban-badge"]')!.classList.contains('d-none')).toBe(true);
        expect(byId('suggestionReportBanBadge').classList.contains('d-none')).toBe(false);
        expect(byId('suggestionReportUnbanBtn').classList.contains('d-none')).toBe(false);

        reportRow(2)!.click();
        reportRow(1)!.click();
        expect(text('suggestionReportRole')).toBe('Reporter · banned');
    });
});

describe('sorting', () => {
    it('sorts by a column, numbers as numbers, and flips on the next click', async () => {
        await open([{id: 10, name: 'B'}, {id: 9, name: 'C'}, {id: 100, name: 'A'}]);
        const ids = () => Array.from(document.querySelectorAll<HTMLElement>('tr.report-row')).map(row => row.dataset.id);
        const header = (name: string) => document.querySelector<HTMLElement>(`th[data-sort='${name}']`)!;

        header('index').click();
        expect(ids()).toEqual(['9', '10', '100']);
        expect(header('index').classList.contains('sort-asc')).toBe(true);
        header('index').click();
        expect(ids()).toEqual(['100', '10', '9']);
        expect(header('index').classList.contains('sort-desc')).toBe(true);

        header('name').click();
        expect(ids()).toEqual(['100', '10', '9']);
        expect(header('index').classList.contains('sort-desc')).toBe(false);
        expect(header('name').classList.contains('sortable')).toBe(true);
    });
});
