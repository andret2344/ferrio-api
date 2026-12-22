import {OnChange} from './types';

/** Deliberately loose: it only decides whether "Visit URL" is worth showing. */
const VISIT_URL_PATTERN = /^https?:\/\/[^\s/]+\.\S+$/i;

/**
 * A Source URL input with its "Visit URL" link and, for a URL an agent gave, the "not checked" mark,
 * which goes once the admin opens the page or replaces the address.
 */
export class UrlField {
    private markShown: boolean;

    constructor(
        readonly input: HTMLInputElement,
        private readonly visit: HTMLAnchorElement,
        private readonly original: string,
        private readonly onChange: OnChange,
        private readonly unverifiedMark: HTMLElement | null = null,
    ) {
        this.markShown = unverifiedMark !== null;
        input.addEventListener('input', () => {
            this.markShown = false;
            this.render();
            this.onChange();
        });
        visit.addEventListener('click', () => {
            this.markShown = false;
            this.render();
        });
        this.render();
    }

    value(): string {
        return this.input.value.trim();
    }

    isDirty(): boolean {
        return this.input.value !== this.original;
    }

    private render(): void {
        const url = this.value();
        const valid = VISIT_URL_PATTERN.test(url);
        this.visit.classList.toggle('d-none', !valid);
        if (valid) {
            this.visit.href = url;
        } else {
            this.visit.removeAttribute('href');
        }
        if (!this.markShown) {
            this.unverifiedMark?.remove();
        }
    }
}
