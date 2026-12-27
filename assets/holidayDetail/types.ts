import {FactSource, GenerateDate} from '../aiGenerate';

export type Kind = 'fixed' | 'floating';

export interface TranslationEntry {
    readonly name: string;
    readonly description: string | null;
    readonly url?: string | null;
    readonly ai_generated?: boolean;
}

export interface LanguageDef {
    readonly code: string;
    readonly name: string;
}

export interface TagDefinition {
    readonly id: number;
    readonly slug: string;
    readonly name: string;
}

export interface TranslationPayload {
    readonly name: string;
    readonly description: string;
    readonly url: string;
    readonly ai_generated: boolean;
}

/**
 * What the AI buttons need to know about the rest of the page. Read live on every call, so an edited
 * date or rule is what the model sees and what enables the buttons.
 */
export interface GenerateContext {
    readonly date: () => GenerateDate | null;
    readonly dateReady: () => boolean;
    readonly sourceName: () => string;
    readonly sourceDescription: () => string;
    readonly country: () => string;
    /** Shared by every description on the page. */
    readonly facts: FactSource;
    /** Every AI button reports here when its request starts and ends. */
    readonly generating: (busy: boolean) => void;
}

/** A component tells its parent that its state changed; the parent re-renders what depends on it. */
export type OnChange = () => void;
