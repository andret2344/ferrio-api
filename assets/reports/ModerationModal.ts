import * as bootstrap from 'bootstrap';
import {DeleteConfirm} from './DeleteConfirm';
import {ReportContent} from './ReportContent';
import {ReporterCard, ReporterPrefix} from './ReporterCard';
import {Decision, ReportRow} from './ReportRow';

export interface ModerationModalOptions {
    /** Prefix of the form's ids: `suggestion` gives suggestionKind, suggestionState, suggestionSave... */
    readonly formPrefix: string;
    readonly reporterPrefix: ReporterPrefix;
    readonly content: ReportContent;
    readonly confirm: DeleteConfirm;
    readonly onSaved: (row: ReportRow, decision: Decision) => void;
    readonly onDeleted: (row: ReportRow) => void;
}

interface Snapshot {
    readonly state: string;
    readonly comment: string;
    readonly holidayId: string;
}

async function errorOf(response: Response): Promise<{message: string; field: string}> {
    const payload = await response.json().catch(() => ({}));
    return {message: payload.error || `HTTP ${response.status}`, field: payload.field ?? ''};
}

/**
 * The moderation modal of one report kind (suggestions or error reports). Its state is the report
 * open in it, what it had when opened, the state picked, and whether a save or a delete runs; render()
 * derives the buttons, the state badge and the error from that. The comment and the holiday id stay
 * in their inputs, which this modal owns.
 */
export class ModerationModal {
    private readonly modalEl: HTMLElement;
    private readonly reporter: ReporterCard;
    private readonly kindInput: HTMLInputElement;
    private readonly idInput: HTMLInputElement;
    private readonly stateInput: HTMLInputElement;
    private readonly stateBadge: HTMLElement | null;
    private readonly comment: HTMLTextAreaElement;
    private readonly holidayId: HTMLInputElement | null;
    private readonly errorBox: HTMLElement;
    private readonly saveBtn: HTMLButtonElement;
    private readonly deleteBtn: HTMLButtonElement;
    private row: ReportRow | null = null;
    private initial: Snapshot = {state: '', comment: '', holidayId: ''};
    private state = '';
    private error = '';
    private holidayIdInvalid = false;
    private saving = false;
    private deleting = false;

    constructor(modalEl: HTMLElement, private readonly options: ModerationModalOptions) {
        this.modalEl = modalEl;
        const field = <T extends HTMLElement>(suffix: string): T => document.getElementById(`${options.formPrefix}${suffix}`) as T;
        this.reporter = new ReporterCard(options.reporterPrefix);
        this.kindInput = field('Kind');
        this.idInput = field('Id');
        this.stateInput = field('State');
        this.stateBadge = modalEl.querySelector<HTMLElement>('[data-role="state-toggle-badge"]');
        this.comment = field('Comment');
        this.holidayId = document.getElementById(`${options.formPrefix}HolidayId`) as HTMLInputElement | null;
        this.errorBox = field('Error');
        this.saveBtn = field('Save');
        this.deleteBtn = field('Delete');

        modalEl.querySelectorAll<HTMLElement>('.state-dropdown-menu .dropdown-item').forEach(item => {
            item.addEventListener('click', () => {
                this.state = item.dataset.value ?? '';
                this.render();
            });
        });
        this.comment.addEventListener('input', () => this.render());
        this.holidayId?.addEventListener('input', () => {
            this.holidayIdInvalid = false;
            this.render();
        });
        this.saveBtn.addEventListener('click', () => void this.save());
        this.deleteBtn.addEventListener('click', () => options.confirm.ask(() => void this.delete()));
        modalEl.addEventListener('hidden.bs.modal', () => options.content.reset());
    }

    open(row: ReportRow): void {
        const report = row.report();
        this.row = row;
        this.state = report.state;
        this.comment.value = report.comment;
        if (this.holidayId) {
            this.holidayId.value = report.holidayId;
        }
        this.initial = this.snapshot();
        this.error = '';
        this.holidayIdInvalid = false;
        this.saving = false;
        this.deleting = false;
        this.options.content.show(report);
        this.reporter.show(report);
        this.render();
        bootstrap.Modal.getOrCreateInstance(this.modalEl).show(row.el);
    }

    applyBan(userId: string, banned: boolean, reason: string): void {
        this.reporter.applyBan(userId, banned, reason);
    }

    private snapshot(): Snapshot {
        return {state: this.state, comment: this.comment.value, holidayId: this.holidayId?.value ?? ''};
    }

    private isDirty(): boolean {
        const now = this.snapshot();
        return now.state !== this.initial.state || now.comment !== this.initial.comment || now.holidayId !== this.initial.holidayId;
    }

    private render(): void {
        this.kindInput.value = this.row?.kind ?? '';
        this.idInput.value = this.row?.id ?? '';
        this.stateInput.value = this.state;
        if (this.stateBadge) {
            this.stateBadge.textContent = this.state;
            this.stateBadge.className = `badge report-state report-state-${this.state.toLowerCase()}`;
        }
        this.holidayId?.classList.toggle('is-invalid', this.holidayIdInvalid);
        this.errorBox.textContent = this.error;
        this.errorBox.classList.toggle('d-none', this.error === '');
        this.saveBtn.disabled = this.saving || this.deleting || !this.isDirty();
        this.deleteBtn.disabled = this.deleting;
    }

    private moderateUrl(): string {
        return this.modalEl.dataset.moderateUrl ?? '';
    }

    private deleteUrl(): string {
        return this.modalEl.dataset.deleteUrl ?? '';
    }

    private async post(url: string, body: Record<string, unknown>): Promise<Response> {
        return fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)});
    }

    private async save(): Promise<void> {
        const row = this.row;
        if (!row) {
            return;
        }
        this.error = '';
        this.holidayIdInvalid = false;
        this.saving = true;
        this.render();
        const body: Record<string, unknown> = {kind: row.kind, id: Number(row.id), report_state: this.state, comment: this.comment.value};
        if (this.holidayId) {
            body.holiday_id = this.holidayId.value;
        }
        try {
            const response = await this.post(this.moderateUrl(), body);
            if (!response.ok) {
                const {message, field} = await errorOf(response);
                this.holidayIdInvalid = field === 'holiday_id' && this.holidayId !== null;
                throw new Error(message);
            }
            const payload = await response.json();
            this.options.onSaved(row, {state: payload.report_state, comment: payload.comment, holidayId: payload.holiday_id ?? null});
            bootstrap.Modal.getInstance(this.modalEl)?.hide();
        } catch (err) {
            this.error = (err as Error).message || 'Request failed';
        } finally {
            this.saving = false;
            this.render();
        }
    }

    private async delete(): Promise<void> {
        const row = this.row;
        if (!row) {
            return;
        }
        this.error = '';
        this.deleting = true;
        this.render();
        try {
            const response = await this.post(this.deleteUrl(), {kind: row.kind, id: Number(row.id)});
            if (!response.ok) {
                throw new Error((await errorOf(response)).message);
            }
            this.options.onDeleted(row);
            bootstrap.Modal.getInstance(this.modalEl)?.hide();
        } catch (err) {
            this.error = (err as Error).message || 'Request failed';
        } finally {
            this.deleting = false;
            this.render();
        }
    }
}
