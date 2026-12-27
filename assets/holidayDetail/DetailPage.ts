import * as bootstrap from 'bootstrap';
import axios from 'axios';
import {showToast} from '../toast';
import {FactStore} from './FactStore';
import {MetadataPanel} from './MetadataPanel';
import {SourcePanel} from './SourcePanel';
import {TranslationsPanel} from './TranslationsPanel';
import {GenerateContext, Kind, LanguageDef, TagDefinition, TranslationEntry} from './types';

const SPINNER_ICON = 'bi bi-arrow-repeat spin-icon';

interface SaveResponse {
    readonly success: boolean;
    readonly errors?: string[];
    readonly redirect?: string;
}

function parseJson<T>(text: string | null | undefined, fallback: T): T {
    if (!text) {
        return fallback;
    }
    try {
        return JSON.parse(text) as T;
    } catch {
        return fallback;
    }
}

function serverErrors(err: unknown): string[] | undefined {
    return (err as {response?: {data?: {errors?: string[]}}}).response?.data?.errors;
}

/** A button whose icon spins while `loading`; the icon it had is kept to come back to. */
function renderLoading(button: HTMLButtonElement, idleIcon: string, loading: boolean): void {
    const icon = button.querySelector('i');
    if (icon) {
        icon.className = loading ? SPINNER_ICON : idleIcon;
    }
}

/**
 * The holiday detail page (/admin/holiday/{kind}/{id|new}), composed of three panels. Every panel
 * owns its part of the DOM and reports changes through onChange; the page then re-renders what
 * depends on more than one panel - the Save button and the AI buttons. Its own state is whether a
 * save or a delete is running, how many AI generations are, and the error to show.
 *
 * While any generation runs, Save, Delete and Cancel are locked and leaving the page asks first: the
 * answer would be lost, and the request is paid for either way.
 */
export class DetailPage {
    private readonly isNew: boolean;
    private readonly saveUrl: string;
    private readonly deleteUrl: string;
    private readonly backUrl: string;
    private readonly csrfToken: string;
    private readonly metadata: MetadataPanel;
    private readonly source: SourcePanel;
    private readonly translations: TranslationsPanel;
    private readonly saveBtn = document.getElementById('detail-save') as HTMLButtonElement;
    private readonly saveIcon: string;
    private readonly errorBox = document.getElementById('detail-error') as HTMLElement;
    private readonly deleteBtn = document.getElementById('detail-delete') as HTMLButtonElement | null;
    private readonly cancelLink = document.getElementById('detail-cancel') as HTMLAnchorElement | null;
    private saving = false;
    private generations = 0;
    private error = '';

    constructor(root: HTMLElement) {
        const kind = (root.dataset.kind ?? 'fixed') as Kind;
        this.isNew = root.dataset.isNew === '1';
        this.saveUrl = root.dataset.saveUrl ?? '';
        this.deleteUrl = root.dataset.deleteUrl ?? '';
        this.backUrl = root.dataset.backUrl ?? '';
        this.csrfToken = root.dataset.csrfToken ?? '';
        this.saveIcon = this.saveBtn.querySelector('i')?.className ?? '';

        const onChange = (): void => this.render();
        const factStore = new FactStore();
        const context: GenerateContext = {
            date: () => this.metadata.generateDate(),
            dateReady: () => this.metadata.dateReady(),
            sourceName: () => this.source.name(),
            sourceDescription: () => this.source.descriptionText(),
            country: () => this.metadata.country(),
            facts: {
                find: (ownName, date) => factStore.find({
                    name: this.source.name() || ownName,
                    date,
                    country: this.metadata.country(),
                    sourceUrls: this.sourceUrls(),
                }),
                forget: () => factStore.forget(),
            },
            generating: busy => this.generating(busy),
        };
        this.metadata = new MetadataPanel(kind, parseJson<TagDefinition[]>(root.dataset.tags, []), onChange);
        this.source = new SourcePanel(context, onChange);
        this.translations = new TranslationsPanel(
            parseJson<LanguageDef[]>(root.dataset.targets, []),
            parseJson<Record<string, TranslationEntry>>(document.getElementById('translations-data')?.textContent, {}),
            this.isNew,
            context,
            onChange,
        );

        this.useFixedDropdowns();
        this.saveBtn.addEventListener('click', () => void this.save());
        this.attachDelete();
        this.guardLeaving();
        this.render();
    }

