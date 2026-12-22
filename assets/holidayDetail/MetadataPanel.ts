import {GenerateDate} from '../aiGenerate';
import {TagPicker} from './TagPicker';
import {Kind, OnChange, TagDefinition} from './types';

const ARGS_ERROR = 'Algorithm args must be a valid JSON object.';

function byId<T extends HTMLElement>(id: string): T | null {
    return document.getElementById(id) as T | null;
}

/** The args text as a JSON object, or null when it is not one. */
function parseArgs(text: string): Record<string, unknown> | null {
    try {
        const parsed: unknown = JSON.parse(text.trim());
        if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
            return null;
        }
        return parsed as Record<string, unknown>;
    } catch {
        return null;
    }
}

/**
 * The Metadata panel: the date (fixed) or the algorithm and its args (floating), country, mature
 * switch and tags. Its own state is the args error, shown from a failed save until the next save.
 */
export class MetadataPanel {
    private readonly day: HTMLInputElement | null = byId('meta-day');
    private readonly month: HTMLInputElement | null = byId('meta-month');
    private readonly countrySelect = byId<HTMLSelectElement>('meta-country')!;
    private readonly mature = byId<HTMLInputElement>('meta-mature')!;
    private readonly algorithm: HTMLSelectElement | null = byId('meta-algorithm');
    private readonly args: HTMLTextAreaElement | null = byId('meta-algorithm-args');
    private readonly argsErrorEl: HTMLElement | null = byId('meta-algorithm-args-error');
    private readonly argsFill: HTMLButtonElement | null = byId('meta-algorithm-args-fill');
    private readonly examples: Record<string, string>;
    private readonly tags: TagPicker;
    private readonly original: string;
    private argsError = '';

    constructor(private readonly kind: Kind, tags: readonly TagDefinition[], private readonly onChange: OnChange) {
        this.examples = this.readExamples();
        this.tags = new TagPicker(byId<HTMLElement>('meta-tags')!, tags, onChange);
        this.original = this.snapshot();
        for (const input of [this.day, this.month, this.args]) {
            input?.addEventListener('input', () => this.changed());
        }
        for (const input of [this.countrySelect, this.mature, this.algorithm]) {
            input?.addEventListener('change', () => this.changed());
        }
        this.argsFill?.addEventListener('click', () => this.fillArgs());
        this.render();
    }

    isDirty(): boolean {
        return this.snapshot() !== this.original;
    }

    /** Whether the AI buttons may run: day and month set, or args given. */
    dateReady(): boolean {
        if (this.kind === 'fixed') {
            return (this.day?.value ?? '').trim() !== '' && (this.month?.value ?? '').trim() !== '';
        }
        return (this.args?.value ?? '').trim() !== '';
    }

    /** The date the AI prompts get; a floating holiday sends its rule, as it has no date of its own. */
    generateDate(): GenerateDate | null {
        if (this.kind === 'fixed') {
            const day = Number.parseInt(this.day?.value ?? '');
            const month = Number.parseInt(this.month?.value ?? '');
            if (Number.isNaN(day) || Number.isNaN(month)) {
                return null;
            }
            return {day, month};
        }
        if (!this.algorithm || !this.args) {
            return null;
        }
        const args = parseArgs(this.args.value);
        if (!args) {
            return null;
        }
        return {algorithm: this.algorithm.value, algorithm_args: args};
    }

    country(): string {
        return this.countrySelect.value;
    }

    /** The metadata to save, or null (and the error shown) while the args are not a JSON object. */
    payload(): Record<string, unknown> | null {
        const metadata: Record<string, unknown> = {
            country: this.countrySelect.value,
            mature: this.mature.checked,
            tags: this.tags.getSelected(),
        };
        if (this.kind === 'fixed' && this.day && this.month) {
            metadata.day = Number.parseInt(this.day.value);
            metadata.month = Number.parseInt(this.month.value);
        }
        if (this.kind === 'floating' && this.algorithm && this.args) {
            metadata.algorithm = this.algorithm.value;
            const raw = this.args.value;
            if (raw.trim() === '') {
                metadata.algorithm_args = null;
            } else if (parseArgs(raw)) {
                metadata.algorithm_args = raw;
            } else {
                this.argsError = ARGS_ERROR;
                this.render();
                return null;
            }
        }
        this.argsError = '';
        this.render();
        return metadata;
    }

    private snapshot(): string {
        return JSON.stringify([
            this.day?.value ?? '', this.month?.value ?? '', this.countrySelect.value, this.mature.checked,
            this.tags.getSelected(), this.algorithm?.value ?? '', this.args?.value ?? '',
        ]);
    }

    private readExamples(): Record<string, string> {
        try {
            return JSON.parse(this.algorithm?.dataset.examples ?? '{}');
        } catch {
            return {};
        }
    }

    private changed(): void {
        this.render();
        this.onChange();
    }

    private fillArgs(): void {
        if (!this.args || this.args.placeholder === '' || this.args.value !== '') {
            return;
        }
        this.args.value = this.args.placeholder;
        this.args.focus();
        this.changed();
    }

    private render(): void {
        if (!this.algorithm || !this.args) {
            return;
        }
        this.args.placeholder = this.examples[this.algorithm.value] ?? '';
        if (this.argsFill) {
            this.argsFill.disabled = this.args.value !== '' || this.args.placeholder === '';
        }
        this.args.classList.toggle('is-invalid', this.argsError !== '');
        if (this.argsErrorEl) {
            this.argsErrorEl.textContent = this.argsError;
        }
    }
}
