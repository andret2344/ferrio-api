/**
 * The parts of templates/admin/holiday_detail.html.twig the page script reads, by the same ids and
 * data-roles. Keep it in step with the template: a renamed id there breaks the page, not these tests.
 */

export interface FixtureOptions {
    readonly kind?: 'fixed' | 'floating';
    readonly isNew?: boolean;
    readonly day?: string;
    readonly month?: string;
    readonly algorithm?: string;
    readonly algorithmArgs?: string;
    readonly sourceName?: string;
    readonly sourceDescription?: string;
    readonly sourceUrl?: string;
    readonly sourceUrlFromAgent?: boolean;
    readonly translations?: Record<string, {name: string; description: string | null; url?: string; ai_generated?: boolean}>;
    readonly selectedTags?: number[];
}

export const TARGETS = [{code: 'en', name: 'English'}, {code: 'de', name: 'German'}];
export const TAGS = [{id: 1, slug: 'food', name: 'Jedzenie'}, {id: 2, slug: 'nature', name: 'Natura'}];

function escape(value: string): string {
    return value.replace(/&/g, '&amp;').replace(/'/g, '&#39;').replace(/</g, '&lt;');
}

function metadataHtml(options: FixtureOptions): string {
    if ((options.kind ?? 'fixed') === 'fixed') {
        return `
            <input type='number' id='meta-day' value='${options.day ?? '15'}'>
            <input type='number' id='meta-month' value='${options.month ?? '8'}'>`;
    }
    const examples = escape(JSON.stringify({easter_offset: '{"offset": 60}', earth_hour: ''}));
    return `
        <select id='meta-algorithm' data-examples='${examples}'>
            <option value='easter_offset' ${options.algorithm !== 'earth_hour' ? 'selected' : ''}>Easter offset</option>
            <option value='earth_hour' ${options.algorithm === 'earth_hour' ? 'selected' : ''}>Earth hour</option>
        </select>
        <textarea id='meta-algorithm-args'>${escape(options.algorithmArgs ?? '')}</textarea>
        <button type='button' id='meta-algorithm-args-fill'><i class='bi bi-magic'></i></button>
        <div id='meta-algorithm-args-error'></div>`;
}

export function mountDetailPage(options: FixtureOptions = {}): void {
    const isNew = options.isNew ?? false;
    const unverified = options.sourceUrlFromAgent
        ? `<div class='source-url-unverified' id='source-url-unverified'>From the agent, not checked</div>`
        : '';
    document.body.innerHTML = `
        <main data-page='admin-holiday-detail' data-kind='${options.kind ?? 'fixed'}' data-holiday-id='${isNew ? '' : '7'}'
              data-is-new='${isNew ? '1' : '0'}' data-save-url='/save' data-delete-url='${isNew ? '' : '/delete'}'
              data-back-url='/back' data-csrf-token='token'
              data-targets='${escape(JSON.stringify(TARGETS))}' data-tags='${escape(JSON.stringify(TAGS))}'>
            ${metadataHtml(options)}
            <select id='meta-country'><option value='null'>International</option><option value='PL' selected>PL</option></select>
            <input type='checkbox' id='meta-mature'>
            <div class='tag-picker' id='meta-tags' data-selected='${JSON.stringify(options.selectedTags ?? [])}'>
                <div id='meta-tag-chips'></div>
                <button type='button' id='meta-tag-add'></button>
                <ul id='meta-tag-menu'></ul>
            </div>
            <textarea id='source-name'>${escape(options.sourceName ?? 'Dzień Kota')}</textarea>
            <textarea id='source-description'>${escape(options.sourceDescription ?? 'Opis.')}</textarea>
            <button type='button' id='source-description-ai'><i class='bi bi-stars'></i></button>
            <div class='ai-date-note d-none' id='source-date-note'></div>
            <div class='fact-report d-none' id='source-fact-report'></div>
            <input type='url' id='source-url' value='${escape(options.sourceUrl ?? '')}'>
            <a class='d-none' id='source-url-visit'></a>
            <div class='url-suggestions d-none' id='source-url-suggestions'></div>
            ${unverified}
            <input type='checkbox' id='source-ai-generated'>
            <div id='translate-sections'></div>
            <div class='translate-add'>
                <button type='button' id='translate-add-btn'></button>
                <ul id='translate-add-menu'></ul>
            </div>
            <div class='alert d-none' id='detail-error'></div>
            ${isNew ? '' : `<button type='button' id='detail-delete'></button>`}
            <a href='/back' id='detail-cancel'>Cancel</a>
            <button type='button' id='detail-save' disabled><i class='bi bi-check-lg me-1'></i>Save</button>
            ${isNew ? '' : `<div id='delete-confirm-modal'></div><button type='button' id='detail-delete-confirm'><i class='bi bi-trash me-1'></i></button>`}
            <div id='toast-container'></div>
        </main>
        <script type='application/json' id='translations-data'>${JSON.stringify(options.translations ?? {})}</script>
        <template id='translate-section-template'>
            <section class='translate-section'>
                <span data-role='lang-code'></span>
                <span data-role='lang-name'></span>
                <button type='button' data-role='remove'></button>
                <label data-role='name-label'>Name</label>
                <input type='text' data-role='name-input'/>
                <button type='button' data-role='ai-name'><i class='bi bi-stars'></i></button>
                <label data-role='description-label'>Description</label>
                <textarea data-role='description-input'></textarea>
                <button type='button' data-role='ai-description'><i class='bi bi-stars'></i></button>
                <div class='fact-report d-none' data-role='fact-report'></div>
                <label data-role='url-label'>Source URL</label>
                <input type='url' data-role='url-input'/>
                <a class='d-none' data-role='url-visit'></a>
                <div class='url-suggestions d-none' data-role='url-suggestions'></div>
                <input type='checkbox' data-role='ai-generated'/>
                <label data-role='ai-generated-label'>AI-generated content</label>
            </section>
        </template>`;
}

export function byId<T extends HTMLElement>(id: string): T {
    const element = document.getElementById(id);
    if (!element) {
        throw new Error(`No #${id} on the page`);
    }
    return element as T;
}

export function section(code: string): HTMLElement {
    const element = document.querySelector<HTMLElement>(`.translate-section[data-lang-code='${code}']`);
    if (!element) {
        throw new Error(`No ${code} translation section`);
    }
    return element;
}

export function role<T extends HTMLElement>(root: HTMLElement, name: string): T {
    return root.querySelector<T>(`[data-role='${name}']`)!;
}

export function type(element: HTMLInputElement | HTMLTextAreaElement, value: string): void {
    element.value = value;
    element.dispatchEvent(new Event('input', {bubbles: true}));
}

export function toggle(element: HTMLInputElement | HTMLSelectElement, value?: string): void {
    if (element instanceof HTMLSelectElement) {
        element.value = value ?? '';
    } else {
        element.checked = !element.checked;
    }
    element.dispatchEvent(new Event('change', {bubbles: true}));
}

export function addTranslation(code: string): void {
    const item = Array.from(document.querySelectorAll<HTMLButtonElement>('#translate-add-menu button'))
        .find(button => button.textContent?.toLowerCase().startsWith(code));
    if (!item) {
        throw new Error(`${code} is not offered in the add menu`);
    }
    item.click();
}

/** Lets the awaited promises of a click handler settle. */
export async function settle(): Promise<void> {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
}
