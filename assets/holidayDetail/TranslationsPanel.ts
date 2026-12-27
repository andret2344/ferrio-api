import * as bootstrap from 'bootstrap';
import {TranslationSection, TranslationValues} from './TranslationSection';
import {GenerateContext, LanguageDef, OnChange, TranslationEntry, TranslationPayload} from './types';

const EMPTY: TranslationPayload = {name: '', description: '', url: '', ai_generated: false};

/**
 * The Translations panel. Its state is the list of sections and the stored languages removed from the
 * page; the "Add translation" menu is derived from them and rebuilt only when the list changes.
 */
export class TranslationsPanel {
    private readonly root = document.getElementById('translate-sections') as HTMLElement;
    private readonly menu = document.getElementById('translate-add-menu') as HTMLElement;
    private readonly addContainer = document.querySelector<HTMLElement>('.translate-add');
    private readonly addButton = document.getElementById('translate-add-btn');
    private readonly template = document.getElementById('translate-section-template') as HTMLTemplateElement;
    private sections: TranslationSection[] = [];
    private readonly removedFromServer = new Set<string>();

    constructor(
        private readonly languages: readonly LanguageDef[],
        stored: Readonly<Record<string, TranslationEntry>>,
        isNew: boolean,
        private readonly context: GenerateContext,
        private readonly onChange: OnChange,
    ) {
        for (const language of languages) {
            const entry = stored[language.code];
            if (entry !== undefined) {
                this.append(language, {
                    name: entry.name ?? '',
                    description: entry.description ?? '',
                    url: entry.url ?? '',
                    aiGenerated: entry.ai_generated ?? false,
                }, !isNew);
            }
        }
        this.renderMenu();
    }

    hasPendingChanges(): boolean {
        return this.removedFromServer.size > 0 || this.sections.some(section => section.hasPendingChanges());
    }

    sourceUrls(): string[] {
        return this.sections.map(section => section.sourceUrl());
    }

    /** Every language to save: removed stored ones as empty (the server deletes them), then the changed ones. */
    payload(): Record<string, TranslationPayload> {
        const payload: Record<string, TranslationPayload> = {};
        for (const code of this.removedFromServer) {
            payload[code] = EMPTY;
        }
        for (const section of this.sections) {
            const entry = section.payload();
            if (entry) {
                payload[section.language.code] = entry;
            }
        }
        return payload;
    }

    render(): void {
        this.sections.forEach(section => section.render());
    }

    private append(language: LanguageDef, values: TranslationValues, existedOnServer: boolean): TranslationSection {
        const section = new TranslationSection(this.template, language, values, existedOnServer, this.context, {
            onChange: this.onChange,
            onRemove: removed => this.remove(removed),
        });
        this.root.appendChild(section.el);
        this.sections.push(section);
        return section;
    }

    private add(language: LanguageDef): void {
        this.removedFromServer.delete(language.code);
        const section = this.append(language, {name: '', description: '', url: '', aiGenerated: false}, false);
        this.renderMenu();
        if (this.addButton) {
            bootstrap.Dropdown.getInstance(this.addButton)?.hide();
        }
        section.focus();
        this.onChange();
    }

    private remove(section: TranslationSection): void {
        this.sections = this.sections.filter(other => other !== section);
        section.el.remove();
        if (section.existedOnServer) {
            this.removedFromServer.add(section.language.code);
        }
        this.renderMenu();
        this.onChange();
    }

    private renderMenu(): void {
        const present = new Set(this.sections.map(section => section.language.code));
        const available = this.languages.filter(language => !present.has(language.code));
        this.addContainer?.classList.toggle('d-none', available.length === 0);
        this.menu.replaceChildren(...available.map(language => this.menuItem(language)));
    }

    private menuItem(language: LanguageDef): HTMLElement {
        const li = document.createElement('li');
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'dropdown-item translate-add-item';
        btn.innerHTML = '<span class="translate-add-item-code"></span><span class="translate-add-item-name"></span>';
        btn.querySelector('.translate-add-item-code')!.textContent = language.code.toUpperCase();
        btn.querySelector('.translate-add-item-name')!.textContent = language.name;
        btn.addEventListener('click', () => this.add(language));
        li.appendChild(btn);
        return li;
    }
}
