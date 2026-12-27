import {GenerateButton, markAiGenerated} from '../aiGenerate';
import {UrlField} from './UrlField';
import {GenerateContext, LanguageDef, OnChange, TranslationPayload} from './types';

export interface TranslationValues {
    readonly name: string;
    readonly description: string;
    readonly url: string;
    readonly aiGenerated: boolean;
}

export interface SectionCallbacks {
    readonly onChange: OnChange;
    readonly onRemove: (section: TranslationSection) => void;
}

/**
 * One language of the Translations panel, built from the page's <template>. Its state is what it was
 * loaded with; render() marks it dirty and refreshes its two AI buttons.
 */
export class TranslationSection {
    readonly el: HTMLElement;
    private readonly nameInput: HTMLInputElement;
    private readonly description: HTMLTextAreaElement;
    private readonly aiSwitch: HTMLInputElement;
    private readonly url: UrlField;
    private readonly buttons: GenerateButton[];
    private readonly original: string;

    constructor(
        template: HTMLTemplateElement,
        readonly language: LanguageDef,
        values: TranslationValues,
        readonly existedOnServer: boolean,
        context: GenerateContext,
        callbacks: SectionCallbacks,
    ) {
        const fragment = template.content.cloneNode(true) as DocumentFragment;
        this.el = fragment.querySelector<HTMLElement>('.translate-section')!;
        this.nameInput = this.role('name-input');
        this.description = this.role('description-input');
        this.aiSwitch = this.role('ai-generated');
        this.fill(values);
        this.url = new UrlField(this.role('url-input'), this.role('url-visit'), existedOnServer ? values.url : '', () => this.changed(callbacks.onChange));
        this.original = existedOnServer ? this.snapshot() : JSON.stringify(['', '', '', false]);

        this.nameInput.addEventListener('input', () => this.changed(callbacks.onChange));
        this.description.addEventListener('input', () => this.changed(callbacks.onChange));
        this.aiSwitch.addEventListener('change', () => this.changed(callbacks.onChange));
        this.role('remove').addEventListener('click', () => callbacks.onRemove(this));
        this.buttons = this.buildButtons(context);
        this.render();
    }

    /** Changed since loading - for a new section, anything filled in. */
    isDirty(): boolean {
        return this.snapshot() !== this.original;
    }

    /** Whether saving has something to send for this language. */
    hasPendingChanges(): boolean {
        if (this.isDirty()) {
            return true;
        }
        return !this.existedOnServer && (this.nameInput.value.trim() !== '' || this.description.value.trim() !== '');
    }

    /** What saving sends for this language, or null when there is nothing to send. */
    payload(): TranslationPayload | null {
        if (this.existedOnServer && !this.isDirty()) {
            return null;
        }
        const name = this.nameInput.value.trim();
        if (!this.existedOnServer && name === '' && this.description.value.trim() === '') {
            return null;
        }
        return {name, description: this.description.value, url: this.url.value(), ai_generated: this.aiSwitch.checked};
    }

    sourceUrl(): string {
        return this.url.value();
    }

    focus(): void {
        this.nameInput.focus();
    }

    render(): void {
        this.el.classList.toggle('translate-section-dirty', this.isDirty());
        this.buttons.forEach(button => button.render());
    }

    private changed(onChange: OnChange): void {
        this.render();
        onChange();
    }

    private role<T extends HTMLElement>(name: string): T {
        return this.el.querySelector<T>(`[data-role='${name}']`)!;
    }

    private fill(values: TranslationValues): void {
        const code = this.language.code;
        this.el.dataset.langCode = code;
        this.role('lang-code').textContent = code.toUpperCase();
        this.role('lang-name').textContent = this.language.name;
        const ids: Array<[string, string, string]> = [
            ['name-input', 'name-label', 'name'],
            ['description-input', 'description-label', 'description'],
            ['url-input', 'url-label', 'url'],
            ['ai-generated', 'ai-generated-label', 'ai-generated'],
        ];
        for (const [input, label, suffix] of ids) {
            this.role(input).id = `translate-${code}-${suffix}`;
            this.role<HTMLLabelElement>(label).htmlFor = `translate-${code}-${suffix}`;
        }
        this.nameInput.value = values.name;
        this.description.value = values.description;
        this.role<HTMLInputElement>('url-input').value = values.url;
        this.aiSwitch.checked = values.aiGenerated;
    }

    private buildButtons(context: GenerateContext): GenerateButton[] {
        const name = new GenerateButton(this.role('ai-name'), {
            type: 'name',
            language: this.language.name,
            target: this.nameInput,
            name: context.sourceName,
            sourceDescription: context.sourceDescription,
            date: context.date,
            country: context.country,
            enabled: () => context.dateReady() && context.sourceName() !== '',
            onGenerated: () => markAiGenerated(this.aiSwitch),
            onBusyChange: context.generating,
        });
        const description = new GenerateButton(this.role('ai-description'), {
            type: 'description',
            language: this.language.name,
            target: this.description,
            name: () => this.nameInput.value.trim() || context.sourceName(),
            sourceName: context.sourceName,
            facts: context.facts,
            factReport: this.role('fact-report'),
            date: context.date,
            country: context.country,
            enabled: () => context.dateReady() && this.nameInput.value.trim() !== '',
            onGenerated: () => markAiGenerated(this.aiSwitch),
            onBusyChange: context.generating,
            sourceUrl: this.url.input,
            sourceSuggestions: this.role('url-suggestions'),
        });
        return [name, description];
    }

    private snapshot(): string {
        return JSON.stringify([this.nameInput.value, this.description.value, this.url.input.value, this.aiSwitch.checked]);
    }
}
