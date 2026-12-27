import {showToast} from '../../assets/toast';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import axios from 'axios';
import {addTranslation, byId, FixtureOptions, mountDetailPage, role, section, settle, toggle, type} from './holidayDetailFixture';

vi.mock('axios', () => ({default: {post: vi.fn()}}));
vi.mock('bootstrap', () => {
    const instance = {show: vi.fn(), hide: vi.fn()};
    return {
        Dropdown: {getOrCreateInstance: vi.fn(() => instance), getInstance: vi.fn(() => instance)},
        Modal: {getOrCreateInstance: vi.fn(() => instance)},
    };
});
vi.mock('../../assets/toast', () => ({showToast: vi.fn()}));

const post = vi.mocked(axios.post);

/**
 * Mounts the page and starts a fresh copy of its script. The script's DOMContentLoaded listener is
 * caught and called directly: dispatching the event would also wake the listeners of every earlier
 * copy, wiring each button several times over.
 */
async function open(options: FixtureOptions = {}): Promise<void> {
    mountDetailPage(options);
    vi.resetModules();
    const listen = vi.spyOn(document, 'addEventListener');
    await import('../../assets/holidayDetail');
    const start = [...listen.mock.calls].reverse().find(([event]) => event === 'DOMContentLoaded')?.[1] as (() => void) | undefined;
    listen.mockRestore();
    if (!start) {
        throw new Error('The page script registered no DOMContentLoaded listener');
    }
    start();
}

function save(): HTMLButtonElement {
    return byId<HTMLButtonElement>('detail-save');
}

/** A request the test resolves by hand, to look at the page while it is in flight. */
function pendingPost(): (data: unknown) => void {
    let resolve: (data: unknown) => void = () => undefined;
    post.mockImplementationOnce(() => new Promise(done => {
        resolve = data => done({data});
    }));
    return data => resolve(data);
}

const FACTS = {
    facts: [{claim: 'Kot ma święto.', quote: 'Cats have their own day.', url: 'https://example.org/a'}],
    rejected: 1,
    sources: [{url: 'https://example.org/a', title: 'A', recommended: true}],
    date_note: null as string | null,
};

/** Answers the search for facts at once, every other request with `data`. */
function answerWith(data: unknown, facts: unknown = FACTS): void {
    post.mockImplementation(async url => ({data: url === '/admin/api/generate/facts' ? facts : data}));
}

function urls(): string[] {
    return post.mock.calls.map(([url]) => url);
}

function lastPayload(): Record<string, any> {
    return post.mock.calls[post.mock.calls.length - 1][1] as Record<string, any>;
}

