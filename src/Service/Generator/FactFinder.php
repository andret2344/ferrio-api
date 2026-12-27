<?php

namespace App\Service\Generator;

use App\Service\WebSearchResults;

/**
 * The first half of a description: what is known about the holiday. The model searches, opens pages
 * and lists facts, each with a sentence copied from a page; a fact whose sentence is not on a page it
 * opened is dropped here, in code. DescriptionWriter then writes from this list alone, so nothing the
 * model merely remembers or makes up has a way into a description.
 */
final readonly class FactFinder
{
	/**
	 * Called directly, not through code execution (their default): the model then reads the very text
	 * that comes back in the response, which its quotes are checked against. The caps bound the cost.
	 */
	private const array TOOLS = [
		['type' => 'web_search_20260318', 'name' => 'web_search', 'max_uses' => 3, 'allowed_callers' => ['direct']],
		['type' => 'web_fetch_20260318', 'name' => 'web_fetch', 'max_uses' => 5, 'max_content_tokens' => 6000, 'allowed_callers' => ['direct']],
	];

	/** Below the 300 seconds after which the web server cuts the request. */
	private const int SECONDS = 270;

	/** How many pages are offered as the description's source. */
	private const int MAX_SOURCES = 4;

	/** The date note is one sentence by the prompt; this only bounds a model that ignores it. */
	private const int MAX_DATE_NOTE_LENGTH = 500;

	public function __construct(
		private AnthropicMessages $anthropic,
		private PromptTemplates   $prompts,
	)
	{
	}

	/**
	 * @param array<string, string> $vars {name}, {date} and {country} of the holiday
	 * @param list<string> $savedUrls the holiday's own Source URLs, opened before any search
	 * @return array{facts: list<array{claim: string, quote: string, url: string}>, rejected: int, sources: list<array{url: string, title: string, recommended: bool}>, date_note: ?string}
	 * @throws AnthropicFailure
	 */
	public function find(array $vars, array $savedUrls = []): array
	{
		$vars['{saved}'] = self::savedPages($savedUrls);
		$messages = [['role' => 'user', 'content' => $this->prompts->load('facts_user', $vars)]];
		$content = $this->anthropic->ask('facts', $this->prompts->load('facts_system'), $messages, 'medium', self::SECONDS, self::TOOLS);
		$answer = AnthropicMessages::json($content);
		$pages = FetchedPages::of($content);

		$listed = $answer['facts'] ?? null;
		if (!is_array($listed)) {
			$listed = [];
		}
		$facts = array_map(fn(mixed $fact) => self::confirmed($fact, $pages), $listed)
			|> array_filter(...)
			|> array_values(...);
		if ($facts === []) {
			throw new AnthropicFailure('No fact about this holiday could be confirmed on a page, so there is nothing to write from. Try again, or write the description by hand.');
		}

		return [
			'facts' => $facts,
			'rejected' => count($listed) - count($facts),
			'sources' => self::sources($facts, $pages, WebSearchResults::collect($content), $savedUrls),
			'date_note' => self::dateNote($answer['date_note'] ?? null),
		];
	}

	/** @return array{claim: string, quote: string, url: string}|null the fact with the page its quote is on */
	private static function confirmed(mixed $fact, FetchedPages $pages): ?array
	{
		if (!is_array($fact) || !is_string($fact['claim'] ?? null) || !is_string($fact['quote'] ?? null)) {
			return null;
		}
		$claim = trim($fact['claim']);
		$url = $pages->pageOf($fact['quote'], (string)($fact['url'] ?? ''));
		if ($claim === '' || $url === null || !self::yearsAreQuoted($claim, $fact['quote'])) {
			return null;
		}
		return ['claim' => $claim, 'quote' => trim($fact['quote']), 'url' => $url];
	}

	/** A real quote can still carry a claim with a wrong year, the most common invention there is. */
	private static function yearsAreQuoted(string $claim, string $quote): bool
	{
		preg_match_all('/(?<!\d)(?:1\d|20)\d{2}(?!\d)/', $claim, $years);
		return array_all($years[0], fn(string $year) => str_contains($quote, $year));
	}

	/**
	 * What the page offers as the description's source, for the admin to open and pick: the pages the
	 * facts come from, the recommended one first, then other search results. Recommended is the holiday's
	 * own Source URL when a fact stands on it, else the page with the most facts.
	 *
	 * @param list<array{claim: string, quote: string, url: string}> $facts
	 * @param array<string, string> $searchResults URL => title
	 * @param list<string> $savedUrls
	 * @return list<array{url: string, title: string, recommended: bool}>
	 */
	private static function sources(array $facts, FetchedPages $pages, array $searchResults, array $savedUrls): array
	{
		$counts = array_count_values(array_column($facts, 'url'));
		arsort($counts);
		$recommended = self::savedAmong($counts, $savedUrls) ?? array_key_first($counts);

		$titles = [$recommended => $pages->title($recommended)];
		foreach (array_keys($counts) as $url) {
			$titles[$url] = $pages->title($url);
		}
		foreach ($searchResults as $url => $title) {
			if (WebSearchResults::find($titles, $url) === null) {
				$titles[$url] = $title;
			}
		}
		$sources = [];
		foreach (array_slice($titles, 0, self::MAX_SOURCES, true) as $url => $title) {
			$sources[] = ['url' => $url, 'title' => $title, 'recommended' => $url === $recommended];
		}
		return $sources;
	}

	/**
	 * @param array<string, int> $counts URL => number of facts on it
	 * @param list<string> $savedUrls
	 */
	private static function savedAmong(array $counts, array $savedUrls): ?string
	{
		foreach ($savedUrls as $saved) {
			$url = WebSearchResults::find($counts, $saved);
			if ($url !== null) {
				return $url;
			}
		}
		return null;
	}

	/**
	 * The holiday's own pages for the user message: web fetch only opens addresses the conversation has
	 * already shown, and those of the system prompt do not count.
	 *
	 * @param list<string> $urls
	 */
	private static function savedPages(array $urls): string
	{
		if ($urls === []) {
			return '';
		}
		return "\nStrony zapisane przy tym święcie:\n- " . implode("\n- ", $urls);
	}

	/**
	 * What the sources say about the date when it disagrees with the holiday's own. Shown, never
	 * applied: holiday blogs disagree, and the date stays the admin's decision.
	 */
	private static function dateNote(mixed $note): ?string
	{
		if (!is_string($note) || trim($note) === '' || strcasecmp(trim($note), 'ok') === 0) {
			return null;
		}
		return mb_substr(trim($note), 0, self::MAX_DATE_NOTE_LENGTH);
	}
}
