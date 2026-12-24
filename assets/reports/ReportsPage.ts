import {initUserIdCopy} from '../userIdCopy';
import {notifyCountsChanged} from '../sidebarCounts';
import {USER_UPDATED_EVENT, UserUpdatedDetail} from '../users';
import {DeleteConfirm} from './DeleteConfirm';
import {ModerationModal} from './ModerationModal';
import {ErrorContent, SuggestionContent} from './ReportContent';
import {Decision, ReportRow} from './ReportRow';
import {ReportsTable} from './ReportsTable';

/**
 * One reports page (/admin/reports/{type}): the table and the moderation modal of its kind - the
 * template renders the suggestion modal or the error one. A decision or a delete in the modal goes
 * to the table, which updates its row and summary.
 */
export class ReportsPage {
    private readonly table: ReportsTable;
    private readonly suggestionModal: ModerationModal | null = null;
    private readonly errorModal: ModerationModal | null = null;

    constructor(pane: HTMLElement) {
        this.table = new ReportsTable(pane, row => this.open(row));
        const confirm = new DeleteConfirm();
        const callbacks = {
            confirm,
            onSaved: (row: ReportRow, decision: Decision) => {
                this.table.applyDecision(row, decision);
                notifyCountsChanged();
            },
            onDeleted: (row: ReportRow) => {
                this.table.remove(row);
                notifyCountsChanged();
            },
        };
        const suggestionEl = document.getElementById('moderateSuggestionModal');
        if (suggestionEl) {
            this.suggestionModal = new ModerationModal(suggestionEl, {
                formPrefix: 'suggestion', reporterPrefix: 'suggestionReport',
                content: new SuggestionContent(), ...callbacks,
            });
        }
        const errorEl = document.getElementById('moderateErrorModal');
        if (errorEl) {
            this.errorModal = new ModerationModal(errorEl, {
                formPrefix: 'error', reporterPrefix: 'errorReport',
                content: new ErrorContent(), ...callbacks,
            });
        }
        initUserIdCopy();
        document.addEventListener(USER_UPDATED_EVENT, event => this.userUpdated((event as CustomEvent<UserUpdatedDetail>).detail));
    }

    private open(row: ReportRow): void {
        const modal = row.isError() ? this.errorModal : this.suggestionModal;
        modal?.open(row);
    }

    /**
     * A ban or unban made in the shared user modals (users.ts). The user's rows and an open modal take
     * the new state - unless reports were deleted with the ban: then the table is stale and only a
     * reload shows honestly what is left.
     */
    private userUpdated(detail: UserUpdatedDetail): void {
        if (detail.deletedReports > 0) {
            globalThis.location.reload();
            return;
        }
        this.table.applyBan(detail.userId, detail.banned, detail.reason);
        this.suggestionModal?.applyBan(detail.userId, detail.banned, detail.reason);
        this.errorModal?.applyBan(detail.userId, detail.banned, detail.reason);
    }
}
