<?php

namespace App\Service\Generator;

use App\Service\PlainPunctuation;
use App\Service\WebSearchResults;

/**
 * The pages the model really opened with Anthropic's web fetch, and the check that a quote it gives
 * stands on one of them. This is what separates a fact from an invention: the model cannot fake it,
 * as the page text comes from the API, not from the model.
 */
final readonly class FetchedPages
{
	/** A shorter quote ("the first year") would be found on almost any page and prove nothing. */
	private const int MIN_QUOTE_WORDS = 4;

	/** Scripts written without spaces between words; the long vowel mark belongs to none of them by itself. */
	private const string UNSPACED = '[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]';

	/** Roughly how many characters of such a script make one word. */
	private const int UNSPACED_WORD_LENGTH = 3;

	/** @param array<string, array{title: string, text: string}> $pages URL => title and comparable text */
	private function __construct(private array $pages)
	{
	}

	/** @param list<array<string, mixed>> $content the content blocks of a turn */
	public static function of(array $content): self
	{
		$pages = [];
		foreach ($content as $block) {
			$result = $block['content'] ?? null;
			if (($block['type'] ?? null) !== 'web_fetch_tool_result' || ($result['type'] ?? null) !== 'web_fetch_result') {
				continue;
			}
			$url = (string)($result['url'] ?? '');
			$source = $result['content']['source'] ?? [];
			// A PDF comes as base64: its quotes cannot be checked here, so it counts as not opened.
			if (($source['type'] ?? null) !== 'text' || !WebSearchResults::isHttpUrl($url)) {
				continue;
			}
			$pages[$url] = [
				'title' => trim((string)($result['content']['title'] ?? '')),
				'text' => self::comparable((string)($source['data'] ?? '')),
			];
		}
		return new self($pages);
	}

	/**
	 * The page a quote stands on - the one the model names when it is there, else any other, as models
	 * mix their pages up - or null when it is on none of them.
	 */
	public function pageOf(string $quote, string $namedUrl): ?string
	{
		$needle = self::comparable($quote);
		if (self::wordCount($needle) < self::MIN_QUOTE_WORDS) {
			return null;
		}
		$found = null;
		foreach ($this->pages as $url => $page) {
			if (!str_contains($page['text'], $needle)) {
				continue;
			}
			if (rtrim($url, '/') === rtrim($namedUrl, '/')) {
				return $url;
			}
			$found ??= $url;
		}
		return $found;
	}

	public function title(string $url): string
	{
		return $this->pages[$url]['title'] ?? '';
	}

	private static function wordCount(string $comparable): int
	{
		$unspaced = (int)preg_match_all('/' . self::UNSPACED . '/u', $comparable);
		return count(explode(' ', trim($comparable))) - $unspaced + intdiv($unspaced, self::UNSPACED_WORD_LENGTH);
	}

	/**
	 * Only the words, lower-cased and with a space on both sides: a quote copied without the page's
	 * links, footnote numbers, line breaks or typographic marks is still the same quote. Where a script
	 * has no spaces, every character stands as a word, so a quote may begin and end anywhere.
	 */
	private static function comparable(string $text): string
	{
		$text = (string)preg_replace(['/\]\([^)\s]*(?:\s"[^"]*")?\)/u', '/\[\d+\]/u'], [']', ''], $text);
		$text = (string)preg_replace('/' . self::UNSPACED . '/u', ' $0 ', mb_strtolower(PlainPunctuation::apply($text)));
		$words = (string)preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text);
		return ' ' . trim($words) . ' ';
	}
}
