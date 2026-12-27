<?php

namespace App\Service;

/**
 * Holiday names and descriptions use only the keyboard's punctuation: straight quotes and apostrophes,
 * the hyphen-minus for every dash, three dots for an ellipsis. Models (and pages they quote) reach for
 * typographic marks out of habit, and a prompt rule would only make them rarer, so every name and
 * description that comes from AI passes through here before the admin sees it. What the admin types
 * is left alone. Guillemets are kept: in French and other languages they are the correct marks, not
 * a habit.
 */
final class PlainPunctuation
{
	private const array REPLACEMENTS = [
		"\u{201E}" => '"', // „
		"\u{201D}" => '"', // ”
		"\u{201C}" => '"', // “
		"\u{2019}" => "'", // ’
		"\u{2018}" => "'", // ‘
		"\u{201A}" => "'", // ‚
		"\u{2013}" => '-', // en dash
		"\u{2014}" => '-', // em dash
		"\u{2012}" => '-', // figure dash
		"\u{2015}" => '-', // horizontal bar
		"\u{2212}" => '-', // minus sign
		"\u{2026}" => '...', // …
	];

	public static function apply(string $text): string
	{
		return strtr($text, self::REPLACEMENTS);
	}

	/**
	 * Drops the asterisks of Markdown emphasis (*Hana Matsuri*): descriptions are shown as plain text.
	 * Apart from apply(), because GeneratedTextGuard reads the asterisks around a foreign word first.
	 */
	public static function withoutEmphasis(string $text): string
	{
		return (string)preg_replace('/(\*{1,3})(?=[^\s*])([^*\n]*[^\s*])\1/u', '$2', $text);
	}
}
