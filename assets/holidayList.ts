import * as bootstrap from 'bootstrap';
import axios from 'axios';
import {notifyCountsChanged} from './sidebarCounts';
import {showToast} from './toast';

/**
 * Delete in the row menu of the holiday lists (/admin/fixed, /admin/floating): one modal for all rows,
 * whose state is the menu item that opened it.
 */
class HolidayDelete {
    private item: HTMLElement | null = null;
    private deleting = false;
    private readonly confirmBtn: HTMLButtonElement;

    constructor(private readonly modalEl: HTMLElement) {
        this.confirmBtn = modalEl.querySelector<HTMLButtonElement>('[data-role="confirm"]')!;
        this.confirmBtn.addEventListener('click', () => void this.confirm());
        document.querySelectorAll<HTMLElement>('[data-holiday-delete]').forEach(item => {
            item.addEventListener('click', () => this.ask(item));
        });
    }

    private ask(item: HTMLElement): void {
        if (this.deleting) {
            return;
        }
        this.item = item;
        this.render();
        bootstrap.Modal.getOrCreateInstance(this.modalEl).show();
    }

    private async confirm(): Promise<void> {
        const item = this.item;
        if (!item || this.deleting) {
            return;
        }
        this.deleting = true;
        this.render();
        try {
            await axios.post(item.dataset.holidayDelete!, {_token: this.modalEl.dataset.csrfToken});
            item.closest('tr')?.remove();
            notifyCountsChanged();
            showToast('success', `Deleted "${item.dataset.name}".`);
        } catch (err: unknown) {
            const errors = (err as {response?: {data?: {errors?: string[]}}}).response?.data?.errors;
            showToast('danger', errors?.join(', ') ?? 'Failed to delete.');
        }
        this.deleting = false;
        this.item = null;
        this.render();
        bootstrap.Modal.getOrCreateInstance(this.modalEl).hide();
    }

    private render(): void {
        this.confirmBtn.disabled = this.deleting;
        if (!this.item) {
            return;
        }
        for (const field of ['name', 'when', 'translations']) {
            this.modalEl.querySelector(`[data-role="${field}"]`)!.textContent = this.item.dataset[field] ?? '';
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('holiday-delete-modal');
    if (modal) {
        new HolidayDelete(modal);
    }
});