beforeEach(() => {
    post.mockReset();
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('Save button', () => {
    it('stays disabled until something changes, and again once the change is undone', async () => {
        await open();
        expect(save().disabled).toBe(true);
        type(byId('source-name'), 'Dzień Psa');
        expect(save().disabled).toBe(false);
        type(byId('source-name'), 'Dzień Kota');
        expect(save().disabled).toBe(true);
    });

    it('reacts to every metadata field and the tags', async () => {
        await open();
        type(byId('meta-day'), '16');
        expect(save().disabled).toBe(false);
        type(byId('meta-day'), '15');
        toggle(byId('meta-mature'));
        expect(save().disabled).toBe(false);
        toggle(byId('meta-mature'));
        toggle(byId('meta-country'), 'null');
        expect(save().disabled).toBe(false);
        toggle(byId('meta-country'), 'PL');
        expect(save().disabled).toBe(true);
        byId('meta-tag-menu').querySelector<HTMLButtonElement>('button')!.click();
        expect(save().disabled).toBe(false);
    });

    it('on a new holiday enables as soon as the Polish name is there', async () => {
        await open({isNew: true, sourceName: ''});
        expect(save().disabled).toBe(true);
        type(byId('source-name'), 'Dzień Psa');
        expect(save().disabled).toBe(false);
    });

    it('counts an added translation only once it has text, and a removed stored one at once', async () => {
        await open({translations: {en: {name: 'Cat Day', description: 'About cats.'}}});
        addTranslation('de');
        expect(save().disabled).toBe(true);
        type(role(section('de'), 'name-input'), 'Katzentag');
        expect(save().disabled).toBe(false);
        role<HTMLButtonElement>(section('de'), 'remove').click();
        expect(save().disabled).toBe(true);
        role<HTMLButtonElement>(section('en'), 'remove').click();
        expect(save().disabled).toBe(false);
    });

    it('marks a changed translation section as dirty', async () => {
        await open({translations: {en: {name: 'Cat Day', description: 'About cats.'}}});
        expect(section('en').classList.contains('translate-section-dirty')).toBe(false);
        type(role(section('en'), 'description-input'), 'Changed.');
        expect(section('en').classList.contains('translate-section-dirty')).toBe(true);
    });
});

describe('Add translation menu', () => {
    it('offers only languages not on the page and hides once all are added', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        const items = () => Array.from(byId('translate-add-menu').querySelectorAll('button')).map(b => b.textContent);
        expect(items()).toEqual(['DEGerman']);
        addTranslation('de');
        expect(document.querySelector('.translate-add')!.classList.contains('d-none')).toBe(true);
        role<HTMLButtonElement>(section('de'), 'remove').click();
        expect(items()).toEqual(['DEGerman']);
    });
});

describe('AI buttons', () => {
    it('need the date; translation names also the Polish name, descriptions the name in their language', async () => {
        await open({translations: {en: {name: '', description: null}}});
        const sourceAi = byId<HTMLButtonElement>('source-description-ai');
        const nameAi = role<HTMLButtonElement>(section('en'), 'ai-name');
        const descAi = role<HTMLButtonElement>(section('en'), 'ai-description');
        expect([sourceAi.disabled, nameAi.disabled, descAi.disabled]).toEqual([false, false, true]);

        type(role(section('en'), 'name-input'), 'Cat Day');
        expect(descAi.disabled).toBe(false);

        type(byId('meta-day'), '');
        expect([sourceAi.disabled, nameAi.disabled, descAi.disabled]).toEqual([true, true, true]);

        type(byId('meta-day'), '15');
        type(byId('source-name'), '');
        expect([sourceAi.disabled, nameAi.disabled, descAi.disabled]).toEqual([true, true, false]);
    });

    it('on a floating holiday need the algorithm args', async () => {
        await open({kind: 'floating', algorithmArgs: ''});
        const sourceAi = byId<HTMLButtonElement>('source-description-ai');
        expect(sourceAi.disabled).toBe(true);
        type(byId('meta-algorithm-args'), '{"offset": 60}');
        expect(sourceAi.disabled).toBe(false);
    });

    it('keep the clicked button and its field locked until the answer, whatever else changes', async () => {
        await open();
        const button = byId<HTMLButtonElement>('source-description-ai');
        const field = byId<HTMLTextAreaElement>('source-description');
        post.mockResolvedValueOnce({data: FACTS});
        const answer = pendingPost();
        button.click();
        await settle();
        expect(button.disabled).toBe(true);
        expect(field.disabled).toBe(true);
        expect(button.querySelector('i')!.className).toContain('spin-icon');

        addTranslation('en');
        type(byId('meta-day'), '16');
        expect(button.disabled).toBe(true);
        expect(field.disabled).toBe(true);

        answer({result: 'Nowy opis.', unsupported: []});
        await settle();
        expect(button.disabled).toBe(false);
        expect(field.disabled).toBe(false);
        expect(field.value).toBe('Nowy opis.');
        expect(button.querySelector('i')!.className).toBe('bi bi-stars');
        expect(byId<HTMLInputElement>('source-ai-generated').checked).toBe(true);
        expect(save().disabled).toBe(false);
    });

    it('lock Save, Delete and Cancel while any generation runs, and ask before leaving', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        type(byId('source-name'), 'Dzień Psa');
        const cancel = byId<HTMLAnchorElement>('detail-cancel');
        const remove = byId<HTMLButtonElement>('detail-delete');
        const leaving = () => {
            const event = new Event('beforeunload', {cancelable: true});
            globalThis.dispatchEvent(event);
            return event.defaultPrevented;
        };
        expect([save().disabled, remove.disabled, leaving()]).toEqual([false, false, false]);

        post.mockResolvedValueOnce({data: FACTS});
        const first = pendingPost();
        byId<HTMLButtonElement>('source-description-ai').click();
        await settle();
        const second = pendingPost();
        role<HTMLButtonElement>(section('en'), 'ai-description').click();
        await settle();
        expect([save().disabled, remove.disabled]).toEqual([true, true]);
        expect(cancel.classList.contains('disabled')).toBe(true);
        expect(cancel.getAttribute('aria-disabled')).toBe('true');
        const click = new MouseEvent('click', {cancelable: true});
        cancel.dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        expect(leaving()).toBe(true);

        first({result: 'Opis.', unsupported: []});
        await settle();
        expect([save().disabled, remove.disabled, leaving()]).toEqual([true, true, true]);

        second({error: 'Overloaded'});
        await settle();
        expect([save().disabled, remove.disabled, leaving()]).toEqual([false, false, false]);
        expect(cancel.classList.contains('disabled')).toBe(false);
        const later = new MouseEvent('click', {cancelable: true});
        cancel.dispatchEvent(later);
        expect(later.defaultPrevented).toBe(false);
    });

    it('release the button and the field after a failed request too', async () => {
        await open();
        const button = byId<HTMLButtonElement>('source-description-ai');
        post.mockRejectedValueOnce(new Error('offline'));
        button.click();
        await settle();
        expect(button.disabled).toBe(false);
        expect(byId<HTMLTextAreaElement>('source-description').disabled).toBe(false);
        expect(byId<HTMLTextAreaElement>('source-description').value).toBe('Opis.');
    });

    it('send the date or the rule, the name, the type and the country', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        answerWith({result: 'x', unsupported: []});
        role<HTMLButtonElement>(section('en'), 'ai-description').click();
        await settle();
        expect(post).toHaveBeenCalledWith('/admin/api/generate/facts', {day: 15, month: 8, name: 'Dzień Kota', country: 'PL'});
        expect(post).toHaveBeenCalledWith('/admin/api/generate', {
            day: 15, month: 8, type: 'description', name: 'Cat Day', language: 'English', country: 'PL',
            source_name: 'Dzień Kota', facts: FACTS.facts,
        });

        await open({kind: 'floating', algorithmArgs: '{"offset": 60}'});
        byId<HTMLButtonElement>('source-description-ai').click();
        await settle();
        expect(lastPayload()).toEqual({
            algorithm: 'easter_offset', algorithm_args: {offset: 60}, type: 'description_pl', name: 'Dzień Kota', country: 'PL', facts: FACTS.facts,
        });
    });

    it('show the reason the server gave when the model\'s answer was unusable', async () => {
        await open();
        post.mockRejectedValueOnce({response: {data: {error: 'The model refused to write this text.'}}});
        byId<HTMLButtonElement>('source-description-ai').click();
        await settle();
        expect(vi.mocked(showToast)).toHaveBeenLastCalledWith('danger', 'The model refused to write this text.', 10000);
        expect(byId<HTMLTextAreaElement>('source-description').value).toBe('Opis.');
    });

    it('offer the sources under the URL field without writing into it, and show a date note', async () => {
        await open();
        answerWith({result: 'Opis.', unsupported: []}, {...FACTS, date_note: 'Sources say 16 August.'});
        byId<HTMLButtonElement>('source-description-ai').click();
        await settle();
        const suggestions = byId('source-url-suggestions');
        expect(suggestions.classList.contains('d-none')).toBe(false);
        expect(byId<HTMLInputElement>('source-url').value).toBe('');
        expect(byId('source-date-note').textContent).toContain('Sources say 16 August.');

        Array.from(suggestions.querySelectorAll('button')).find(b => b.textContent === 'Use')!.click();
        expect(byId<HTMLInputElement>('source-url').value).toBe('https://example.org/a');
        expect(save().disabled).toBe(false);
    });
});

