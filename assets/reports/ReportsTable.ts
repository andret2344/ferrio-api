import {Decision, ReportRow} from './ReportRow';

type Direction = 'asc' | 'desc';

const INTERACTIVE = 'a, button, input, select, textarea, [data-role="comment-popover"]';

function cellValue(row: HTMLTableRowElement, column: number): string {
    const cell = row.cells[column];
    return (cell?.dataset.sortValue ?? cell?.textContent ?? '').trim();
}

/** Numbers compare as numbers, anything else as text. */
function compareValues(a: string, b: string): number {
    const aNum = Number(a);
    const bNum = Number(b);
    if (a !== '' && b !== '' && !Number.isNaN(aNum) && !Number.isNaN(bNum)) {
        return aNum - bNum;
    }
    return a.localeCompare(b);
}

/**
 * The reports pane: the summary (total and pending), the rows and the sortable headers. Its state is
 * the list of rows and the sort. The summary is derived from the rows on every change; the rows are
 * reordered only when a header is clicked, so a saved decision never makes a row jump away.
 */
export class ReportsTable {
    private rows: ReportRow[];
    private sort: {readonly column: number; readonly direction: Direction} | null = null;
    private readonly table: HTMLTableElement | null;
    private readonly headers: HTMLTableCellElement[];

    constructor(private readonly pane: HTMLElement, onOpen: (row: ReportRow) => void) {
        this.table = pane.querySelector<HTMLTableElement>('table.reports-table');
        this.headers = Array.from(this.table?.querySelectorAll<HTMLTableCellElement>('thead th[data-sort]') ?? []);
        this.rows = Array.from(pane.querySelectorAll<HTMLElement>('tr.report-row')).map(el => new ReportRow(el));
        this.rows.forEach(row => this.bindOpen(row, onOpen));
        this.headers.forEach((header, column) => {
            header.classList.add('sortable');
            header.addEventListener('click', () => this.sortBy(column));
        });
    }

    applyDecision(row: ReportRow, decision: Decision): void {
        row.applyDecision(decision);
        this.render();
    }

    remove(row: ReportRow): void {
        row.remove();
        this.rows = this.rows.filter(other => other !== row);
        this.render();
    }

    applyBan(userId: string, banned: boolean, reason: string): void {
        this.rows.filter(row => row.userId === userId).forEach(row => row.applyBan(banned, reason));
    }

    private bindOpen(row: ReportRow, onOpen: (row: ReportRow) => void): void {
        row.el.addEventListener('click', event => {
            if (!(event.target as HTMLElement).closest(INTERACTIVE)) {
                onOpen(row);
            }
        });
        row.el.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                onOpen(row);
            }
        });
    }

    private sortBy(column: number): void {
        let direction: Direction = 'asc';
        if (this.sort?.column === column && this.sort.direction === 'asc') {
            direction = 'desc';
        }
        this.sort = {column, direction};
        this.renderSort();
    }

    private render(): void {
        const total = this.rows.length;
        const pending = this.rows.filter(row => row.state === 'REPORTED').length;
        this.setText('total-count', String(total));
        this.setText('total-noun', total === 1 ? 'report' : 'reports');
        this.setText('pending-count', String(pending));
        this.pane.querySelector('[data-role="pending-pill"]')?.classList.toggle('d-none', pending === 0);
    }

    private renderSort(): void {
        const sort = this.sort;
        this.headers.forEach((header, column) => {
            header.classList.toggle('sort-asc', sort?.column === column && sort.direction === 'asc');
            header.classList.toggle('sort-desc', sort?.column === column && sort.direction === 'desc');
        });
        const body = this.table?.tBodies[0];
        if (!sort || !body) {
            return;
        }
        const sign = sort.direction === 'asc' ? 1 : -1;
        Array.from(body.querySelectorAll<HTMLTableRowElement>('tr.report-row'))
            .sort((a, b) => sign * compareValues(cellValue(a, sort.column), cellValue(b, sort.column)))
            .forEach(row => body.appendChild(row));
    }

    private setText(role: string, text: string): void {
        const el = this.pane.querySelector<HTMLElement>(`[data-role="${role}"]`);
        if (el) {
            el.textContent = text;
        }
    }
}
