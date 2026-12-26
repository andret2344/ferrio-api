import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('bootstrap', () => ({
    Modal: {getOrCreateInstance: () => ({show: vi.fn(), hide: vi.fn()})},
}));

const LLM_SELECT = `
    <select name='llm' required>
        <option value='' disabled selected>Choose the LLM</option>
        <option value='claude'>Claude</option>
        <option value='gemini'>Gemini</option>
    </select>`;

function form(id: string, fields: string): string {
    return `<div id='${id}'><form><span data-role='name'></span>${fields}<div data-role='error'></div><button type='submit'></button></form></div>`;
}

function llmSelect(modalId: string): HTMLSelectElement {
    return document.querySelector<HTMLSelectElement>(`#${modalId} [name="llm"]`)!;
}

function submit(modalId: string): void {
    document.querySelector(`#${modalId} form`)!.dispatchEvent(new Event('submit', {cancelable: true}));
}

describe('agents page', () => {
    const fetchMock = vi.fn();

    function sentBody(): Record<string, unknown> {
        return JSON.parse(fetchMock.mock.calls[0][1].body);
    }

    beforeAll(async () => {
        document.body.innerHTML = `
            <main data-agents-page data-csrf-token='csrf' data-create-url='/create'>
                <button data-agent-action='create'></button>
                <div data-agent-row='1' data-agent-name='dot' data-llm='gemini'>
                    <button data-agent-action='llm' data-url='/1/llm'></button>
                </div>
            </main>
            ${form('agentCreateModal', `<input name='name'>${LLM_SELECT}<input name='password'>`)}
            ${form('agentRotateModal', '')}
            ${form('agentLimitsModal', '')}
            ${form('agentLlmModal', LLM_SELECT)}
            <div id='agentTokenModal'><span data-role='name'></span><input data-role='token'><button data-role='copy'></button></div>`;
        vi.stubGlobal('fetch', fetchMock);
        await import('../../assets/agents');
        document.dispatchEvent(new Event('DOMContentLoaded'));
    });

    beforeEach(() => {
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({ok: false, status: 422, json: async () => ({error: 'Refused.'})});
    });

    it('opens the LLM form on the current one and sends the chosen one', () => {
        document.querySelector<HTMLElement>('[data-agent-action="llm"]')!.click();
        expect(llmSelect('agentLlmModal').value).toBe('gemini');

        llmSelect('agentLlmModal').value = 'claude';
        submit('agentLlmModal');

        expect(fetchMock.mock.calls[0][0]).toBe('/1/llm');
        expect(sentBody()).toEqual({llm: 'claude', _token: 'csrf'});
    });

    it('starts a new agent with no LLM chosen and sends the choice', () => {
        document.querySelector<HTMLElement>('[data-agent-action="create"]')!.click();
        expect(llmSelect('agentCreateModal').value).toBe('');

        llmSelect('agentCreateModal').value = 'claude';
        submit('agentCreateModal');

        expect(fetchMock.mock.calls[0][0]).toBe('/create');
        expect(sentBody().llm).toBe('claude');
    });
});
