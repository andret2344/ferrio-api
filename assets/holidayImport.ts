import * as bootstrap from 'bootstrap';
import {notifyCountsChanged} from './sidebarCounts';
import {showToast} from './toast';

/**
 * The inbox of new holidays (/admin/import) and its blacklist (/admin/import/blacklist).
 *
 * A list of proposals on the left, the selected one's detail on the right (on a phone: the list, then the
 * detail). Every action answers with the proposal re-rendered by the server - its detail (`html`) and its
 * list row (`row`), both null once it needs no decision - and this file only swaps them in. How a
 * proposal looks is decided in templates/admin/import/_tile.html.twig and _row.html.twig alone.
 */

interface TileResponse {
    readonly html: string | null;
    readonly row: string | null;
}

async function postJson(url: string, token: string, body: Record<string, unknown>): Promise<any> {
    const response = await fetch(url, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
        body: JSON.stringify({...body, _token: token}),
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(payload.error || `HTTP ${response.status}`);
    }
    notifyCountsChanged();
    return payload;
}

/**
 * Folds case and diacritics, so "dzien" finds "Dzień" - as the holiday search does. "ł" has no
 * decomposition in Unicode and is mapped by hand.
 */
function fold(text: string): string {
    return text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/ł/g, 'l');
}

function fromHtml(html: string): HTMLElement | null {
    const template = document.createElement('template');
    template.innerHTML = html.trim();
    const element = template.content.firstElementChild;
    if (element instanceof HTMLElement) {
        return element;
    }
    return null;
}

/**
 * The list and detail pane: which proposal is shown, which rows the filters keep.
 */
class Inbox {
    private selectedId: string | null = null;

    constructor(private readonly root: HTMLElement, private readonly page: HTMLElement) {
    }

    rows(): HTMLElement[] {
        return [...this.root.querySelectorAll<HTMLElement>('[data-import-row]')];
    }

    visibleRows(): HTMLElement[] {
        return this.rows().filter(row => !row.hidden);
    }

    detail(id: string): HTMLElement | null {
        return this.root.querySelector<HTMLElement>(`[data-import-tile="${CSS.escape(id)}"]`);
    }

    row(id: string): HTMLElement | null {
        return this.root.querySelector<HTMLElement>(`[data-import-row="${CSS.escape(id)}"]`);
    }

    selected(): HTMLElement | null {
        if (this.selectedId === null) {
            return null;
        }
        return this.detail(this.selectedId);
    }

