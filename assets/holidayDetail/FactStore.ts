import axios from 'axios';
import {FactsResult, GenerateDate} from '../aiGenerate';

export interface HolidayIdentity {
    readonly name: string;
    readonly date: GenerateDate;
    readonly country: string;
}

/**
 * The confirmed facts about the holiday on the page. They are looked for once and every language's
 * description is written from them: the search is the expensive part, and texts written from separate
 * searches used to contradict each other. A changed name, date or country asks anew; so does a
 * failure and forget().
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
