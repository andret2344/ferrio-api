import {describe, expect, it} from 'vitest';
import {DiffRow, diffRows, jsonDiffRows, paragraphs, Piece} from '../../assets/textDiff';

function marked(pieces: readonly Piece[] | null): string {
    return (pieces ?? []).map(piece => piece.changed ? `[${piece.text}]` : piece.text).join('');
}

function changed(row: DiffRow): {left: string; right: string} {
    if (row.kind !== 'changed') {
        throw new Error('Expected a changed row');
    }
    return {left: marked(row.left), right: marked(row.right)};
}

describe('paragraphs', () => {
    it('splits at line breaks only, never at sentence punctuation', () => {
        expect(paragraphs('Pierwsze zdanie. Drugie zdanie! Trzecie?\nNowy akapit… z wielokropkiem.\n\n\nOstatni.'))
            .toEqual(['Pierwsze zdanie. Drugie zdanie! Trzecie?', 'Nowy akapit… z wielokropkiem.', 'Ostatni.']);
    });

    it('drops empty lines and trims each paragraph', () => {
        expect(paragraphs('  Jeden  \n   \nDwa ')).toEqual(['Jeden', 'Dwa']);
    });
});

describe('diffRows', () => {
    it('shows a paragraph with one changed word whole, with only that word marked', () => {
        const before = 'Święto obchodzone od 1998 roku. Ustanowiła je fundacja. Obchodzi się je w marcu.';
        const after = 'Święto obchodzone od 1988 roku. Ustanowiła je fundacja. Obchodzi się je w marcu.';

        const rows = diffRows(before, after);

        expect(rows).toHaveLength(1);
        expect(changed(rows[0])).toEqual({
            left: 'Święto obchodzone od [1998] roku. Ustanowiła je fundacja. Obchodzi się je w marcu.',
            right: 'Święto obchodzone od [1988] roku. Ustanowiła je fundacja. Obchodzi się je w marcu.',
        });
    });

    it('keeps unchanged paragraphs as context rows around the changed one', () => {
        const rows = diffRows('Wstęp.\nŚrodek stary.\nKoniec.', 'Wstęp.\nŚrodek nowy.\nKoniec.');

        expect(rows.map(row => row.kind)).toEqual(['same', 'changed', 'same']);
        expect(rows[0]).toEqual({kind: 'same', text: 'Wstęp.'});
        expect(changed(rows[1])).toEqual({left: 'Środek [stary.]', right: 'Środek [nowy.]'});
    });

    it('shows an added or removed paragraph against an empty side', () => {
        const added = diffRows('Jeden.', 'Jeden.\nDwa.');
        expect(added[1]).toEqual({kind: 'changed', left: null, right: [{text: 'Dwa.', changed: true}]});

        const removed = diffRows('Jeden.\nDwa.', 'Jeden.');
        expect(removed[1]).toEqual({kind: 'changed', left: [{text: 'Dwa.', changed: true}], right: null});
    });

    it('marks neighboring changed words as one piece, with the space between them', () => {
        expect(changed(diffRows('a b c d', 'a x y d')[0])).toEqual({left: 'a [b c] d', right: 'a [x y] d'});
    });

    it('gives back no changed row for equal texts', () => {
        expect(diffRows('Tak samo.\nTeż tak samo.', 'Tak samo.\nTeż tak samo.').every(row => row.kind === 'same')).toBe(true);
    });
});

describe('jsonDiffRows', () => {
    function json(value: unknown): string {
        return JSON.stringify(value, null, 4);
    }

    function changes(left: unknown, right: unknown): {left: string; right: string}[] {
        return jsonDiffRows(json(left), json(right)).filter(row => row.kind === 'changed').map(changed);
    }

    it('marks only the value that changed', () => {
        expect(changes({day: 27, inclusive: false, month: 4}, {day: 27, inclusive: true, month: 4}))
            .toEqual([{left: '    "inclusive": [false],', right: '    "inclusive": [true],'}]);
    });

    it('does not count the comma a new last key puts on the line above', () => {
        const rows = jsonDiffRows(json({day: 20}), json({day: 20, month: 3}));

        expect(rows[1]).toEqual({kind: 'same', text: '    "day": 20', rightText: '    "day": 20,'});
        expect(changed(rows[2])).toEqual({left: '', right: '    ["month": 3]'});
        expect(rows.map(row => row.kind)).toEqual(['same', 'same', 'changed', 'same']);
    });

    it('puts different keys in separate rows and the same key in one', () => {
        expect(changes({day: 1, month: 4}, {inclusive: true, month: 5})).toEqual([
            {left: '    ["day": 1],', right: ''},
            {left: '', right: '    ["inclusive": true],'},
            {left: '    "month": [4]', right: '    "month": [5]'},
        ]);
    });

    it('shows an entry added to a nested list as added lines only', () => {
        const first = {day: 23, fromYear: 2023};
        const rows = changes({changes: [first]}, {changes: [first, {day: 24, fromYear: 2030}]});

        expect(rows.every(row => row.left === '')).toBe(true);
        expect(rows).toHaveLength(4);
    });
});