    select(id: string | null, openDetail: boolean): void {
        this.selectedId = id;
        this.rows().forEach(row => {
            const active = row.dataset.importRow === id;
            row.classList.toggle('inbox-row-active', active);
            row.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        this.root.querySelectorAll<HTMLElement>('[data-import-tile]').forEach(detail => {
            detail.hidden = detail.dataset.importTile !== id;
        });
        if (id !== null) {
            this.row(id)?.scrollIntoView({block: 'nearest'});
        }
        this.root.classList.toggle('inbox-show-detail', openDetail && id !== null);
    }

    /**
     * Moves the selection by `step` visible rows (J/K).
     */
    move(step: number): void {
        const visible = this.visibleRows();
        if (visible.length === 0) {
            return;
        }
        const index = visible.findIndex(row => row.dataset.importRow === this.selectedId);
        const next = Math.min(visible.length - 1, Math.max(0, index + step));
        this.select(visible[next].dataset.importRow ?? null, false);
    }

    applyFilters(): void {
        const value = (name: string): string => {
            const field = this.page.querySelector<HTMLInputElement | HTMLSelectElement>(`[data-inbox-filter="${name}"]`);
            return field ? field.value.trim().toLowerCase() : '';
        };
        const name = fold(value('name'));
        const status = value('status');
        const source = value('source');
        const country = value('country');
        const month = value('month');
        for (const row of this.rows()) {
            const statuses = (row.dataset.status ?? '').split(' ');
            const sources = (row.dataset.sources ?? '').toLowerCase().split(' ');
            const countries = (row.dataset.countries ?? '').toLowerCase().split(' ');
            row.hidden = (name !== '' && !fold(row.dataset.name ?? '').includes(name))
                || (status !== '' && !statuses.includes(status))
                || (source !== '' && !sources.includes(source))
                || (country !== '' && !countries.includes(country))
                || (month !== '' && row.dataset.month !== month);
        }
        this.refreshCount();
        const visible = this.visibleRows();
        if (!visible.some(row => row.dataset.importRow === this.selectedId)) {
            this.select(visible[0]?.dataset.importRow ?? null, false);
        }
    }

    refreshCount(): void {
        const total = this.rows().length;
        const visible = this.visibleRows().length;
        const count = this.page.querySelector<HTMLElement>('[data-inbox-count]');
        if (count) {
            count.textContent = visible === total ? `${total} waiting` : `${visible} of ${total} waiting`;
        }
        this.root.querySelector<HTMLElement>('[data-inbox-none]')?.classList.toggle('d-none', visible > 0 || total === 0);
        this.root.classList.toggle('d-none', total === 0);
        this.page.querySelector<HTMLElement>('[data-import-empty]')?.classList.toggle('d-none', total > 0);
    }

    /**
     * Swaps in what the server rendered; a proposal that is gone hands the selection to its neighbor.
     */
    replace(detail: HTMLElement, payload: TileResponse): void {
        const id = detail.dataset.importTile ?? '';
        const row = this.row(id);
        if (payload.html === null || payload.row === null) {
            const visible = this.visibleRows();
            const index = visible.findIndex(candidate => candidate.dataset.importRow === id);
            const neighbor = visible[index + 1] ?? visible[index - 1] ?? null;
            row?.remove();
            detail.remove();
            if (this.selectedId === id) {
                this.select(neighbor?.dataset.importRow ?? null, false);
            }
            this.refreshCount();
            return;
        }
        const freshDetail = fromHtml(payload.html);
        const freshRow = fromHtml(payload.row);
        if (freshDetail) {
            detail.replaceWith(freshDetail);
        }
        if (freshRow && row) {
            row.replaceWith(freshRow);
        }
        this.select(this.selectedId, this.root.classList.contains('inbox-show-detail'));
        this.applyFilters();
    }
}

function setBusy(tile: HTMLElement, busy: boolean): void {
    tile.classList.toggle('import-tile-busy', busy);
    tile.querySelectorAll<HTMLButtonElement>('button').forEach(button => {
        button.disabled = busy;
    });
}

async function runAction(inbox: Inbox, tile: HTMLElement, url: string, token: string, body: Record<string, unknown>): Promise<void> {
    setBusy(tile, true);
    try {
        const payload: TileResponse = await postJson(url, token, body);
        inbox.replace(tile, payload);
    } catch (error) {
        setBusy(tile, false);
        showToast('danger', error instanceof Error ? error.message : 'Request failed.');
    }
}

async function verify(inbox: Inbox, tile: HTMLElement, button: HTMLButtonElement, token: string): Promise<void> {
    // A searched answer takes a while; the spinner says the click registered.
    button.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking…';
    await runAction(inbox, tile, tile.dataset.verifyUrl ?? '', token, {});
}

/**
 * "Add" opens the create form in a new tab. When the admin comes back, the tiles they added from are
 * asked for again, so one whose holiday now exists disappears without a reload.
 */
function refreshOnReturn(inbox: Inbox, pending: Set<HTMLElement>): void {
    document.addEventListener('visibilitychange', async () => {
        if (document.visibilityState !== 'visible' || pending.size === 0) {
            return;
        }
        const tiles = [...pending];
        pending.clear();
        for (const tile of tiles) {
            if (!tile.isConnected) {
                continue;
            }
            const response = await fetch(tile.dataset.showUrl ?? '', {headers: {'Accept': 'application/json'}});
            if (response.ok) {
                const payload: TileResponse = await response.json();
                inbox.replace(tile, payload);
            }
        }
    });
}

function initRejectModal(inbox: Inbox, token: string): (tile: HTMLElement) => void {
    const modalEl = document.getElementById('importRejectModal');
    if (!modalEl) {
        return () => undefined;
    }
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const name = modalEl.querySelector<HTMLElement>('[data-role="reject-name"]')!;
    const comment = modalEl.querySelector<HTMLTextAreaElement>('#import-reject-comment')!;
    const hint = modalEl.querySelector<HTMLElement>('[data-role="comment-hint"]')!;
    const errorBox = modalEl.querySelector<HTMLElement>('[data-role="reject-error"]')!;
    const confirm = modalEl.querySelector<HTMLButtonElement>('[data-role="reject-confirm"]')!;
    const reasons = [...modalEl.querySelectorAll<HTMLInputElement>('input[name="import-reject-reason"]')];
    let current: HTMLElement | null = null;

    function selected(): HTMLInputElement | undefined {
        return reasons.find(reason => reason.checked);
    }

    function refresh(): void {
        const requires = selected()?.dataset.requiresComment === '1';
        hint.textContent = requires ? '(required)' : '(optional)';
        confirm.disabled = requires && comment.value.trim() === '';
    }

    reasons.forEach(reason => reason.addEventListener('change', refresh));
    comment.addEventListener('input', refresh);

    confirm.addEventListener('click', async () => {
        if (!current) {
            return;
        }
        confirm.disabled = true;
        errorBox.classList.add('d-none');
        try {
            const payload: TileResponse = await postJson(current.dataset.rejectUrl ?? '', token, {
                reason: selected()?.value ?? '',
                comment: comment.value,
            });
            inbox.replace(current, payload);
            modal.hide();
        } catch (error) {
            errorBox.textContent = error instanceof Error ? error.message : 'Request failed.';
            errorBox.classList.remove('d-none');
            refresh();
        }
    });

    return (tile: HTMLElement) => {
        current = tile;
        name.textContent = `“${tile.dataset.name ?? ''}”`;
        comment.value = '';
        if (reasons.length > 0) {
            reasons[0].checked = true;
        }
        errorBox.classList.add('d-none');
        refresh();
        modal.show();
    };
}

function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }
    return target.closest('input, textarea, select, [contenteditable="true"]') !== null;
}

