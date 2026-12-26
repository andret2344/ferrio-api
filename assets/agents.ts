import * as bootstrap from 'bootstrap';
import {showToast} from './toast';

/**
 * People → Agents (/admin/agents). Every change reloads the page afterwards, so the table and the history
 * always show what the server stored. The token of a new or rotated agent lives only in the token modal
 * and is wiped from it when the modal closes.
 */

interface AgentResponse {
    readonly error?: string;
    readonly signed_out?: boolean;
    readonly name?: string;
    readonly token?: string;
}

async function postJson(url: string, token: string, body: Record<string, unknown>): Promise<AgentResponse> {
    const response = await fetch(url, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
        body: JSON.stringify({...body, _token: token}),
        cache: 'no-store',
    });
    const payload: AgentResponse = await response.json().catch(() => ({}));
    if (payload.signed_out) {
        window.location.assign('/');
    }
    if (!response.ok) {
        throw new Error(payload.error || `HTTP ${response.status}`);
    }
    return payload;
}

function modal(id: string): {element: HTMLElement; instance: bootstrap.Modal} {
    const element = document.getElementById(id)!;
    return {element, instance: bootstrap.Modal.getOrCreateInstance(element)};
}

function fieldValue(form: HTMLFormElement, name: string): string {
    const field = form.elements.namedItem(name);
    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
        return field.value.trim();
    }
    return '';
}

function setField(form: HTMLFormElement, name: string, value: string): void {
    const field = form.elements.namedItem(name);
    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) {
        field.value = value;
    }
}

function showError(form: HTMLFormElement, message: string | null): void {
    const box = form.querySelector<HTMLElement>('[data-role="error"]');
    if (!box) {
        return;
    }
    box.textContent = message ?? '';
    box.classList.toggle('d-none', message === null);
}

function initTokenModal(): (name: string, token: string) => void {
    const {element, instance} = modal('agentTokenModal');
    const tokenField = element.querySelector<HTMLInputElement>('[data-role="token"]')!;
    const nameField = element.querySelector<HTMLElement>('[data-role="name"]')!;
    element.querySelector<HTMLButtonElement>('[data-role="copy"]')!.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(tokenField.value);
            showToast('success', 'Token copied.');
        } catch {
            tokenField.select();
            showToast('danger', 'Copy failed - the token is selected, copy it by hand.');
        }
    });
    element.addEventListener('hidden.bs.modal', () => {
        tokenField.value = '';
        window.location.reload();
    });
    return (name: string, token: string) => {
        nameField.textContent = name;
        tokenField.value = token;
        instance.show();
    };
}

function initAgentsPage(page: HTMLElement): void {
    const csrf = page.dataset.csrfToken ?? '';
    const showToken = initTokenModal();
    const create = modal('agentCreateModal');
    const rotate = modal('agentRotateModal');
    const limits = modal('agentLimitsModal');
    const llm = modal('agentLlmModal');
    let targetUrl = '';

    function bindForm(form: HTMLFormElement, owner: bootstrap.Modal, build: () => Record<string, unknown>, done: (payload: AgentResponse) => void): void {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const submit = form.querySelector<HTMLButtonElement>('button[type="submit"]');
            if (submit) {
                submit.disabled = true;
            }
            showError(form, null);
            try {
                const payload = await postJson(targetUrl, csrf, build());
                setField(form, 'password', '');
                owner.hide();
                done(payload);
            } catch (error) {
                setField(form, 'password', '');
                showError(form, error instanceof Error ? error.message : 'Request failed.');
            } finally {
                if (submit) {
                    submit.disabled = false;
                }
            }
        });
    }

    const createForm = create.element.querySelector<HTMLFormElement>('form')!;
    bindForm(createForm, create.instance, () => ({
        name: fieldValue(createForm, 'name'),
        llm: fieldValue(createForm, 'llm'),
        submissions: fieldValue(createForm, 'submissions'),
        pending: fieldValue(createForm, 'pending'),
        corrections: fieldValue(createForm, 'corrections'),
        corrections_pending: fieldValue(createForm, 'corrections_pending'),
        password: fieldValue(createForm, 'password'),
    }), payload => showToken(payload.name ?? '', payload.token ?? ''));

    const rotateForm = rotate.element.querySelector<HTMLFormElement>('form')!;
    bindForm(rotateForm, rotate.instance, () => ({
        password: fieldValue(rotateForm, 'password'),
    }), payload => showToken(payload.name ?? '', payload.token ?? ''));

    const limitsForm = limits.element.querySelector<HTMLFormElement>('form')!;
    bindForm(limitsForm, limits.instance, () => ({
        submissions: fieldValue(limitsForm, 'submissions'),
        pending: fieldValue(limitsForm, 'pending'),
        corrections: fieldValue(limitsForm, 'corrections'),
        corrections_pending: fieldValue(limitsForm, 'corrections_pending'),
    }), () => window.location.reload());

    const llmForm = llm.element.querySelector<HTMLFormElement>('form')!;
    bindForm(llmForm, llm.instance, () => ({
        llm: fieldValue(llmForm, 'llm'),
    }), () => window.location.reload());

    page.addEventListener('click', async event => {
        const button = (event.target as HTMLElement).closest<HTMLButtonElement>('[data-agent-action]');
        if (!button) {
            return;
        }
        const row = button.closest<HTMLElement>('[data-agent-row]');
        const name = row?.dataset.agentName ?? '';
        targetUrl = button.dataset.url ?? '';
        switch (button.dataset.agentAction) {
            case 'create':
                targetUrl = page.dataset.createUrl ?? '';
                createForm.reset();
                showError(createForm, null);
                create.instance.show();
                break;
            case 'rotate':
                rotateForm.reset();
                showError(rotateForm, null);
                rotate.element.querySelector<HTMLElement>('[data-role="name"]')!.textContent = name;
                rotate.instance.show();
                break;
            case 'limits':
                limitsForm.reset();
                showError(limitsForm, null);
                limits.element.querySelector<HTMLElement>('[data-role="name"]')!.textContent = name;
                setField(limitsForm, 'submissions', row?.dataset.submissions ?? '');
                setField(limitsForm, 'pending', row?.dataset.pending ?? '');
                setField(limitsForm, 'corrections', row?.dataset.corrections ?? '');
                setField(limitsForm, 'corrections_pending', row?.dataset.correctionsPending ?? '');
                limits.instance.show();
                break;
            case 'llm':
                showError(llmForm, null);
                llm.element.querySelector<HTMLElement>('[data-role="name"]')!.textContent = name;
                setField(llmForm, 'llm', row?.dataset.llm ?? '');
                llm.instance.show();
                break;
            case 'disable':
            case 'enable':
                button.disabled = true;
                try {
                    await postJson(targetUrl, csrf, {});
                    window.location.reload();
                } catch (error) {
                    button.disabled = false;
                    showToast('danger', error instanceof Error ? error.message : 'Request failed.');
                }
                break;
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    const page = document.querySelector<HTMLElement>('[data-agents-page]');
    if (page) {
        initAgentsPage(page);
    }
});