describe('Facts', () => {
    const generate = async (button: HTMLElement): Promise<void> => {
        button.click();
        await settle();
    };

    it('are looked for once for every language, and again when the holiday changes', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        answerWith({result: 'x', unsupported: []});
        await generate(byId('source-description-ai'));
        await generate(role(section('en'), 'ai-description'));
        expect(urls()).toEqual(['/admin/api/generate/facts', '/admin/api/generate', '/admin/api/generate']);

        type(byId('meta-day'), '16');
        await generate(byId('source-description-ai'));
        expect(urls().slice(3)).toEqual(['/admin/api/generate/facts', '/admin/api/generate']);
    });

    it('are looked for from the Source URLs on the page, each once', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null, url: 'https://un.org/cats'}}});
        type(byId('source-url'), ' https://un.org/cats ');
        answerWith({result: 'x', unsupported: []});
        await generate(byId('source-description-ai'));
        expect(post.mock.calls[0][1]).toMatchObject({source_urls: ['https://un.org/cats']});
    });

    it('are not looked for again when a suggested page becomes the Source URL', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        answerWith({result: 'x', unsupported: []});
        await generate(byId('source-description-ai'));
        type(byId('source-url'), 'https://example.org/a');
        await generate(role(section('en'), 'ai-description'));
        expect(urls().filter(url => url === '/admin/api/generate/facts')).toHaveLength(1);
    });

    it('are shared by two descriptions generated at the same time', async () => {
        await open({translations: {en: {name: 'Cat Day', description: null}}});
        answerWith({result: 'x', unsupported: []});
        byId('source-description-ai').click();
        role(section('en'), 'ai-description').click();
        await settle();
        expect(urls().filter(url => url === '/admin/api/generate/facts')).toHaveLength(1);
    });

    it('are looked for again after a failed search, which writes nothing', async () => {
        await open();
        post.mockRejectedValueOnce({response: {data: {error: 'No fact could be confirmed.'}}});
        await generate(byId('source-description-ai'));
        expect(vi.mocked(showToast)).toHaveBeenLastCalledWith('danger', 'No fact could be confirmed.', 10000);
        expect(urls()).toEqual(['/admin/api/generate/facts']);

        answerWith({result: 'Nowy.', unsupported: []});
        await generate(byId('source-description-ai'));
        expect(byId<HTMLTextAreaElement>('source-description').value).toBe('Nowy.');
    });

    it('are listed with the sentences they do not cover, as text only', async () => {
        await open();
        answerWith({result: 'x', unsupported: [{sentence: 'Założył je <b>Jan</b>.', reason: 'brak w faktach'}]});
        await generate(byId('source-description-ai'));
        const report = byId('source-fact-report');
        expect(report.classList.contains('d-none')).toBe(false);
        expect(report.querySelector('.fact-report-warning')!.textContent).toContain('Założył je <b>Jan</b>. - brak w faktach');
        expect(report.querySelector('b')).toBeNull();
        expect(report.querySelector('summary')!.textContent).toBe('Facts found: 1, dropped without a confirmed quote: 1');
        expect(report.querySelector('a')!.getAttribute('href')).toBe('https://example.org/a');

        answerWith({result: 'x', unsupported: []});
        report.querySelector('button')!.click();
        await settle();
        expect(urls().filter(url => url === '/admin/api/generate/facts')).toHaveLength(2);
        expect(report.querySelector('.fact-report-ok')).not.toBeNull();
    });

    it('say so when the text could not be checked', async () => {
        await open();
        answerWith({result: 'x', unsupported: null});
        await generate(byId('source-description-ai'));
        expect(byId('source-fact-report').querySelector('.fact-report-warning')!.textContent).toContain('the check failed');
    });
});

