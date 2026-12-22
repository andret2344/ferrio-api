import {OnChange, TagDefinition} from './types';

/** The tag chips and the "Add tag" menu of the Metadata panel; the selection is its state. */
export class TagPicker {
    private readonly byId: Map<number, TagDefinition>;
    private readonly selected: Set<number>;
    private readonly chipsEl: HTMLElement;
    private readonly menuEl: HTMLElement | null;

    constructor(root: HTMLElement, private readonly all: readonly TagDefinition[], private readonly onChange: OnChange) {
        this.byId = new Map(all.map(tag => [tag.id, tag]));
        const initial: number[] = JSON.parse(root.dataset.selected ?? '[]');
        this.selected = new Set(initial.filter(id => this.byId.has(id)));
        this.chipsEl = root.querySelector<HTMLElement>('#meta-tag-chips')!;
        this.menuEl = root.querySelector<HTMLElement>('#meta-tag-menu');
        this.render();
    }

    getSelected(): number[] {
        return [...this.selected].sort((a, b) => a - b);
    }

    private add(id: number): void {
        this.selected.add(id);
        this.render();
        this.onChange();
    }

    private remove(id: number): void {
        this.selected.delete(id);
        this.render();
        this.onChange();
    }

    private render(): void {
        this.chipsEl.replaceChildren(...[...this.selected]
            .map(id => this.byId.get(id)!)
            .sort((a, b) => a.name.localeCompare(b.name))
            .map(tag => this.buildChip(tag)));

        if (!this.menuEl) {
            return;
        }
        const available = this.all
            .filter(tag => !this.selected.has(tag.id))
            .sort((a, b) => a.name.localeCompare(b.name));
        if (available.length === 0) {
            const li = document.createElement('li');
            li.className = 'tag-picker-empty';
            li.textContent = 'All tags selected';
            this.menuEl.replaceChildren(li);
            return;
        }
        this.menuEl.replaceChildren(...available.map(tag => this.buildMenuItem(tag)));
    }

    private buildChip(tag: TagDefinition): HTMLElement {
        const chip = document.createElement('span');
        chip.className = 'tag-picker-chip';
        chip.title = tag.slug;

        const icon = document.createElement('i');
        icon.className = 'bi bi-tag-fill tag-picker-chip-icon';
        chip.appendChild(icon);

        const label = document.createElement('span');
        label.className = 'tag-picker-chip-label';
        label.textContent = tag.name;
        chip.appendChild(label);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'tag-picker-chip-remove';
        remove.setAttribute('aria-label', 'Remove tag');
        remove.innerHTML = '<i class="bi bi-x-lg"></i>';
        remove.addEventListener('click', () => this.remove(tag.id));
        chip.appendChild(remove);

        return chip;
    }

    private buildMenuItem(tag: TagDefinition): HTMLElement {
        const li = document.createElement('li');
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'dropdown-item tag-picker-menu-item';
        btn.title = tag.slug;
        btn.innerHTML = '<i class="bi bi-tag"></i><span></span>';
        btn.querySelector('span')!.textContent = tag.name;
        btn.addEventListener('click', () => this.add(tag.id));
        li.appendChild(btn);
        return li;
    }
}
