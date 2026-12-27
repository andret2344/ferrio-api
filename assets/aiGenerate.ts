import axios from 'axios';
import {showToast} from './toast';

export interface FixedDate {
    readonly day: number;
    readonly month: number;
}

/** A floating holiday has no date of its own; the server reads the rule and resolves this year's. */
export interface FloatingRule {
    readonly algorithm: string;
    readonly algorithm_args: Readonly<Record<string, unknown>>;
}

export type GenerateDate = FixedDate | FloatingRule;

export interface SourceSuggestion {
    readonly url: string;
    readonly title: string;
    readonly recommended: boolean;
}

/** One thing known about the holiday, with the sentence it rests on, found by the server on the page. */
export interface Fact {
    readonly claim: string;
    readonly quote: string;
    readonly url: string;
}

export interface FactsResult {
    readonly facts: readonly Fact[];
    /** How many facts the server dropped because their quote was on no page the model opened. */
    readonly rejected: number;
    readonly sources: readonly SourceSuggestion[];
    readonly date_note: string | null;
}

interface UnsupportedSentence {
    readonly sentence: string;
    readonly reason: string;
}

/** Where a description's facts come from; a translated name needs none. */
export interface FactSource {
    /** `ownName` names the holiday when the page has no Polish name yet. */
    readonly find: (ownName: string, date: GenerateDate) => Promise<FactsResult>;
    readonly forget: () => void;
}

export interface GenerateFields {
    readonly type: 'description_pl' | 'description' | 'name';
    readonly language?: string;
    /** The field the answer is written into. */
    readonly target: HTMLTextAreaElement | HTMLInputElement;
    readonly name: () => string;
    /** The Polish name and description behind a translation: they tell the model which holiday is meant. */
    readonly sourceName?: () => string;
    readonly sourceDescription?: () => string;
    /** Null while the date or the rule is incomplete or invalid. */
    readonly date: () => GenerateDate | null;
    readonly country?: () => string | undefined;
    readonly enabled?: () => boolean;
    readonly onGenerated?: () => void;
    /** Told when a request starts (true) and when its answer, or its failure, is in (false). */
    readonly onBusyChange?: (busy: boolean) => void;
    /** The Source URL field a picked suggestion goes into. */
    readonly sourceUrl?: HTMLInputElement;
    /** Where the pages the web search returned are offered as the source. */
    readonly sourceSuggestions?: HTMLElement | null;
    /** Where a disagreement between the holiday's date and the sources is shown. */
    readonly dateNote?: HTMLElement | null;
    readonly facts?: FactSource;
    /** Where the facts and the sentences they do not cover are shown. */
    readonly factReport?: HTMLElement | null;
}

function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
}

/**
 * Offers the pages behind a generated description under its Source URL field. Nothing is written
 * into the field until the admin opens and picks one; the recommended page is marked: the saved source
 * when a fact comes from it, otherwise the page most facts come from. Titles and URLs come from web search
 * results, so they are set as text and attributes, never as markup.
 */
