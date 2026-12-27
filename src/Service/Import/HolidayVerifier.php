<?php

namespace App\Service\Import;

use App\Service\Generator\AnthropicMessages;
use App\Service\Generator\PromptTemplates;
use App\Service\WebSearchResults;
use JsonException;
use RuntimeException;

/**
 * Asks Claude, with Anthropic's server-side web search, whether a proposed holiday exists,
 * how sure that is and where it comes from. One holiday per request, on the admin's click: a whole
 * list would not fit in one HTTP request (a single search-backed answer already needs minutes) and
 * would pay for checks nobody looks at.
 *
 * Confidence is graded on the origin and independence of the sources, not their count - the prompt
 * (config/prompts/verify_system.txt) says so explicitly, because holiday blogs copy each other and an
 * invented holiday can have fifteen identical hits. Each returned source is flagged `searched` when the
 * search really returned that page, which separates the URLs the model read from the ones it merely
 * wrote down. The answer's citations cannot tell them apart: the search tool filters its results
 * through code execution, and an answer written from that output carries none (see WebSearchResults).
 */
class HolidayVerifier
{
	private const string MODEL = 'claude-opus-5-5';

	/**
	 * More searches than the description generator allows: establishing an origin often takes one
	 * search for the name and another for whoever is supposed to have declared it.
	 */
	private const array WEB_SEARCH_TOOL = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 5];

	/** For the whole check, resumptions included: below the 300 seconds after which the web server cuts the request. */
	private const int SECONDS = 270;

	private const array EXISTS = ['yes', 'no', 'unclear'];
	private const array CONFIDENCE = ['high', 'medium', 'low'];
	private const array SOURCE_KINDS = ['authority', 'media', 'encyclopedia', 'calendar_blog', 'other'];

	public function __construct(
		private readonly AnthropicMessages $anthropic,
		private readonly PromptTemplates   $prompts,
	)
	{
	}

	/**
	 * @param list<array{day: int, month: int, count: int}> $dates
	 * @return array{exists: string, confidence: string, date: ?string, date_note: ?string, origin: ?string, summary: string, sources: list<array{url: string, kind: string, cited: bool}>}
	 * @throws RuntimeException with a message fit to show the admin
	 */
	public function verify(string $name, array $dates): array
	{
		if (!$this->anthropic->isConfigured()) {
			throw new RuntimeException('Anthropic API key is not configured.');
		}

		$dateList = implode(', ', array_map(fn(array $date) => sprintf('%d.%d', $date['day'], $date['month']), $dates));
		if ($dateList === '') {
			$dateList = 'brak';
		}
		$userPrompt = $this->prompts->load('verify_user', ['{name}' => $name, '{dates}' => $dateList]);
		$content = $this->anthropic->ask(
			'verify',
			$this->prompts->load('verify_system'),
			[['role' => 'user', 'content' => $userPrompt]],
			'medium',
			self::SECONDS,
			[self::WEB_SEARCH_TOOL],
			self::MODEL,
		);
		return self::normalize(self::decode(AnthropicMessages::text($content)), WebSearchResults::collect($content));
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function decode(string $text): array
	{
		// Tolerates a stray code fence or a sentence around the object, which the prompt forbids but
		// a model occasionally writes anyway.
		$start = strpos($text, '{');
		$end = strrpos($text, '}');
		if ($start === false || $end === false || $end < $start) {
			throw new RuntimeException('The model did not return a verdict.');
		}
		try {
			$decoded = json_decode(substr($text, $start, $end - $start + 1), true, 16, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new RuntimeException('The model returned a malformed verdict.');
		}
		if (!is_array($decoded)) {
			throw new RuntimeException('The model returned a malformed verdict.');
		}
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @param array<string, string> $searchResults URL => title, see WebSearchResults::collect()
	 * @return array{exists: string, confidence: string, date: ?string, date_note: ?string, origin: ?string, summary: string, sources: list<array{url: string, kind: string, searched: bool}>}
	 */
	private static function normalize(array $raw, array $searchResults): array
	{
		$sources = [];
		$seen = [];
		$listed = $raw['sources'] ?? null;
		if (!is_array($listed)) {
			$listed = [];
		}
		foreach ($listed as $source) {
			if (!is_array($source)) {
				continue;
			}
			$url = (string)($source['url'] ?? '');
			if (!WebSearchResults::isHttpUrl($url) || isset($seen[$url])) {
				continue;
			}
			$seen[$url] = true;
			$sources[] = [
				'url' => $url,
				'kind' => self::oneOf($source['kind'] ?? null, self::SOURCE_KINDS, 'other'),
				'searched' => WebSearchResults::find($searchResults, $url) !== null,
			];
		}

		$date = self::stringOrNull($raw['date'] ?? null);
		if ($date !== null && preg_match('/^\d{1,2}\.\d{1,2}$/', $date) !== 1) {
			$date = null;
		}

		return [
			'exists' => self::oneOf($raw['exists'] ?? null, self::EXISTS, 'unclear'),
			'confidence' => self::oneOf($raw['confidence'] ?? null, self::CONFIDENCE, 'low'),
			'date' => $date,
			'date_note' => self::stringOrNull($raw['date_note'] ?? null),
			'origin' => self::stringOrNull($raw['origin'] ?? null),
			'summary' => (string)(self::stringOrNull($raw['summary'] ?? null) ?? ''),
			'sources' => $sources,
		];
	}

	/**
	 * @param list<string> $allowed
	 */
	private static function oneOf(mixed $value, array $allowed, string $default): string
	{
		if (is_string($value) && in_array($value, $allowed, true)) {
			return $value;
		}
		return $default;
	}

	private static function stringOrNull(mixed $value): ?string
	{
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		return $value;
	}
}
