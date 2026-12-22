import * as bootstrap from 'bootstrap';
import {DeviceInfo} from './format';

/** Everything the moderation modal shows about one report, read from its row's data attributes. */
export interface Report {
    readonly kind: string;
    readonly id: string;
    readonly state: string;
    readonly comment: string;
    readonly holidayId: string;
    readonly name: string;
    readonly description: string;
    readonly date: string;
    readonly country: string;
    readonly type: string;
    readonly datetime: string;
    readonly userId: string;
    readonly userName: string;
    readonly userEmail: string;
    readonly userAvatar: string;
    readonly banned: boolean;
    readonly banReason: string;
    readonly device: DeviceInfo;
    readonly referredName: string;
    readonly referredDescription: string;
    readonly referredLang: string;
    readonly detailHref: string;
}

export interface Decision {
    readonly state: string;
    readonly comment: string | null;
    readonly holidayId: number | null;
}

function refreshCommentPopover(button: HTMLElement): void {
    bootstrap.Popover.getInstance(button)?.dispose();
    if (!button.classList.contains('d-none')) {
        new bootstrap.Popover(button, {trigger: 'focus', placement: 'top'});
    }
}

/**
 * One `tr.report-row` of the reports table (admin/components/reports_table.html.twig). The row's data
 * attributes are its state: the server renders them, and a decision or a ban changes them here, so a
 * modal opened again shows what was saved.
 */
export class ReportRow {
    constructor(readonly el: HTMLElement) {
        const comment = this.commentButton();
        if (comment && !comment.classList.contains('d-none')) {
            refreshCommentPopover(comment);
        }
    }

    get kind(): string {
        return this.el.dataset.kind ?? '';
    }

    get id(): string {
        return this.el.dataset.id ?? '';
    }

    get state(): string {
        return this.el.dataset.state ?? '';
    }

    get userId(): string {
        return this.el.dataset.reportUserId ?? '';
    }

    isError(): boolean {
        return this.kind.endsWith('_error');
    }

    report(): Report {
        const data = this.el.dataset;
        return {
            kind: this.kind,
            id: this.id,
            state: this.state,
            comment: data.comment ?? '',
            holidayId: data.holidayId ?? '',
            name: data.reportName ?? '',
            description: data.reportDescription ?? '',
            date: data.reportDate ?? '',
            country: data.reportCountry ?? '',
            type: data.reportType ?? '',
            datetime: data.reportDatetime ?? '',
            userId: this.userId,
            userName: data.reportUserName ?? '',
            userEmail: data.reportUserEmail ?? '',
            userAvatar: data.reportUserAvatar ?? '',
            banned: data.reportUserBanned === '1',
            banReason: data.reportUserBanReason ?? '',
            device: {
                platform: data.platform ?? '',
                realDevice: data.realDevice ?? '',
                deviceCountry: data.deviceCountry ?? '',
                osVersion: data.osVersion ?? '',
                appVersion: data.appVersion ?? '',
                appBuild: data.appBuild ?? '',
            },
            referredName: data.referredName ?? '',
            referredDescription: data.referredDescription ?? '',
            referredLang: data.referredLang ?? '',
            detailHref: data.detailHref ?? '',
        };
    }

    /** What the server stored after a decision. */
    applyDecision(decision: Decision): void {
        this.el.dataset.state = decision.state;
        this.el.dataset.comment = decision.comment ?? '';
        if (decision.holidayId !== null) {
            this.el.dataset.holidayId = String(decision.holidayId);
        }
        const badge = this.el.querySelector<HTMLElement>('[data-role="state-badge"]');
        if (badge) {
            badge.textContent = decision.state;
            badge.className = `badge report-state report-state-${decision.state.toLowerCase()}`;
        }
        const comment = this.commentButton();
        if (comment) {
            const text = decision.comment?.trim() ? decision.comment : '';
            comment.dataset.bsContent = text ?? '';
            comment.classList.toggle('d-none', !text);
            refreshCommentPopover(comment);
        }
    }

    applyBan(banned: boolean, reason: string): void {
        this.el.dataset.reportUserBanned = banned ? '1' : '';
        this.el.dataset.reportUserBanReason = reason;
        const badge = this.el.querySelector<HTMLElement>('[data-role="user-ban-badge"]');
        if (badge) {
            badge.title = reason;
            badge.classList.toggle('d-none', !banned);
        }
    }

    remove(): void {
        const comment = this.commentButton();
        if (comment) {
            bootstrap.Popover.getInstance(comment)?.dispose();
        }
        this.el.remove();
    }

    private commentButton(): HTMLElement | null {
        return this.el.querySelector<HTMLElement>('[data-role="comment-popover"]');
    }
}
