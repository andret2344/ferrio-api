// The holiday search palette: the topbar button or Ctrl+K opens it, typing asks /admin/api/search.
// Every result is built with DOM nodes and textContent - names and descriptions come from agents and
// AI, so none of it may reach innerHTML.

interface SearchResult {
    readonly kind: string;
    readonly id: number;
    readonly name: string;
    readonly when: string;
    readonly country_code: string | null;
    readonly country_name: string | null;
    readonly mature: boolean;
    readonly match_language: string | null;
    readonly match_field: string | null;
    readonly snippet: string | null;
    readonly url: string;
}

interface SearchResponse {
    readonly results: readonly SearchResult[];
    readonly all_url: string;
}

const DEBOUNCE_MS = 200;
const MIN_LENGTH = 2;
const REGIONAL_INDICATOR_A = 0x1F1E6;

function fold(text: string): string {
    return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ł/g, 'l').replace(/Ł/g, 'L').toLowerCase();
}

function flag(isoCode: string): string {
    if (!/^[A-Za-z]{2}$/.test(isoCode)) {
        return '';
    }
    return String.fromCodePoint(...isoCode.toUpperCase().split('').map(letter => REGIONAL_INDICATOR_A + letter.charCodeAt(0) - 65));
}

// Appends `text` to `parent`, wrapping the first occurrence of the query in <mark>. Folding keeps
// every character's position (NFD marks are removed per character), so offsets map back.
function appendHighlighted(parent: HTMLElement, text: string, query: string): void {
    const foldedText = Array.from(text).map(character => fold(character)).join('');
    const position = foldedText.indexOf(fold(query));
    if (query === '' || position < 0 || foldedText.length !== Array.from(text).length) {
        parent.append(text);
        return;
    }
    const characters = Array.from(text);
    const end = position + Array.from(fold(query)).length;
    const mark = document.createElement('mark');
    mark.textContent = characters.slice(position, end).join('');
    parent.append(characters.slice(0, position).join(''), mark, characters.slice(end).join(''));
}

function kindBadge(kind: string): HTMLElement {
    const badge = document.createElement('span');
    badge.className = `holiday-kind holiday-kind-short holiday-kind-${kind}`;
    if (kind === 'fixed') {
        badge.textContent = 'fix';
    } else {
        badge.textContent = 'flo';
    }
    return badge;
}

function resultRow(result: SearchResult, query: string): HTMLAnchorElement {
    const row = document.createElement('a');
    row.className = 'search-palette-row no-a';
    row.href = result.url;
    row.setAttribute('role', 'option');

    const main = document.createElement('div');
    main.className = 'search-palette-main';
    const title = document.createElement('div');
    title.className = 'search-palette-title';
    appendHighlighted(title, result.name, query);
    const when = document.createElement('span');
    when.className = 'search-palette-when';
    when.textContent = ` · ${result.when}`;
    title.append(when);
    if (result.country_code) {
        const country = document.createElement('span');
        country.className = 'search-flag';
        country.title = result.country_name ?? result.country_code;
        country.textContent = ` ${flag(result.country_code)}`;
        title.append(country);
    }
    main.append(title);

    if (result.snippet) {
        const snippet = document.createElement('div');
        snippet.className = 'search-snippet';
        const match = document.createElement('span');
        match.className = 'search-match';
        match.textContent = `${result.match_language ?? ''} · ${result.match_field ?? ''}`;
        snippet.append(match, ' ');
        appendHighlighted(snippet, result.snippet, query);
        main.append(snippet);
    }

    const id = document.createElement('span');
    id.className = 'search-palette-id';
    id.textContent = `#${result.id}`;

    row.append(kindBadge(result.kind), main, id);
    return row;
}

function initPalette(palette: HTMLElement): void {
    const input = palette.querySelector<HTMLInputElement>('[data-search-input]');
    const list = palette.querySelector<HTMLElement>('[data-search-results]');
    const searchUrl = palette.dataset.searchUrl;
    const pageUrl = palette.dataset.searchPageUrl;
    if (!input || !list || !searchUrl || !pageUrl) {
        return;
    }
    let timer: number | undefined;
    let controller: AbortController | null = null;
    let selected = 0;

    function rows(): HTMLAnchorElement[] {
        return Array.from(list!.querySelectorAll<HTMLAnchorElement>('.search-palette-row'));
    }

    function select(index: number): void {
        const all = rows();
        if (all.length === 0) {
            return;
        }
        selected = Math.max(0, Math.min(index, all.length - 1));
        all.forEach((row, rowIndex) => row.classList.toggle('search-palette-selected', rowIndex === selected));
        all[selected].scrollIntoView({block: 'nearest'});
    }

    function message(text: string): void {
        const note = document.createElement('div');
        note.className = 'search-palette-note';
        note.textContent = text;
        list!.replaceChildren(note);
    }

    function allResultsUrl(): string {
        return `${pageUrl}?q=${encodeURIComponent(input!.value.trim())}`;
    }

    function render(response: SearchResponse, query: string): void {
        if (response.results.length === 0) {
            message(`Nothing found for "${query}".`);
            return;
        }
        const all = document.createElement('a');
        all.className = 'search-palette-row search-palette-all no-a';
        all.href = response.all_url;
        all.setAttribute('role', 'option');
        const icon = document.createElement('i');
        icon.className = 'bi bi-arrow-return-left';
        all.append(icon, ` All results for "${query}" on the Search page`);
        list!.replaceChildren(...response.results.map(result => resultRow(result, query)), all);
        select(0);
    }

    async function run(query: string): Promise<void> {
        controller?.abort();
        if (query.length < MIN_LENGTH && !/^\d+$/.test(query)) {
            message(`Type at least ${MIN_LENGTH} characters, or an id.`);
            return;
        }
        controller = new AbortController();
        try {
            const response = await fetch(`${searchUrl}?q=${encodeURIComponent(query)}`, {
                signal: controller.signal,
                headers: {Accept: 'application/json'},
            });
            if (!response.ok) {
                message('Search failed. Try again.');
                return;
            }
            render(await response.json() as SearchResponse, query);
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }
            message('Search failed. Try again.');
        }
    }

    function open(): void {
        palette.hidden = false;
        input!.focus();
        input!.select();
        if (input!.value.trim() === '') {
            message('Name or description in any language, or an id.');
        }
    }

    function close(): void {
        palette.hidden = true;
        controller?.abort();
    }

    document.querySelectorAll<HTMLElement>('[data-search-open]').forEach(button => button.addEventListener('click', open));
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            if (palette.hidden) {
                open();
            } else {
                close();
            }
        } else if (event.key === 'Escape' && !palette.hidden) {
            close();
        }
    });
    palette.addEventListener('click', event => {
        if (event.target === palette) {
            close();
        }
    });
    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => run(input.value.trim()), DEBOUNCE_MS);
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            select(selected + 1);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            select(selected - 1);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (event.shiftKey) {
                window.location.href = allResultsUrl();
                return;
            }
            const row = rows()[selected];
            if (row) {
                window.location.href = row.href;
            } else if (input.value.trim() !== '') {
                window.location.href = allResultsUrl();
            }
        }
    });
}

function init(): void {
    const palette = document.querySelector<HTMLElement>('[data-search-palette]');
    if (palette) {
        initPalette(palette);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}

// A module, so its function names stay out of the other scripts' global scope.
export {};
