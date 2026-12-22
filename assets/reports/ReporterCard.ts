import {formatExact} from '../localTime';
import {devicePillsHtml, formatUserLine} from './format';
import {Report} from './ReportRow';

export type ReporterPrefix = 'suggestionReport' | 'errorReport';

function byId(id: string): HTMLElement | null {
    return document.getElementById(id);
}

/** A field of the modal: the value, or a muted dash when there is none. */
export function setField(el: HTMLElement | null, value: string, html = false): void {
    if (!el) {
        return;
    }
    if (!value) {
        el.textContent = '—';
    } else if (html) {
        el.innerHTML = value;
    } else {
        el.textContent = value;
    }
    el.classList.toggle('report-content-empty', !value);
}

/**
 * The head of a moderation modal about who reported and from what: the moment, the device pills, the
 * user with avatar and copyable id, and the ban state with the ban/unban buttons (users.ts owns the
 * modals those open). Its state is the reporter shown, so a ban made elsewhere can update it.
 */
export class ReporterCard {
    private userId = '';
    private banned = false;
    private banReason = '';

    constructor(private readonly prefix: ReporterPrefix) {
    }

    show(report: Report): void {
        setField(this.el('Datetime'), report.datetime ? formatExact(new Date(report.datetime)) : '');
        setField(this.el('User'), formatUserLine(report.userName, report.userEmail));
        setField(this.el('Pills'), devicePillsHtml(report.device), true);
        this.showAvatar(report.userAvatar);
        this.userId = report.userId;
        this.banned = report.banned;
        this.banReason = report.banReason;
        this.render();
    }

    /** A ban or unban made in the shared user modals, if it is about the reporter shown. */
    applyBan(userId: string, banned: boolean, reason: string): void {
        if (userId !== this.userId) {
            return;
        }
        this.banned = banned;
        this.banReason = reason;
        this.render();
    }

    private render(): void {
        const chip = this.el('UserId');
        if (chip) {
            chip.dataset.userId = this.userId;
            chip.title = this.userId ? `Copy user ID (${this.userId})` : '';
            chip.classList.toggle('d-none', !this.userId);
        }
        const badge = this.el('BanBadge');
        const banBtn = this.el('BanBtn');
        const unbanBtn = this.el('UnbanBtn');
        if (!badge || !banBtn || !unbanBtn) {
            return;
        }
        badge.title = this.banReason;
        badge.classList.toggle('d-none', !this.banned);
        banBtn.classList.toggle('d-none', this.banned || !this.userId);
        unbanBtn.classList.toggle('d-none', !this.banned);
        banBtn.dataset.userId = this.userId;
        banBtn.dataset.banReason = this.banReason;
        unbanBtn.dataset.userId = this.userId;
        const role = this.el('Role');
        if (role) {
            role.textContent = this.banned ? 'Reporter · banned' : 'Reporter';
        }
    }

    /** The avatar shows once it has loaded; until then, or when it fails, the person icon does. */
    private showAvatar(url: string): void {
        const container = this.el('Avatar');
        const img = container?.querySelector<HTMLImageElement>('.report-user-avatar-img');
        const icon = container?.querySelector<HTMLElement>('i');
        if (!img || !icon) {
            return;
        }
        const loaded = (ok: boolean): void => {
            img.classList.toggle('d-none', !ok);
            icon.classList.toggle('d-none', ok);
        };
        loaded(false);
        if (!url) {
            return;
        }
        img.onload = () => loaded(true);
        img.onerror = () => loaded(false);
        img.src = url;
    }

    private el(suffix: string): HTMLElement | null {
        return byId(`${this.prefix}${suffix}`);
    }
}