describe('Source URL', () => {
    it('shows Visit only for an address that looks like one', async () => {
        await open();
        const visit = byId<HTMLAnchorElement>('source-url-visit');
        expect(visit.classList.contains('d-none')).toBe(true);
        type(byId('source-url'), 'https://example.org/page');
        expect(visit.classList.contains('d-none')).toBe(false);
        expect(visit.getAttribute('href')).toBe('https://example.org/page');
    });

    it('drops the agent mark once the admin edits the address', async () => {
        await open({sourceUrl: 'https://agent.example/x', sourceUrlFromAgent: true});
        expect(document.getElementById('source-url-unverified')).not.toBeNull();
        type(byId('source-url'), 'https://other.example/y');
        expect(document.getElementById('source-url-unverified')).toBeNull();
    });
});

describe('Algorithm args', () => {
    it('takes the example of the picked algorithm as placeholder, fillable only into an empty field', async () => {
        await open({kind: 'floating', algorithmArgs: ''});
        const args = byId<HTMLTextAreaElement>('meta-algorithm-args');
        const fill = byId<HTMLButtonElement>('meta-algorithm-args-fill');
        expect(args.placeholder).toBe('{"offset": 60}');
        expect(fill.disabled).toBe(false);
        fill.click();
        expect(args.value).toBe('{"offset": 60}');
        expect(fill.disabled).toBe(true);

        type(args, '');
        toggle(byId('meta-algorithm'), 'earth_hour');
        expect(args.placeholder).toBe('');
        expect(fill.disabled).toBe(true);
    });

    it('refuses to save invalid JSON', async () => {
        await open({kind: 'floating', algorithmArgs: '{"offset": 60}'});
        type(byId('meta-algorithm-args'), '[1, 2]');
        save().click();
        await settle();
        expect(post).not.toHaveBeenCalled();
        expect(byId('meta-algorithm-args').classList.contains('is-invalid')).toBe(true);
        expect(byId('meta-algorithm-args-error').textContent).toBe('Algorithm args must be a valid JSON object.');
        expect(save().disabled).toBe(false);
    });
});