function showSourceSuggestions(container: HTMLElement | null, input: HTMLInputElement | null, sources: readonly SourceSuggestion[]): void {
    if (!container) {
        return;
    }
    container.replaceChildren();
    container.classList.toggle('d-none', !input || sources.length === 0);
    if (!input || sources.length === 0) {
        return;
    }

    const header = document.createElement('div');
    header.className = 'url-suggestions-header';
    const heading = document.createElement('span');
    heading.textContent = 'Pages behind the text - open one and pick the source';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close btn-close-white';
    close.title = 'Dismiss';
    close.addEventListener('click', () => showSourceSuggestions(container, input, []));
    header.append(heading, close);
    container.append(header);

    for (const source of sources) {
        const row = document.createElement('div');
        row.className = 'url-suggestion';

        const text = document.createElement('div');
        text.className = 'url-suggestion-text';
        const title = document.createElement('span');
        title.className = 'url-suggestion-title';
        title.textContent = source.title !== '' ? source.title : hostOf(source.url);
        title.title = source.url;
        const host = document.createElement('span');
        host.className = 'url-suggestion-host';
        host.textContent = hostOf(source.url);
        text.append(title, host);
        if (source.recommended) {
            const badge = document.createElement('span');
            badge.className = 'url-suggestion-badge';
            badge.textContent = 'AI pick';
            badge.title = 'The saved source if a fact comes from it, otherwise the page most facts come from';
            text.append(badge);
        }

        const visit = document.createElement('a');
        visit.className = 'btn btn-sm btn-outline-light';
        visit.href = source.url;
        visit.target = '_blank';
        visit.rel = 'noopener noreferrer';
        visit.title = 'Visit';
        const visitIcon = document.createElement('i');
        visitIcon.className = 'bi bi-box-arrow-up-right';
        visit.append(visitIcon);

        row.append(text, visit);
        if (input.value.trim() === source.url) {
            const current = document.createElement('span');
            current.className = 'url-suggestion-current';
            current.textContent = 'In use';
            row.append(current);
        } else {
            const use = document.createElement('button');
            use.type = 'button';
            use.className = 'btn btn-sm btn-outline-warning';
            use.textContent = 'Use';
            use.addEventListener('click', () => {
                input.value = source.url;
                input.dispatchEvent(new Event('input', {bubbles: true}));
                showSourceSuggestions(container, input, []);
            });
            row.append(use);
        }
        container.append(row);
    }
}

/**
 * What the search found about the date when it disagrees with the holiday's own. Shown, never
 * applied: holiday blogs disagree with each other, and the date stays the admin's decision.
 */
function showDateNote(container: HTMLElement | null, note: string | null): void {
    if (!container) {
        return;
    }
    container.replaceChildren();
    container.classList.toggle('d-none', !note);
    if (!note) {
        return;
    }
    const icon = document.createElement('i');
    icon.className = 'bi bi-calendar-x';
    const label = document.createElement('strong');
    label.textContent = 'Date check:';
    const text = document.createElement('span');
    text.textContent = note;
    container.append(icon, label, text);
}

function sentenceItem(item: UnsupportedSentence): HTMLLIElement {
    const li = document.createElement('li');
    const sentence = document.createElement('q');
    sentence.textContent = item.sentence;
    li.append(sentence);
    if (item.reason !== '') {
        li.append(` - ${item.reason}`);
    }
    return li;
}

function factItem(fact: Fact): HTMLLIElement {
    const li = document.createElement('li');
    const claim = document.createElement('div');
    claim.textContent = fact.claim;
    const quote = document.createElement('div');
    quote.className = 'fact-report-quote';
    const link = document.createElement('a');
    link.href = fact.url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.textContent = hostOf(fact.url);
    quote.append(`"${fact.quote}" - `, link);
    li.append(claim, quote);
    return li;
}

/**
 * What the generated text rests on: first the sentences the check found no fact for (null: the check
 * failed), then the facts themselves, folded, with a button to look for them anew. Everything comes
 * from web pages, so it is set as text, never as markup.
 */
function showFactReport(container: HTMLElement | null, found: FactsResult, unsupported: readonly UnsupportedSentence[] | null, searchAgain: () => void): void {
    if (!container) {
        return;
    }
    container.classList.remove('d-none');

    const verdict = document.createElement('div');
    const covered = unsupported !== null && unsupported.length === 0;
    verdict.className = covered ? 'fact-report-ok' : 'fact-report-warning';
    if (unsupported === null) {
        verdict.textContent = 'The text was not compared with the facts: the check failed.';
    } else if (covered) {
        verdict.textContent = 'Every sentence is covered by the facts.';
    } else {
        verdict.textContent = 'No fact covers these sentences - check or remove them:';
        const list = document.createElement('ul');
        list.append(...unsupported.map(sentenceItem));
        verdict.append(list);
    }

    const details = document.createElement('details');
    const summary = document.createElement('summary');
    summary.textContent = `Facts found: ${found.facts.length}, dropped without a confirmed quote: ${found.rejected}`;
    const facts = document.createElement('ul');
    facts.append(...found.facts.map(factItem));
    const again = document.createElement('button');
    again.type = 'button';
    again.className = 'btn btn-sm btn-outline-light';
    again.textContent = 'Search again and rewrite';
    again.addEventListener('click', searchAgain);
    details.append(summary, facts, again);
    container.replaceChildren(verdict, details);
}