    /** Every Source URL on the page once, the Polish one first. */
    private sourceUrls(): string[] {
        const urls = [this.source.sourceUrl(), ...this.translations.sourceUrls()].filter(url => url !== '');
        return [...new Set(urls)];
    }

    private generating(busy: boolean): void {
        this.generations += busy ? 1 : -1;
        this.render();
    }

    private guardLeaving(): void {
        this.cancelLink?.addEventListener('click', event => {
            if (this.generations > 0) {
                event.preventDefault();
            }
        });
        globalThis.addEventListener('beforeunload', event => {
            if (this.generations > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    }

    private hasPendingChanges(): boolean {
        if (this.isNew) {
            return this.source.name() !== '';
        }
        return this.metadata.isDirty() || this.source.isDirty() || this.translations.hasPendingChanges();
    }

    private render(): void {
        const generating = this.generations > 0;
        this.saveBtn.disabled = this.saving || generating || !this.hasPendingChanges();
        if (this.deleteBtn) {
            this.deleteBtn.disabled = generating;
        }
        if (this.cancelLink) {
            this.cancelLink.classList.toggle('disabled', generating);
            this.cancelLink.setAttribute('aria-disabled', String(generating));
        }
        renderLoading(this.saveBtn, this.saveIcon, this.saving);
        this.errorBox.textContent = this.error;
        this.errorBox.classList.toggle('d-none', this.error === '');
        this.source.render();
        this.translations.render();
    }

    /** The dropdowns inside scrolling panels would be clipped with Popper's default absolute strategy. */
    private useFixedDropdowns(): void {
        for (const id of ['translate-add-btn', 'meta-tag-add']) {
            const el = document.getElementById(id);
            if (el) {
                bootstrap.Dropdown.getOrCreateInstance(el, {
                    popperConfig: (defaultConfig: Record<string, unknown>) => ({...defaultConfig, strategy: 'fixed'}),
                });
            }
        }
    }

    private async save(): Promise<void> {
        this.error = '';
        const metadata = this.metadata.payload();
        if (!metadata) {
            this.render();
            return;
        }
        this.saving = true;
        this.render();
        try {
            const res = await axios.post<SaveResponse>(this.saveUrl, {
                _token: this.csrfToken,
                source: this.source.payload(),
                metadata,
                translations: this.translations.payload(),
            });
            if (res.data.success) {
                if (this.isNew && res.data.redirect) {
                    globalThis.location.assign(res.data.redirect);
                    return;
                }
                showToast('success', 'Holiday saved.');
                globalThis.location.reload();
                return;
            }
        } catch (err: unknown) {
            this.error = serverErrors(err)?.join(', ') ?? 'Failed to save.';
        }
        this.saving = false;
        this.render();
    }

    private attachDelete(): void {
        const deleteBtn = this.deleteBtn;
        const confirmBtn = document.getElementById('detail-delete-confirm') as HTMLButtonElement | null;
        const modalEl = document.getElementById('delete-confirm-modal');
        if (this.isNew || this.deleteUrl === '' || !deleteBtn || !confirmBtn || !modalEl) {
            return;
        }
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        const confirmIcon = confirmBtn.querySelector('i')?.className ?? '';
        deleteBtn.addEventListener('click', () => modal.show());
        confirmBtn.addEventListener('click', async () => {
            confirmBtn.disabled = true;
            renderLoading(confirmBtn, confirmIcon, true);
            try {
                const res = await axios.post<SaveResponse>(this.deleteUrl, {_token: this.csrfToken});
                if (res.data.success) {
                    globalThis.location.assign(this.backUrl);
                    return;
                }
            } catch (err: unknown) {
                this.error = serverErrors(err)?.join(', ') ?? 'Failed to delete.';
                this.render();
            }
            confirmBtn.disabled = false;
            renderLoading(confirmBtn, confirmIcon, false);
            modal.hide();
        });
    }
}
