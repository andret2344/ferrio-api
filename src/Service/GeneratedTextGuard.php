<?php

namespace App\Service;

/**
 * Tells a holiday text from the other things a model may answer with: a refusal, notes about its own
 * work ("Here is the final description:"), or words with letters of another alphabet slipped in. All of
 * these were once saved as descriptions, so the generator hands its answer over only when this finds
 * nothing. The patterns are first-person or structural on purpose - ordinary prose must pass.
 */
final class GeneratedTextGuard
{
	/** The line the prompts ask for instead of a text the model will not or cannot write. */
	private const string REFUSED = '/^[ \t]*REFUSED:[ \t]*([^\n]*)/mu';

	private const array REFUSALS = [
		"/\\bI(?:'m| am) (?:not able|unable|not comfortable|not going) to\\b/iu",
		"/\\bI (?:can't|cannot|won't|will not) (?:\\w+ )?(?:write|create|provide|generate|produce|help|assist|fulfil+)\\b/iu",
		"/\\bI (?:don't|do not) feel comfortable\\b/iu",
		"/\\bI(?:'d| would) be (?:happy|glad) to\\b/iu",
		'/\bas an AI\b/iu',
		'/\b(?:nie mogę|nie jestem w stanie|nie będę) (?:napisać|stworzyć|przygotować|wygenerować|pomóc)\b/iu',
		'/\bjako (?:model językowy|sztuczna inteligencja|AI)\b/iu',
	];

	private const array NOTES = [
		"/\\bhere(?:'s| is) (?:the|a|my|your) (?:\\w+ ){0,3}(?:description|text|version|translation|name)\\b/iu",
		'/\bbased on (?:my|the) (?:web )?(?:search|research)\b/iu',
		"/\\b(?:let me|I'll|I will|I need to|I should|I have|I've|I found|I now) (?:\\w+ ){0,2}(?:search|check|count|write|look|verify|rewrite|revise|trim|draft|enough|gathered)\\b/iu",
		'/\boto (?:gotowy |poprawiony |ostateczny |finalny |mój )*(?:opis|tekst)(?: święta)?:/iu',
		'/\b(?:na podstawie|z) (?:moich |mojego )?wyszukiwa(?:nia|ń)\b/iu',
		'/\b(?:sprawdzę|wyszukam|policzę|poszukam|znalazłem|znalazłam)\b/iu',
		'/^[ \t]*(?:-{3,}|\*{3,}|_{3,}|```.*|#{1,6} .*)[ \t]*$/mu',
		'/\*\*[^*\n]+\*\*/u',
		'/\b(?:word count|liczba słów)\b/iu',
		'/<\/?result>/iu',
	];

	/** Scripts that never share a word with Latin letters. Greek may: "μm" is a unit. */
	private const string FOREIGN = '\p{Cyrillic}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Hebrew}\p{Thai}\p{Devanagari}\p{Armenian}\p{Georgian}';

	/** What is wrong with a generated text, as a sentence for the admin, or null when it looks like one. */
	public static function problem(string $text): ?string
	{
		if (preg_match(self::REFUSED, $text, $match) === 1) {
			return self::refusal(trim($match[1]));
		}
		foreach (self::REFUSALS as $pattern) {
			if (preg_match($pattern, $text) === 1) {
				return self::refusal(self::beginning($text));
			}
		}
		foreach (self::NOTES as $pattern) {
			if (preg_match($pattern, $text, $match) === 1) {
				return sprintf('The model returned its working notes with the text ("%s"). Try again.', trim($match[0]));
			}
		}
		$word = self::foreignWord($text);
		if ($word !== null) {
			return sprintf('The model mixed letters of another alphabet into the text ("%s"). Try again.', $word);
		}
		return null;
	}

	/**
	 * A word with Latin and foreign letters in it, or - in a text written in Latin letters - a foreign
	 * word on its own. An original name is fine when it is set apart as one: in brackets, quotes or
	 * asterisks, or with its explanation in brackets after it.
	 */
	private static function foreignWord(string $text): ?string
	{
		if (!self::isMostlyLatin($text)) {
			return self::firstMatch('/(?=\w*\p{Latin})(?=\w*\p{Cyrillic})\w+/u', $text);
		}
		$mixed = self::firstMatch('/\b(?=\w*\p{Latin})(?=\w*[' . self::FOREIGN . '])\w+/u', $text);
		if ($mixed !== null) {
			return $mixed;
		}
		$foreignRun = '[' . self::FOREIGN . '][' . self::FOREIGN . '\p{M}\s]*';
		$plain = (string)preg_replace(
			['/\([^()]*\)/u', '/"[^"\n]*"/u', '/\*[^*\n]*\*/u', '/«[^»\n]*»/u', '/' . $foreignRun . '(?=\()/u'],
			['()', '', '', '', ''],
			$text
		);
		return self::firstMatch('/[' . self::FOREIGN . '\p{M}]{2,}/u', $plain);
	}

	private static function isMostlyLatin(string $text): bool
	{
		return preg_match_all('/\p{Latin}/u', $text) * 2 > preg_match_all('/\p{L}/u', $text);
	}

	private static function firstMatch(string $pattern, string $text): ?string
	{
		if (preg_match($pattern, $text, $match) === 1) {
			return $match[0];
		}
		return null;
	}

	private static function refusal(string $reason): string
	{
		if ($reason === '') {
			return 'The model refused to write this text.';
		}
		return sprintf('The model refused to write this text: %s', $reason);
	}

	private static function beginning(string $text): string
	{
		return mb_strimwidth((string)preg_replace('/\s+/u', ' ', $text), 0, 160, '...');
	}
}
