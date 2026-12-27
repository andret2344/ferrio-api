import axios from 'axios';
import {FactsResult, GenerateDate} from '../aiGenerate';

export interface HolidayIdentity {
    readonly name: string;
    readonly date: GenerateDate;
    readonly country: string;
    /** The Source URLs on the page: where the search starts. */
    readonly sourceUrls: readonly string[];
}

/**
 * The confirmed facts about the holiday on the page. They are looked for once and every language's
 * description is written from them: the search is the expensive part, and texts written from separate
 * searches used to contradict each other. A changed name, date or country asks anew; so does a
 * failure and forget(). A changed Source URL does not: picking a suggested page after the first
 * description would make the next language pay for a second search.
 */
export class FactStore {
    private key = '';
    private pending: Promise<FactsResult> | null = null;

    find(holiday: HolidayIdentity): Promise<FactsResult> {
        const payload: Record<string, unknown> = {...holiday.date, name: holiday.name};
        if (holiday.country && holiday.country !== 'null') {
            payload.country = holiday.country;
        }
        const key = JSON.stringify(payload);
        if (this.pending && this.key === key) {
            return this.pending;
        }
        if (holiday.sourceUrls.length > 0) {
            payload.source_urls = holiday.sourceUrls;
        }
        const request = axios.post<FactsResult>('/admin/api/generate/facts', payload).then(res => res.data);
        this.key = key;
        this.pending = request;
        request.catch(() => {
            if (this.pending === request) {
                this.forget();
            }
        });
        return request;
    }

    forget(): void {
        this.pending = null;
    }
}
