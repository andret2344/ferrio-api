import {GenerateButton, markAiGenerated} from '../aiGenerate';
import {UrlField} from './UrlField';
import {GenerateContext, OnChange} from './types';

function byId<T extends HTMLElement>(id: string): T {
    return document.getElementById(id) as T;
}

/** The Source panel: the Polish name, description, Source URL, AI switch and the description's AI button. */
export class SourcePanel {
    private readonly nameInput = byId<HTMLTextAreaElement>('source-name');
    private readonly description = byId<HTMLTextAreaElement>('source-description');
    private readonly aiSwitch = byId<HTMLInputElement>('source-ai-generated');
    private readonly url: UrlField;
    private readonly generate: GenerateButton | null = null;
    private readonly original: string;

    constructor(context: GenerateContext, private readonly onChange: OnChange) {
        this.url = new UrlField(byId('source-url'), byId('source-url-visit'), byId<HTMLInputElement>('source-url').value,
            onChange, document.getElementById('source-url-unverified'));
        this.original = this.snapshot();
        this.nameInput.addEventListener('input', onChange);
        this.description.addEventListener('input', onChange);
        this.aiSwitch.addEventListener('change', onChange);

        const button = document.getElementById('source-description-ai') as HTMLButtonElement | null;
        if (button) {
            this.generate = new GenerateButton(button, {
                type: 'description_pl',
                target: this.description,
                name: () => this.nameInput.value,
                date: context.date,
                country: context.country,
                enabled: () => context.dateReady() && this.name() !== '',
                onGenerated: () => markAiGenerated(this.aiSwitch),
                onBusyChange: context.generating,
                sourceUrl: this.url.input,
                sourceSuggestions: document.getElementById('source-url-suggestions'),
                facts: context.facts,
                factReport: document.getElementById('source-fact-report'),
                dateNote: document.getElementById('source-date-note'),
            });
        }
    }

    /** The Polish name, trimmed: what every translation is made from. */
    name(): string {
        return this.nameInput.value.trim();
    }

    /** The Polish description, trimmed: it tells the AI which holiday a translation is about. */
    descriptionText(): string {
        return this.description.value.trim();
    }

    sourceUrl(): string {
        return this.url.value();
    }

    isDirty(): boolean {
        return this.snapshot() !== this.original;
    }

    payload(): Record<string, unknown> {
        return {
            name: this.name(),
            description: this.description.value,
            url: this.url.value(),
            ai_generated: this.aiSwitch.checked,
        };
    }

    render(): void {
        this.generate?.render();
    }

    private snapshot(): string {
        return JSON.stringify([this.nameInput.value, this.description.value, this.url.input.value, this.aiSwitch.checked]);
    }
}
