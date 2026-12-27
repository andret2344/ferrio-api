import * as bootstrap from 'bootstrap';
import {DiffRow, diffRows, jsonDiffRows, Piece} from './textDiff';
import {notifyCountsChanged} from './sidebarCounts';
import {showToast} from './toast';

/**
 * Inbox → Corrections (/admin/corrections). Each card decides its changes through one endpoint and is
 * replaced by the card the server renders back, so what is shown is always what was stored. In the queue
 * (status "waiting") that card holds only what still waits, and a card with nothing left disappears.
 * Changes not acted on stay pending: nothing is rejected implicitly.
 */

interface DecideResponse {
    readonly html?: string;
    readonly errors?: readonly string[];
    readonly error?: string;
}

interface Decision {
    readonly accept?: readonly number[];
    readonly reject?: readonly number[];
    readonly confirm_delete?: boolean;
}

function renderPieces(cell: HTMLElement, pieces: readonly Piece[], tag: 'del' | 'ins'): void {
    const span = document.createElement('span');
    pieces.forEach(piece => {
        if (piece.changed) {
            const mark = document.createElement(tag);
            mark.textContent = piece.text;
            span.append(mark);
        } else {
            span.append(piece.text);
        }
    });
    cell.append(span);
}

function line(kind: string, extra = ''): HTMLElement {
    const cell = document.createElement('div');
    cell.className = `corr-sbs-line ${kind} ${extra}`.trim();
    return cell;
}

function textCell(kind: string, text: string, extra = ''): HTMLElement {
    const cell = line(kind, extra);
    const span = document.createElement('span');
    span.textContent = text;
    cell.append(span);
    return cell;
}

/** The two cells of one diff row. */
function rowCells(row: DiffRow): HTMLElement[] {
    if (row.kind === 'same') {
        return [textCell('corr-ctx', row.text), textCell('corr-ctx', row.rightText ?? row.text, 'corr-ctx-right')];
    }
    const leftCell = row.left ? line('corr-del') : line('corr-empty');
    if (row.left) {
        renderPieces(leftCell, row.left, 'del');
    }
    const rightCell = row.right ? line('corr-add') : line('corr-empty', 'corr-ctx-right');
    if (row.right) {
        renderPieces(rightCell, row.right, 'ins');
    }
    return [leftCell, rightCell];
}

/** A full-width row standing for unchanged paragraphs or lines; a click puts them back in its place. */
function fold(rows: readonly DiffRow[], unit: string): HTMLElement {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'corr-fold';
    button.textContent = `${rows.length} unchanged ${unit}s - show`;
    button.addEventListener('click', () => button.replaceWith(...rows.flatMap(rowCells)));
    return button;
}

/**
 * Replaces the server's plain two cells with paragraph rows and word marks, or line rows for JSON. Like git, it keeps one
 * unchanged row around each change and folds longer unchanged runs behind a button.
 */
function renderDiff(box: HTMLElement): void {
    const left = box.dataset.diffLeft ?? '';
    const right = box.dataset.diffRight ?? '';
    const [leftHead, rightHead] = (box.dataset.diffHeads ?? 'Now|Proposed').split('|');
    box.replaceChildren();
    for (const head of [leftHead, rightHead]) {
        const cell = document.createElement('div');
        cell.className = 'corr-sbs-head';
        cell.textContent = head;
        box.append(cell);
    }
    if (left === '') {
        box.append(textCell('corr-empty', '(nothing)'), textCell('corr-add', right));
        return;
    }
    const isJson = box.dataset.diffFormat === 'json';
    const rows = isJson ? jsonDiffRows(left, right) : diffRows(left, right);
    const nearChange = rows.map((row, index) => row.kind === 'changed'
        || rows[index - 1]?.kind === 'changed'
        || rows[index + 1]?.kind === 'changed');
    // A JSON line is short, and args of a few keys read better whole; only long lists are worth folding.
    const foldFrom = isJson ? 5 : 2;
    let hidden: DiffRow[] = [];
    const flush = (): void => {
        if (hidden.length >= foldFrom) {
            box.append(fold(hidden, isJson ? 'line' : 'paragraph'));
        } else {
            hidden.forEach(row => box.append(...rowCells(row)));
        }
        hidden = [];
    };
    rows.forEach((row, index) => {
        if (nearChange[index]) {
            flush();
            box.append(...rowCells(row));
        } else {
            hidden.push(row);
        }
    });
    flush();
}

function selectable(card: HTMLElement, checkedOnly: boolean): number[] {
    const selector = checkedOnly ? '[data-correction-select]:checked' : '[data-correction-select]';
    return Array.from(card.querySelectorAll<HTMLElement>(selector)).map(el => Number(el.dataset.correctionSelect));
}

class CorrectionsPage {
    private readonly token: string;
    private readonly isQueue: boolean;
    private waiting: number;
    private pendingDelete: {card: HTMLElement; itemId: number} | null = null;

    constructor(private readonly page: HTMLElement) {
        this.token = page.dataset.csrfToken ?? '';
        this.isQueue = page.dataset.correctionsQueue !== undefined;
        this.waiting = Number(page.querySelector<HTMLElement>('[data-corrections-count]')?.dataset.correctionsCount ?? 0);
        page.querySelectorAll<HTMLElement>('[data-correction]').forEach(card => this.attach(card));
        page.querySelector<HTMLFormElement>('[data-corrections-filters]')?.addEventListener('change', event => {
            (event.currentTarget as HTMLFormElement).submit();
        });
        document.querySelector<HTMLElement>('[data-correction-delete-confirm]')?.addEventListener('click', () => this.confirmDelete());
    }