function initImportPage(page: HTMLElement): void {
    const root = page.querySelector<HTMLElement>('[data-inbox]');
    if (!root) {
        return;
    }
    const token = page.dataset.csrfToken ?? '';
    const inbox = new Inbox(root, page);
    const openReject = initRejectModal(inbox, token);
    const pendingAdds = new Set<HTMLElement>();
    refreshOnReturn(inbox, pendingAdds);

    page.querySelectorAll<HTMLElement>('[data-inbox-filter]').forEach(field => {
        field.addEventListener('input', () => inbox.applyFilters());
    });
    inbox.applyFilters();

    function act(action: string, tile: HTMLElement, button: HTMLButtonElement | null): void {
        switch (action) {
            case 'remove':
                void runAction(inbox, tile, tile.dataset.removeUrl ?? '', token, {});
                break;
            case 'ignore':
                void runAction(inbox, tile, tile.dataset.ignoreUrl ?? '', token, {});
                break;
            case 'distinct':
                void runAction(inbox, tile, tile.dataset.distinctUrl ?? '', token, {});
                break;
            case 'link':
                void runAction(inbox, tile, tile.dataset.linkUrl ?? '', token, {
                    kind: button?.dataset.kind ?? '',
                    metadata_id: Number(button?.dataset.metadataId ?? 0),
                });
                break;
            case 'verify':
                if (button) {
                    void verify(inbox, tile, button, token);
                }
                break;
            case 'reject':
                openReject(tile);
                break;
        }
    }

    root.addEventListener('click', event => {
        const target = event.target as HTMLElement;
        const row = target.closest<HTMLElement>('[data-import-row]');
        if (row) {
            inbox.select(row.dataset.importRow ?? null, true);
            return;
        }
        if (target.closest('[data-inbox-back]')) {
            root.classList.remove('inbox-show-detail');
            return;
        }
        const tile = target.closest<HTMLElement>('[data-import-tile]');
        if (!tile) {
            return;
        }
        if (target.closest('a[href*="/holiday/"][href*="/new"]')) {
            pendingAdds.add(tile);
            return;
        }
        const button = target.closest<HTMLButtonElement>('[data-import-action]');
        if (button) {
            act(button.dataset.importAction ?? '', tile, button);
        }
    });

    // J/K move through the list, A adds as fixed, R rejects, C checks on the web.
    document.addEventListener('keydown', event => {
        if (event.ctrlKey || event.metaKey || event.altKey || isTyping(event.target)
            || document.querySelector('.modal.show, [data-search-palette]:not([hidden])') !== null) {
            return;
        }
        const tile = inbox.selected();
        const key = event.key.toLowerCase();
        if (key === 'j' || key === 'k') {
            event.preventDefault();
            inbox.move(key === 'j' ? 1 : -1);
        } else if (tile && key === 'a') {
            const add = tile.querySelector<HTMLAnchorElement>('[data-import-add]');
            if (add) {
                event.preventDefault();
                pendingAdds.add(tile);
                window.open(add.href, '_blank', 'noopener');
            }
        } else if (tile && key === 'r' && tile.querySelector('[data-import-action="reject"]')) {
            event.preventDefault();
            act('reject', tile, null);
        } else if (tile && key === 'c') {
            const check = tile.querySelector<HTMLButtonElement>('[data-import-action="verify"]');
            if (check && !check.disabled) {
                event.preventDefault();
                act('verify', tile, check);
            }
        }
    });
}

function initBlacklistPage(page: HTMLElement): void {
    const token = page.dataset.csrfToken ?? '';
    page.addEventListener('click', async event => {
        const button = (event.target as HTMLElement).closest<HTMLButtonElement>('[data-restore-url]');
        if (!button) {
            return;
        }
        button.disabled = true;
        try {
            await postJson(button.dataset.restoreUrl ?? '', token, {});
            button.closest('[data-blacklist-row]')?.remove();
            showToast('success', 'Restored - an agent can propose it again.');
        } catch (error) {
            button.disabled = false;
            showToast('danger', error instanceof Error ? error.message : 'Request failed.');
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    const importPage = document.querySelector<HTMLElement>('[data-import-page]');
    if (importPage) {
        initImportPage(importPage);
    }
    const blacklistPage = document.querySelector<HTMLElement>('[data-import-blacklist]');
    if (blacklistPage) {
        initBlacklistPage(blacklistPage);
    }
});
