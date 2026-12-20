/**
 * A side-by-side, git-style diff of two texts: sentences are aligned first (a description is several of
 * them), then a changed pair of sentences is compared word by word. Pure functions, no DOM.
 */

export type Piece = {readonly text: string; readonly changed: boolean};

export type DiffRow =
    | {readonly kind: 'same'; readonly text: string}
    | {readonly kind: 'changed'; readonly left: readonly Piece[] | null; readonly right: readonly Piece[] | null};

type Op<T> = {readonly kind: 'same' | 'del' | 'add'; readonly value: T};

/** Splits after sentence punctuation and at line breaks, keeping each sentence's text intact. */
export function sentences(text: string): string[] {
    return text.split(/(?<=[.!?…])\s+|\n+/u).map(part => part.trim()).filter(part => part !== '');
}

/** Words and the spaces between them, so joining the tokens gives the text back. */
function words(text: string): string[] {
    return text.match(/\s+|[^\s]+/gu) ?? [];
}

/** Longest-common-subsequence edit script; inputs are a few sentences or one sentence's words. */
function lcs<T>(a: readonly T[], b: readonly T[]): Op<T>[] {
    const table: number[][] = Array.from({length: a.length + 1}, () => new Array<number>(b.length + 1).fill(0));
    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) {
            if (a[i] === b[j]) {
                table[i][j] = table[i + 1][j + 1] + 1;
            } else {
                table[i][j] = Math.max(table[i + 1][j], table[i][j + 1]);
            }
        }
    }
    const ops: Op<T>[] = [];
    let i = 0;
    let j = 0;
    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            ops.push({kind: 'same', value: a[i]});
            i++;
            j++;
        } else if (table[i + 1][j] >= table[i][j + 1]) {
            ops.push({kind: 'del', value: a[i]});
            i++;
        } else {
            ops.push({kind: 'add', value: b[j]});
            j++;
        }
    }
    for (; i < a.length; i++) {
        ops.push({kind: 'del', value: a[i]});
    }
    for (; j < b.length; j++) {
        ops.push({kind: 'add', value: b[j]});
    }
    return ops;
}

/** One side of a changed sentence pair, with the words the other side lacks marked. */
function wordPieces(left: string, right: string): {left: Piece[]; right: Piece[]} {
    const result = {left: [] as Piece[], right: [] as Piece[]};
    for (const op of lcs(words(left), words(right))) {
        if (op.kind !== 'add') {
            result.left.push({text: op.value, changed: op.kind === 'del'});
        }
        if (op.kind !== 'del') {
            result.right.push({text: op.value, changed: op.kind === 'add'});
        }
    }
    return {left: merge(result.left), right: merge(result.right)};
}

/** Joins neighbors of the same kind, and a space between two changed words, into one piece. */
function merge(pieces: Piece[]): Piece[] {
    const merged: Piece[] = [];
    pieces.forEach((piece, index) => {
        const previous = merged[merged.length - 1];
        const next = pieces[index + 1];
        const bridging = !piece.changed && piece.text.trim() === '' && previous?.changed && next?.changed;
        const changed = piece.changed || Boolean(bridging);
        if (previous && previous.changed === changed) {
            merged[merged.length - 1] = {text: `${previous.text}${piece.text}`, changed};
        } else {
            merged.push({text: piece.text, changed});
        }
    });
    return merged;
}

export function diffRows(left: string, right: string): DiffRow[] {
    const rows: DiffRow[] = [];
    let removed: string[] = [];
    let added: string[] = [];
    const flush = (): void => {
        const count = Math.max(removed.length, added.length);
        for (let index = 0; index < count; index++) {
            const before = removed[index];
            const after = added[index];
            if (before !== undefined && after !== undefined) {
                const pair = wordPieces(before, after);
                rows.push({kind: 'changed', left: pair.left, right: pair.right});
            } else if (before !== undefined) {
                rows.push({kind: 'changed', left: [{text: before, changed: true}], right: null});
            } else {
                rows.push({kind: 'changed', left: null, right: [{text: after, changed: true}]});
            }
        }
        removed = [];
        added = [];
    };
    for (const op of lcs(sentences(left), sentences(right))) {
        if (op.kind === 'same') {
            flush();
            rows.push({kind: 'same', text: op.value});
        } else if (op.kind === 'del') {
            removed.push(op.value);
        } else {
            added.push(op.value);
        }
    }
    flush();
    return rows;
}
