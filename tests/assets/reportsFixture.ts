/**
 * The parts of templates/admin/reports.html.twig and admin/components/reports_table.html.twig the
 * reports script reads, by the same ids, data-roles and data attributes. ReportsFixtureContractTest
 * checks the ids and data-roles against the rendered pages.
 */

export interface RowOptions {
    readonly id: number;
    readonly kind?: string;
    readonly state?: string;
    readonly comment?: string;
    readonly holidayId?: string;
    readonly name?: string;
    readonly description?: string;
    readonly date?: string;
    readonly country?: string;
    readonly type?: string;
    readonly datetime?: string;
    readonly userId?: string;
    readonly userName?: string;
    readonly userEmail?: string;
    readonly userAvatar?: string;
    readonly banned?: boolean;
    readonly banReason?: string;
    readonly platform?: string;
    readonly realDevice?: string;
    readonly deviceCountry?: string;
    readonly osVersion?: string;
    readonly appVersion?: string;
    readonly appBuild?: string;
    readonly referredName?: string;
    readonly referredDescription?: string;
    readonly referredLang?: string;
    readonly detailHref?: string;
}

const STATES = ['REPORTED', 'APPLIED', 'DECLINED', 'ON_HOLD'];

function escape(value: string): string {
    return value.replace(/&/g, '&amp;').replace(/'/g, '&#39;').replace(/</g, '&lt;');
}

function row(options: RowOptions, error: boolean): string {
    const o = {
        kind: error ? 'fixed_error' : 'fixed_suggestion',
        state: 'REPORTED', comment: '', holidayId: '', name: error ? '' : 'Dzień Kota', description: 'Opis.',
        date: error ? '' : '17.02', country: error ? '' : 'PL', type: error ? 'WRONG_DATE' : '',
        datetime: '2026-12-20T14:33:00+00:00', userId: 'uid-1', userName: 'Ala', userEmail: 'ala@example.com',
        userAvatar: '', banned: false, banReason: '', platform: 'android', realDevice: 'Pixel 9', deviceCountry: 'PL',
        osVersion: '16', appVersion: '3.2.0', appBuild: '320', referredName: '', referredDescription: '', referredLang: '',
        detailHref: '', ...options,
    };
    const attributes: Record<string, string> = {
        'kind': o.kind, 'id': String(o.id), 'state': o.state, 'comment': o.comment, 'holiday-id': o.holidayId,
        'report-name': o.name, 'report-description': o.description, 'report-date': o.date, 'report-country': o.country,
        'report-type': o.type, 'report-datetime': o.datetime, 'report-user-id': o.userId, 'report-user-name': o.userName,
        'report-user-email': o.userEmail, 'report-user-avatar': o.userAvatar, 'report-user-banned': o.banned ? '1' : '',
        'report-user-ban-reason': o.banReason, 'platform': o.platform, 'real-device': o.realDevice,
        'device-country': o.deviceCountry, 'os-version': o.osVersion, 'app-version': o.appVersion, 'app-build': o.appBuild,
        'referred-name': o.referredName, 'referred-description': o.referredDescription, 'referred-lang': o.referredLang,
        'detail-href': o.detailHref,
    };
    const data = Object.entries(attributes).map(([key, value]) => `data-${key}='${escape(value)}'`).join(' ');
    return `
        <tr class='report-row' role='button' tabindex='0' ${data}>
            <td data-sort-value='${o.id}'>${o.id}</td>
            <td data-sort-value='${o.name}'>${o.name}</td>
            <td data-sort-value='${o.state}'>
                <span class='badge report-state report-state-${o.state.toLowerCase()}' data-role='state-badge'>${o.state}</span>
                <button type='button' class='btn btn-comment-icon ${o.comment ? '' : 'd-none'}' data-role='comment-popover'
                        data-bs-content='${escape(o.comment)}'><i class='bi bi-chat-left-text-fill'></i></button>
            </td>
            <td>
                <span class='badge ban-badge ${o.banned ? '' : 'd-none'}' data-role='user-ban-badge' title='${escape(o.banReason)}'>Banned</span>
            </td>
            <td><a href='/admin/holiday/fixed/1' class='holiday-link'>open</a></td>
        </tr>`;
}

function userActions(prefix: string): string {
    return `
        <span class='badge ban-badge d-none' id='${prefix}BanBadge'>Banned</span>
        <button type='button' id='${prefix}BanBtn' data-role='ban-open' data-user-id=''>Ban</button>
        <button type='button' class='d-none' id='${prefix}UnbanBtn' data-role='unban-open' data-user-id=''>Unban</button>
        <button type='button' class='user-id-copy' id='${prefix}UserId'></button>`;
}

function stateDropdown(hiddenId: string): string {
    const items = STATES.map(state => `<li><button type='button' class='dropdown-item' data-value='${state}'>${state}</button></li>`).join('');
    return `
        <span class='badge report-state' data-role='state-toggle-badge'></span>
        <ul class='dropdown-menu state-dropdown-menu'>${items}</ul>
        <input type='hidden' id='${hiddenId}'>`;
}

function reporter(prefix: string): string {
    return `
        <span id='${prefix}Datetime'></span>
        <div class='report-device-bar' id='${prefix}Pills'></div>
        <span class='report-user-avatar' id='${prefix}Avatar'><img alt='' class='report-user-avatar-img d-none'><i class='bi bi-person-circle'></i></span>
        <span id='${prefix}User'></span>
        <span id='${prefix}Role'>Reporter</span>
        ${userActions(prefix)}`;
}

function suggestionModal(): string {
    return `
        <div class='modal' id='moderateSuggestionModal' data-moderate-url='/admin/reports/moderate' data-delete-url='/admin/reports/delete'>
            ${reporter('suggestionReport')}
            <div id='suggestionReportName'></div>
            <span id='suggestionReportDate'></span>
            <span id='suggestionReportCountry'></span>
            <div id='suggestionReportDescription'></div>
            <input type='hidden' id='suggestionKind'>
            <input type='hidden' id='suggestionId'>
            ${stateDropdown('suggestionState')}
            <input type='number' id='suggestionHolidayId'>
            <textarea id='suggestionComment'></textarea>
            <div class='alert d-none' id='suggestionError'></div>
            <button type='button' id='suggestionDelete'>Delete</button>
            <button type='button' id='suggestionSave'>Save</button>
        </div>`;
}

function errorModal(): string {
    return `
        <div class='modal' id='moderateErrorModal' data-moderate-url='/admin/reports/moderate' data-delete-url='/admin/reports/delete'>
            ${reporter('errorReport')}
            <div id='referredHolidayCard'>
                <div id='referredHolidayContent' tabindex='0'>
                    <span id='referredHolidayName'></span>
                    <span id='referredHolidayLang'></span>
                    <div id='referredHolidayDescription'></div>
                </div>
                <div class='d-none' id='referredHolidayEmpty'>No referred holiday.</div>
            </div>
            <div id='errorReportType'></div>
            <div id='errorReportDescription'></div>
            <input type='hidden' id='errorKind'>
            <input type='hidden' id='errorId'>
            ${stateDropdown('errorState')}
            <textarea id='errorComment'></textarea>
            <div class='alert d-none' id='errorError'></div>
            <button type='button' id='errorDelete'>Delete</button>
            <button type='button' id='errorSave'>Save</button>
        </div>`;
}

export function mountReports(rows: readonly RowOptions[], error = false): void {
    const pending = rows.filter(r => (r.state ?? 'REPORTED') === 'REPORTED').length;
    document.body.innerHTML = `
        <div class='reports-pane' id='fixed-suggestions'>
            <span data-role='total-count'>${rows.length}</span>
            <span data-role='total-noun'>${rows.length === 1 ? 'report' : 'reports'}</span>
            <span class='${pending > 0 ? '' : 'd-none'}' data-role='pending-pill'><span data-role='pending-count'>${pending}</span></span>
            <table class='reports-table'>
                <thead><tr><th data-sort='index'>#</th><th data-sort='name'>Name</th><th data-sort='state'>State</th><th>User</th><th></th></tr></thead>
                <tbody>${rows.map(r => row(r, error)).join('')}</tbody>
            </table>
        </div>
        ${error ? errorModal() : suggestionModal()}
        <div class='modal' id='reportDeleteConfirmModal'><button type='button' id='reportDeleteConfirm'>Yes, delete</button></div>`;
}

export function byId<T extends HTMLElement>(id: string): T {
    const element = document.getElementById(id);
    if (!element) {
        throw new Error(`No #${id} on the page`);
    }
    return element as T;
}

export function reportRow(id: number): HTMLElement | null {
    return document.querySelector<HTMLElement>(`tr.report-row[data-id='${id}']`);
}