    private attach(card: HTMLElement): void {
        card.querySelectorAll<HTMLElement>('.corr-sbs').forEach(renderDiff);
        card.addEventListener('click', event => this.onClick(card, event));
        card.addEventListener('change', () => this.refreshSelection(card));
    }

    private onClick(card: HTMLElement, event: Event): void {
        const target = (event.target as HTMLElement).closest<HTMLElement>('button');
        if (!target) {
            return;
        }
        if (target.dataset.correctionAccept) {
            void this.decide(card, {accept: [Number(target.dataset.correctionAccept)]});
        } else if (target.dataset.correctionReject) {
            void this.decide(card, {reject: [Number(target.dataset.correctionReject)]});
        } else if (target.dataset.correctionDelete) {
            this.askDelete(card, Number(target.dataset.correctionDelete));
        } else if (target.dataset.correctionBulk) {
            this.bulk(card, target.dataset.correctionBulk);
        }
    }

    private bulk(card: HTMLElement, action: string): void {
        const all = selectable(card, false);
        const selected = selectable(card, true);
        switch (action) {
            case 'accept-all':
                void this.decide(card, {accept: all});
                break;
            case 'accept-selected':
                void this.decide(card, {accept: selected});
                break;
            case 'reject-all':
                void this.decide(card, {reject: all});
                break;
            case 'reject-selected':
                void this.decide(card, {reject: selected});
                break;
        }
    }

    private refreshSelection(card: HTMLElement): void {
        const all = card.querySelectorAll('[data-correction-select]').length;
        const selected = card.querySelectorAll('[data-correction-select]:checked').length;
        const label = card.querySelector<HTMLElement>('[data-correction-selection]');
        if (label) {
            label.textContent = `${all} waiting · ${selected} selected`;
        }
        card.querySelectorAll<HTMLButtonElement>('[data-correction-bulk$="-selected"]').forEach(button => {
            button.disabled = selected === 0;
        });
    }

    /** Puts the server's card in place of the old one, or takes the card away when nothing in it waits. */
    private replaceCard(card: HTMLElement, html: string): void {
        if (html === '') {
            card.remove();
            this.waiting--;
            this.renderQueue();
            return;
        }
        const holder = document.createElement('div');
        holder.innerHTML = html;
        const fresh = holder.firstElementChild as HTMLElement;
        card.replaceWith(fresh);
        this.attach(fresh);
    }

    private renderQueue(): void {
        const shown = this.page.querySelectorAll('[data-correction]').length;
        const count = this.page.querySelector<HTMLElement>('[data-corrections-count]');
        if (count) {
            count.textContent = shown < this.waiting ? `${shown} of ${this.waiting} waiting` : `${this.waiting} waiting`;
        }
        const empty = this.page.querySelector<HTMLElement>('[data-corrections-empty]');
        if (empty) {
            empty.hidden = shown > 0 || this.waiting > 0;
        }
        const next = this.page.querySelector<HTMLElement>('[data-corrections-next]');
        if (next) {
            next.hidden = shown > 0 || this.waiting === 0;
        }
    }

    private askDelete(card: HTMLElement, itemId: number): void {
        this.pendingDelete = {card, itemId};
        const name = document.querySelector<HTMLElement>('[data-correction-delete-name]');
        if (name) {
            name.textContent = card.dataset.correctionName ?? '';
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('correctionDeleteModal')!).show();
    }

    private confirmDelete(): void {
        const pending = this.pendingDelete;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('correctionDeleteModal')!).hide();
        if (pending) {
            this.pendingDelete = null;
            void this.decide(pending.card, {accept: [pending.itemId], confirm_delete: true});
        }
    }

    private async decide(card: HTMLElement, decision: Decision): Promise<void> {
        if ((decision.accept?.length ?? 0) + (decision.reject?.length ?? 0) === 0) {
            return;
        }
        const reasonInput = card.querySelector<HTMLInputElement>('[data-reject-reason]');
        const body: Record<string, unknown> = {...decision, pending_only: this.isQueue, _token: this.token};
        if (decision.reject?.length) {
            body.reason = reasonInput?.value ?? '';
        }
        card.querySelectorAll<HTMLButtonElement>('button').forEach(button => {
            button.disabled = true;
        });
        try {
            const response = await fetch(`/admin/corrections/${card.dataset.correction}/decide`, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify(body),
            });
            const payload: DecideResponse = await response.json().catch(() => ({}));
            if (!response.ok || payload.html === undefined) {
                throw new Error(payload.error || `HTTP ${response.status}`);
            }
            this.replaceCard(card, payload.html);
            notifyCountsChanged();
            (payload.errors ?? []).forEach(error => showToast('danger', error));
        } catch (error) {
            showToast('danger', `Could not save the decision: ${(error as Error).message}`);
            card.querySelectorAll<HTMLButtonElement>('button').forEach(button => {
                button.disabled = false;
            });
            this.refreshSelection(card);
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const page = document.querySelector<HTMLElement>('[data-corrections-page]');
    if (page) {
        new CorrectionsPage(page);
    }
});
