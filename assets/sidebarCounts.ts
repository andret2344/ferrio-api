/**
 * The live counts of the admin sidebar. One endpoint answers every count and this is the only code that
 * writes them; a page script that changed something calls `notifyCountsChanged()` and never counts itself.
 * The markup and the first values come from templates/components/sidebar.html.twig.
 */

export const COUNTS_CHANGED_EVENT = 'ferrio:counts-changed';

type Counts = Readonly<Record<string, number>>;

interface CountsResponse {
    readonly counts: Counts;
}

export function notifyCountsChanged(): void {
    document.dispatchEvent(new CustomEvent(COUNTS_CHANGED_EVENT));
}

/** "12 345", as the template's number_format. */
function formatCount(count: number): string {
    return String(count).replace(/\B(?=(\d{3})+$)/g, ' ');
}

export class SidebarCounts {
    private latestRequest = 0;

    constructor(private readonly sidebar: HTMLElement, private readonly url: string) {
        document.addEventListener(COUNTS_CHANGED_EVENT, () => void this.refresh());
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                void this.refresh();
            }
        });
        void this.refresh();
    }

    private async refresh(): Promise<void> {
        const request = ++this.latestRequest;
        try {
            // Without X-Requested-With, Symfony would remember this URL as the page to open after a login.
            const response = await fetch(this.url, {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            });
            if (!response.ok) {
                return;
            }
            const payload: CountsResponse = await response.json();
            // Answers may come out of order; an older one would bring back a count already changed.
            if (request === this.latestRequest) {
                this.render(payload.counts);
            }
        } catch {
            // Offline or signed out: the last known counts stay, the next refresh tries again.
        }
    }

    private render(counts: Counts): void {
        this.sidebar.querySelectorAll<HTMLElement>('[data-nav-count]').forEach(badge => {
            const count = counts[badge.dataset.navCount ?? ''];
            if (count !== undefined) {
                this.renderBadge(badge, count);
            }
        });
        this.sidebar.querySelectorAll<HTMLElement>('[data-nav-warning]').forEach(warning => {
            const keys = (warning.dataset.navWarning ?? '').split(' ');
            warning.hidden = !keys.some(key => (counts[key] ?? 0) > 0);
        });
    }

    private renderBadge(badge: HTMLElement, count: number): void {
        badge.textContent = formatCount(count);
        badge.hidden = false;
        if (badge.dataset.navTone) {
            badge.classList.toggle(`sidebar-badge-${badge.dataset.navTone}`, count > 0);
        }
        const link = badge.closest<HTMLElement>('[data-nav-title]');
        if (!link) {
            return;
        }
        const text = link.dataset.navTitle ?? '';
        if (count > 0) {
            link.title = `${text} (${[formatCount(count), link.dataset.navUnit].filter(Boolean).join(' ')})`;
        } else {
            link.title = text;
        }
    }
}