describe('Saving', () => {
    it('sends the source, the metadata and only the changed, added or removed translations', async () => {
        await open({
            selectedTags: [2],
            translations: {
                en: {name: 'Cat Day', description: 'About cats.', url: '', ai_generated: true},
                de: {name: 'Katzentag', description: null},
            },
        });
        post.mockResolvedValue({data: {success: false}});
        type(byId('source-name'), '  Dzień Kotów  ');
        type(role(section('en'), 'description-input'), 'More about cats.');
        role<HTMLButtonElement>(section('de'), 'remove').click();
        save().click();
        await settle();
        expect(post).toHaveBeenCalledWith('/save', {
            _token: 'token',
            source: {name: 'Dzień Kotów', description: 'Opis.', url: '', ai_generated: false},
            metadata: {country: 'PL', mature: false, tags: [2], day: 15, month: 8},
            translations: {
                de: {name: '', description: '', url: '', ai_generated: false},
                en: {name: 'Cat Day', description: 'More about cats.', url: '', ai_generated: true},
            },
        });
    });

    it('sends a floating rule as the raw args text, and null for empty args', async () => {
        await open({kind: 'floating', algorithmArgs: '{"offset": 60}'});
        post.mockResolvedValue({data: {success: false}});
        type(byId('meta-algorithm-args'), '{"offset": 61}');
        save().click();
        await settle();
        expect(lastPayload().metadata).toEqual({country: 'PL', mature: false, tags: [], algorithm: 'easter_offset', algorithm_args: '{"offset": 61}'});

        type(byId('meta-algorithm-args'), '');
        save().click();
        await settle();
        expect(lastPayload().metadata.algorithm_args).toBeNull();
    });

    it('shows the server errors and gives the button back', async () => {
        await open();
        post.mockRejectedValue({response: {data: {errors: ['Day is invalid', 'Name is taken']}}});
        type(byId('source-name'), 'Dzień Psa');
        save().click();
        await settle();
        expect(byId('detail-error').textContent).toBe('Day is invalid, Name is taken');
        expect(byId('detail-error').classList.contains('d-none')).toBe(false);
        expect(save().disabled).toBe(false);
    });
});

describe('Deleting', () => {
    it('posts the token and shows an error when the server refuses', async () => {
        await open();
        post.mockRejectedValue({response: {data: {errors: ['Not allowed']}}});
        byId<HTMLButtonElement>('detail-delete-confirm').click();
        await settle();
        expect(post).toHaveBeenCalledWith('/delete', {_token: 'token'});
        expect(byId('detail-error').textContent).toBe('Not allowed');
        expect(byId<HTMLButtonElement>('detail-delete-confirm').disabled).toBe(false);
    });
});
