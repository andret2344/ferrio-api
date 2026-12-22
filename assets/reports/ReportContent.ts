import {formatReportType} from './format';
import {setField} from './ReporterCard';
import {Report} from './ReportRow';

/** The part of a moderation modal that differs between suggestions and error reports. */
export interface ReportContent {
    show(report: Report): void;
    /** The modal closed. */
    reset(): void;
}

function byId(id: string): HTMLElement | null {
    return document.getElementById(id);
}

/** What the user suggested: name, date, country and description. */
export class SuggestionContent implements ReportContent {
    show(report: Report): void {
        setField(byId('suggestionReportName'), report.name);
        setField(byId('suggestionReportDate'), report.date);
        setField(byId('suggestionReportCountry'), report.country);
        setField(byId('suggestionReportDescription'), report.description);
    }

    reset(): void {
        // Nothing outlives the modal.
    }
}

/**
 * What the user reported as wrong, and the holiday the report is about - in the reported language,
 * with a Polish fallback the server already chose. A click on the holiday opens its page.
 */
export class ErrorContent implements ReportContent {
    private detailHref = '';
    private readonly content = byId('referredHolidayContent');

    constructor() {
        this.content?.addEventListener('click', () => this.openDetail());
        this.content?.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                this.openDetail();
            }
        });
    }

    show(report: Report): void {
        setField(byId('errorReportType'), formatReportType(report.type));
        setField(byId('errorReportDescription'), report.description);
        this.detailHref = report.detailHref;
        this.renderReferred(report);
    }

    reset(): void {
        this.detailHref = '';
    }

    private renderReferred(report: Report): void {
        const name = byId('referredHolidayName');
        const lang = byId('referredHolidayLang');
        const description = byId('referredHolidayDescription');
        const empty = byId('referredHolidayEmpty');
        if (!this.content || !name || !lang || !description || !empty) {
            return;
        }
        name.textContent = report.referredName;
        lang.textContent = report.referredLang.toUpperCase();
        lang.classList.toggle('d-none', !report.referredLang || !report.referredName);
        description.textContent = report.referredDescription;
        description.classList.toggle('d-none', !report.referredDescription);
        const none = !report.referredName && !report.referredDescription;
        this.content.classList.toggle('d-none', none);
        empty.classList.toggle('d-none', !none);
        this.content.classList.toggle('clickable', this.detailHref !== '');
        if (this.detailHref) {
            this.content.setAttribute('role', 'button');
        } else {
            this.content.removeAttribute('role');
        }
    }

    private openDetail(): void {
        if (this.detailHref) {
            globalThis.location.assign(this.detailHref);
        }
    }
}
