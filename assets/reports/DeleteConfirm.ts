import * as bootstrap from 'bootstrap';
import {liftModal} from '../modalStack';

/**
 * "Delete report?" - a second modal over the moderation one. Its state is the delete waiting for a
 * yes; closing it any other way drops that delete.
 */
export class DeleteConfirm {
    private pending: (() => void) | null = null;
    private readonly modalEl = document.getElementById('reportDeleteConfirmModal');

    constructor() {
        const confirm = document.getElementById('reportDeleteConfirm');
        if (!this.modalEl || !confirm) {
            return;
        }
        liftModal(this.modalEl);
        confirm.addEventListener('click', () => this.confirm());
        this.modalEl.addEventListener('hidden.bs.modal', () => {
            this.pending = null;
        });
    }

    /** Runs `action` once the admin says yes; at once when the page has no confirmation modal. */
    ask(action: () => void): void {
        if (!this.modalEl) {
            action();
            return;
        }
        this.pending = action;
        bootstrap.Modal.getOrCreateInstance(this.modalEl).show();
    }

    private confirm(): void {
        const action = this.pending;
        this.pending = null;
        if (this.modalEl) {
            bootstrap.Modal.getInstance(this.modalEl)?.hide();
        }
        action?.();
    }
}