/** Long enough to read a sentence: the reason may quote the model's refusal. */
const ERROR_TOAST_MS = 10000;

/** The reason the server gave for a failed generation, e.g. that the model refused. */
function serverError(err: unknown): string | undefined {
    return (err as {response?: {data?: {error?: string}}}).response?.data?.error;
}

const SPINNER_ICON = 'bi bi-arrow-repeat spin-icon';

/**
 * Ticks an "AI-generated content" switch through its change event, so whoever listens to the switch
 * (dirty tracking) hears it as if the admin had clicked it.
 */
export function markAiGenerated(checkbox: HTMLInputElement): void {
    if (!checkbox.checked) {
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event('change', {bubbles: true}));
    }
}

/**
 * One AI sparkle button. Its state is whether a generation runs; render() derives the button from
 * that and from the `enabled` predicate, so nothing outside can unlock it mid-request. The field it
 * writes into is lent to it: disabled while the request runs, released before the answer is written,
 * so the field's own input listeners see an enabled field.
 */
export class GenerateButton {
    private busy = false;
    private readonly idleIcon: string;

    constructor(private readonly button: HTMLButtonElement, private readonly fields: GenerateFields) {
        this.idleIcon = button.querySelector('i')?.className ?? '';
        button.addEventListener('click', () => void this.generate());
        this.render();
    }

    render(): void {
        let enabled = true;
        if (this.fields.enabled) {
            enabled = this.fields.enabled();
        }
        this.button.disabled = this.busy || !enabled;
        const icon = this.button.querySelector('i');
        if (icon) {
            icon.className = this.busy ? SPINNER_ICON : this.idleIcon;
        }
    }

    private payload(name: string, date: GenerateDate, found: FactsResult | undefined): Record<string, unknown> {
        const payload: Record<string, unknown> = {...date, type: this.fields.type, name};
        if (found) {
            payload.facts = found.facts;
        }
        if (this.fields.language) {
            payload.language = this.fields.language;
        }
        const country = this.fields.country?.();
        if (country && country !== 'null') {
            payload.country = country;
        }
        const sourceName = this.fields.sourceName?.();
        if (sourceName) {
            payload.source_name = sourceName;
        }
        const sourceDescription = this.fields.sourceDescription?.();
        if (sourceDescription) {
            payload.source_description = sourceDescription;
        }
        return payload;
    }

    private readonly searchAgain = (): void => {
        if (!this.button.disabled) {
            this.fields.facts?.forget();
            void this.generate();
        }
    };

    private async generate(): Promise<void> {
        const target = this.fields.target;
        const name = this.fields.name().trim();
        const date = this.fields.date();
        if (!name || !date) {
            showToast('danger', 'Fill in the date (or a valid rule) and the name first.');
            return;
        }

        const targetWasDisabled = target.disabled;
        this.busy = true;
        target.disabled = true;
        this.render();
        this.fields.onBusyChange?.(true);
        try {
            const found = await this.fields.facts?.find(name, date);
            const res = await axios.post('/admin/api/generate', this.payload(name, date, found));
            if (res.data.error) {
                showToast('danger', res.data.error);
            } else {
                target.disabled = targetWasDisabled;
                target.value = res.data.result;
                target.dispatchEvent(new Event('input', {bubbles: true}));
                if (found) {
                    showSourceSuggestions(this.fields.sourceSuggestions ?? null, this.fields.sourceUrl ?? null, found.sources);
                    showDateNote(this.fields.dateNote ?? null, found.date_note);
                    showFactReport(this.fields.factReport ?? null, found, res.data.unsupported ?? null, this.searchAgain);
                }
                this.fields.onGenerated?.();
            }
        } catch (err) {
            showToast('danger', serverError(err) ?? 'Failed to generate.', ERROR_TOAST_MS);
        } finally {
            this.busy = false;
            target.disabled = targetWasDisabled;
            this.render();
            this.fields.onBusyChange?.(false);
        }
    }
}
